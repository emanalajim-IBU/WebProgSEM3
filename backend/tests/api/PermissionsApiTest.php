<?php

require_once __DIR__ . '/ApiTestCase.php';

/** Authorization by role: admin, manager, worker and resident (403 rules, building walls, private channels). */
class PermissionsApiTest extends ApiTestCase
{
    // ----- resident -----

    public function test_a_resident_cannot_create_channels_announcements_or_buildings(): void
    {
        [$channel, $channelBody] = $this->request('POST', '/channels', ['name' => 'Not allowed'], $this->liam());
        [$announcement] = $this->request('POST', '/announcements', ['title' => 'x', 'content' => 'y'], $this->liam());
        [$building] = $this->request('POST', '/buildings', ['name' => 'Nope'], $this->liam());

        $this->assertSame(403, $channel);
        $this->assertSame('You do not have permission to do this', $channelBody['error']);
        $this->assertSame(403, $announcement);
        $this->assertSame(403, $building);
    }

    public function test_a_resident_cannot_use_the_user_routes(): void
    {
        [$create] = $this->request('POST', '/users', ['full_name' => 'x', 'email' => 'x@example.com', 'password' => 'Secret123'], $this->liam());
        [$delete] = $this->request('DELETE', '/users/3', null, $this->liam());
        [$list] = $this->request('GET', '/users', null, $this->liam());
        [$read] = $this->request('GET', '/users/3', null, $this->liam());

        foreach ([$create, $delete, $list, $read] as $status) {
            $this->assertSame(403, $status);
        }
    }

    public function test_a_resident_only_sees_the_chats_of_their_building_and_stairway(): void
    {
        [$status, $channels] = $this->request('GET', '/channels', null, $this->liam());

        $this->assertSame(200, $status);
        $this->assertNotEmpty($channels);
        $this->assertContains(1, array_column($channels, 'stairway_id'));
        foreach ($channels as $channel) {
            $this->assertSame(1, $channel['building_id'], 'Liam lives in building 1');
            $this->assertContains($channel['stairway_id'], [null, 1], 'Liam lives in stairway A');
            if ($channel['request_id'] === null) {
                $this->assertSame('public', $channel['type']);
            }
        }
    }

    public function test_a_resident_cannot_open_private_or_other_building_channels(): void
    {
        [, $all] = $this->request('GET', '/channels', null, $this->admin());
        $private = array_values(array_filter($all, fn ($c) => $c['type'] === 'private' && $c['request_id'] === null && $c['building_id'] === null));
        $otherBuilding = array_values(array_filter($all, fn ($c) => $c['building_id'] === 2 && $c['type'] === 'public'));
        $this->assertNotEmpty($private);
        $this->assertNotEmpty($otherBuilding);
        $otherStairway = array_values(array_filter($all, fn ($c) => $c['stairway_id'] === 2));
        $this->assertNotEmpty($otherStairway);

        foreach ([$private[0]['channel_id'], $otherBuilding[0]['channel_id'], $otherStairway[0]['channel_id']] as $id) {
            [$channelStatus] = $this->request('GET', "/channels/$id", null, $this->liam());
            [$messagesStatus] = $this->request('GET', "/channels/$id/messages", null, $this->liam());
            [$postStatus] = $this->request('POST', '/messages', ['channel_id' => $id, 'message_text' => 'hi'], $this->liam());
            $this->assertSame(403, $channelStatus);
            $this->assertSame(403, $messagesStatus);
            $this->assertSame(403, $postStatus);
        }
    }

    public function test_a_resident_gets_only_the_user_numbers(): void
    {
        [$status, $summary] = $this->request('GET', '/users/summary', null, $this->liam());

        $this->assertSame(200, $status);
        $this->assertSame(['residents', 'admins', 'managers', 'workers'], array_keys($summary));
        $this->assertGreaterThanOrEqual(1, $summary['admins']);
    }

    // ----- admin -----

    public function test_admins_see_every_channel_including_private_ones(): void
    {
        [, $channels] = $this->request('GET', '/channels', null, $this->admin());

        $this->assertContains('private', array_column($channels, 'type'));
        $this->assertContains(1, array_column($channels, 'building_id'));
        $this->assertContains(2, array_column($channels, 'building_id'));
    }

    public function test_an_admin_cannot_delete_their_own_account(): void
    {
        [, $me] = $this->request('GET', '/auth/me', null, $this->admin());

        [$status, $body] = $this->request('DELETE', '/users/' . $me['user_id'], null, $this->admin());

        $this->assertSame(400, $status);
        $this->assertSame('You cannot delete your own account', $body['error']);
    }

    public function test_an_admin_cannot_change_their_own_role(): void
    {
        [, $me] = $this->request('GET', '/auth/me', null, $this->admin());

        [$status, $body] = $this->request('PUT', '/users/' . $me['user_id'], ['role' => 'resident'], $this->admin());

        $this->assertSame(400, $status);
        $this->assertSame('You cannot change your own role', $body['error']);
    }

    public function test_users_never_contain_the_password_hash(): void
    {
        [$status, $users] = $this->request('GET', '/users', null, $this->admin());

        $this->assertSame(200, $status);
        foreach ($users as $user) {
            $this->assertArrayNotHasKey('password_hash', $user);
        }
    }

    // ----- manager -----

    public function test_a_manager_sees_only_the_users_of_their_buildings(): void
    {
        [$status, $users] = $this->request('GET', '/users', null, $this->ana());

        $this->assertSame(200, $status);
        $emails = array_column($users, 'email');
        $this->assertContains(self::LIAM_EMAIL, $emails);
        $this->assertContains(self::MARKO_EMAIL, $emails);
        $this->assertNotContains('noah.berg@example.com', $emails); // building 2
        $this->assertNotContains(self::ADMIN_EMAIL, $emails);
    }

    public function test_a_manager_creates_edits_and_deletes_residents_of_their_own_building_only(): void
    {
        $resident = $this->newUser(['role' => 'resident', 'home_building_id' => 1, 'stairway_id' => 1], $this->ana());
        $id = $resident['user_id'];

        [$updateStatus, $updated] = $this->request('PUT', "/users/$id", ['full_name' => 'Renamed By Ana'], $this->ana());
        $this->assertSame(200, $updateStatus);
        $this->assertSame('Renamed By Ana', $updated['full_name']);

        // not their building, not a resident, not a role change
        [$elsewhere] = $this->request('POST', '/users', ['full_name' => 'x', 'email' => 'x.' . uniqid() . '@example.com', 'role' => 'resident', 'home_building_id' => 2, 'stairway_id' => 3], $this->ana());
        [$manager] = $this->request('POST', '/users', ['full_name' => 'x', 'email' => 'y.' . uniqid() . '@example.com', 'role' => 'manager'], $this->ana());
        [$promote] = $this->request('PUT', "/users/$id", ['role' => 'manager'], $this->ana());
        [$move] = $this->request('PUT', "/users/$id", ['home_building_id' => 2], $this->ana());
        [$deleteAdmin] = $this->request('DELETE', '/users/1', null, $this->ana());
        [$deleteNoah] = $this->request('DELETE', '/users/4', null, $this->ana());
        [$editWorker] = $this->request('PUT', '/users/' . self::MARKO_ID, ['full_name' => 'x'], $this->ana());
        foreach ([$elsewhere, $manager, $promote, $move, $deleteAdmin, $deleteNoah, $editWorker] as $status) {
            $this->assertSame(403, $status);
        }

        [$deleteStatus] = $this->request('DELETE', "/users/$id", null, $this->ana());
        $this->assertSame(200, $deleteStatus);
    }

    public function test_a_manager_cannot_create_or_delete_buildings(): void
    {
        [$create] = $this->request('POST', '/buildings', ['name' => 'Ana Tower'], $this->ana());
        [$delete] = $this->request('DELETE', '/buildings/1', null, $this->ana());

        $this->assertSame(403, $create);
        $this->assertSame(403, $delete);
    }

    public function test_only_the_admin_writes_channels(): void
    {
        [, $all] = $this->request('GET', '/channels', null, $this->admin());
        $general = array_values(array_filter($all, fn ($c) => $c['building_id'] === 1 && $c['is_general'] === 1))[0];

        foreach ([$this->ana(), $this->marko(), $this->liam()] as $token) {
            [$create] = $this->request('POST', '/channels', ['name' => 'API ' . uniqid(), 'building_id' => 1], $token);
            [$delete] = $this->request('DELETE', '/channels/' . $general['channel_id'], null, $token);
            $this->assertSame(403, $create);
            $this->assertSame(403, $delete);
        }

        // not even the admin removes or renames a general chat
        [$adminDelete] = $this->request('DELETE', '/channels/' . $general['channel_id'], null, $this->admin());
        [$adminRename] = $this->request('PUT', '/channels/' . $general['channel_id'], ['name' => 'Other'], $this->admin());
        $this->assertSame(403, $adminDelete);
        $this->assertSame(403, $adminRename);
    }

    // ----- worker -----

    public function test_a_worker_cannot_use_users_or_create_requests(): void
    {
        [$list] = $this->request('GET', '/users', null, $this->marko());
        [$create] = $this->request('POST', '/maintenance-requests', ['title' => 'x'], $this->marko());

        $this->assertSame(403, $list);
        $this->assertSame(403, $create);
    }
}
