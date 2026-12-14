<?php

require_once __DIR__ . '/ApiTestCase.php';

/** Buildings: who sees what, admin-only writes, workers of a building. */
class BuildingsApiTest extends ApiTestCase
{
    public function test_everybody_sees_only_their_own_buildings_and_admins_all(): void
    {
        [, $admin] = $this->request('GET', '/buildings', null, $this->admin());
        [, $liam] = $this->request('GET', '/buildings', null, $this->liam());
        [, $ana] = $this->request('GET', '/buildings', null, $this->ana());
        [, $marko] = $this->request('GET', '/buildings', null, $this->marko());

        $this->assertGreaterThanOrEqual(2, count($admin));
        $this->assertSame([1], array_column($liam, 'building_id'));
        $this->assertSame([1], array_column($ana, 'building_id'));
        $this->assertEqualsCanonicalizing([1, 2], array_column($marko, 'building_id'));
    }

    public function test_a_resident_cannot_read_another_building(): void
    {
        [$status] = $this->request('GET', '/buildings/2', null, $this->liam());

        $this->assertSame(403, $status);
    }

    public function test_admin_building_cycle(): void
    {
        $name = 'API Tower ' . uniqid();
        $stairway = ['floors' => 4, 'apartments_per_floor' => 2];
        [$status, $building] = $this->request('POST', '/buildings', ['name' => $name, 'address' => '1 Test Street', 'stairways' => [$stairway, $stairway]], $this->admin());
        $this->assertSame(201, $status);
        $id = $building['building_id'];

        try {
            [$duplicate] = $this->request('POST', '/buildings', ['name' => $name], $this->admin());
            $this->assertSame(400, $duplicate);

            [$updateStatus, $updated] = $this->request('PUT', "/buildings/$id", ['address' => '2 Test Street'], $this->admin());
            $this->assertSame(200, $updateStatus);
            $this->assertSame('2 Test Street', $updated['address']);
            $this->assertSame(['A', 'B'], array_column($updated['stairways'], 'name'));
            $this->assertSame(["$name General", "$name Stairway A", "$name Stairway B"], $this->chatNames($id));

            // one stairway less and a new name: the last chat goes, the others are renamed
            [$renameStatus, $renamed] = $this->request('PUT', "/buildings/$id", ['name' => "$name 2", 'stairways' => [$stairway]], $this->admin());
            $this->assertSame(200, $renameStatus);
            $this->assertSame(['A'], array_column($renamed['stairways'], 'name'));
            $this->assertSame(["$name 2 General", "$name 2 Stairway A"], $this->chatNames($id));

            [$anaUpdate] = $this->request('PUT', "/buildings/$id", ['address' => 'x'], $this->ana());
            $this->assertSame(403, $anaUpdate);
        } finally {
            [$deleteStatus] = $this->request('DELETE', "/buildings/$id", null, $this->admin());
            $this->assertSame(200, $deleteStatus);
        }
    }

    private function chatNames(int $buildingId): array
    {
        [, $channels] = $this->request('GET', '/channels', null, $this->admin());
        return array_values(array_column(array_filter($channels, fn ($c) => $c['building_id'] === $buildingId), 'name'));
    }

    public function test_the_manager_of_a_building_lists_its_workers_and_others_cannot(): void
    {
        [$status, $workers] = $this->request('GET', '/buildings/1/workers', null, $this->ana());
        $this->assertSame(200, $status);
        $this->assertContains(self::MARKO_ID, array_column($workers, 'user_id'));

        [$omarStatus] = $this->request('GET', '/buildings/1/workers', null, $this->omar());
        [$liamStatus] = $this->request('GET', '/buildings/1/workers', null, $this->liam());
        $this->assertSame(403, $omarStatus);
        $this->assertSame(403, $liamStatus);
    }

    public function test_a_worker_can_be_added_to_and_removed_from_a_building(): void
    {
        $worker = $this->newUser(['role' => 'worker']);
        $id = $worker['user_id'];

        [$addStatus] = $this->request('POST', '/buildings/1/workers', ['user_id' => $id], $this->ana());
        $this->assertSame(201, $addStatus);
        [$twiceStatus] = $this->request('POST', '/buildings/1/workers', ['user_id' => $id], $this->ana());
        $this->assertSame(400, $twiceStatus);
        [$notWorker] = $this->request('POST', '/buildings/1/workers', ['user_id' => 2], $this->ana());
        $this->assertSame(400, $notWorker);
        [$otherManager] = $this->request('POST', '/buildings/1/workers', ['user_id' => $id], $this->omar());
        $this->assertSame(403, $otherManager);

        [$otherRemoves] = $this->request('DELETE', "/buildings/1/workers/$id", null, $this->omar());
        $this->assertSame(403, $otherRemoves);
        [$removeStatus] = $this->request('DELETE', "/buildings/1/workers/$id", null, $this->ana());
        $this->assertSame(200, $removeStatus);
    }

    public function test_open_requests_keep_a_worker_and_a_deactivated_building_is_read_only(): void
    {
        [$status, $building] = $this->request('POST', '/buildings', [
            'name' => 'API Old ' . uniqid(), 'address' => 'Test 1',
            'stairways' => [['floors' => 2, 'apartments_per_floor' => 2]],
        ], $this->admin());
        $this->assertSame(201, $status, json_encode($building));
        $id = $building['building_id'];
        $request = null;

        try {
            [, $token] = $this->chooseOwnPassword($this->newUser([
                'role' => 'resident', 'home_building_id' => $id, 'stairway_id' => $building['stairways'][0]['stairway_id'],
            ]));
            [$added] = $this->request('POST', "/buildings/$id/workers", ['user_id' => self::MARKO_ID], $this->admin());
            $this->assertContains($added, [200, 201]);
            [, $request] = $this->request('POST', '/maintenance-requests', ['title' => 'API open ticket'], $token);
            $this->request('PATCH', '/maintenance-requests/' . $request['request_id'], ['assigned_to' => self::MARKO_ID], $this->admin());

            $this->assertSame(400, $this->request('DELETE', "/buildings/$id/workers/" . self::MARKO_ID, null, $this->admin())[0]);

            $this->assertSame(200, $this->request('PUT', "/buildings/$id", ['is_active' => false], $this->admin())[0]);
            [, $channels] = $this->request('GET', '/channels', null, $token);
            $this->assertSame([], $channels);
            [, $requests] = $this->request('GET', '/maintenance-requests', null, $token);
            $this->assertSame([], $requests);
            [, $all] = $this->request('GET', '/channels', null, $this->admin());
            $general = array_values(array_filter($all, fn ($c) => $c['building_id'] === $id && $c['is_general']))[0];
            $this->assertSame(400, $this->request('POST', '/messages', ['channel_id' => $general['channel_id'], 'message_text' => 'x'], $this->admin())[0]);
            $this->assertSame(400, $this->request('DELETE', "/buildings/$id", null, $this->admin())[0]);
        } finally {
            $this->request('PUT', "/buildings/$id", ['is_active' => true], $this->admin());
            if ($request !== null) {
                $this->request('DELETE', '/maintenance-requests/' . $request['request_id'], null, $this->admin());
            }
            $this->request('DELETE', "/buildings/$id", null, $this->admin());
        }
    }

    public function test_a_worker_who_changes_role_loses_the_building_and_the_open_request(): void
    {
        $worker = $this->newUser(['role' => 'worker']);
        $id = $worker['user_id'];
        $this->assertSame(201, $this->request('POST', '/buildings/1/workers', ['user_id' => $id], $this->admin())[0]);
        [, $token] = $this->newResident();
        [, $request] = $this->request('POST', '/maintenance-requests', ['title' => 'API role change'], $token);
        $path = '/maintenance-requests/' . $request['request_id'];
        $this->assertSame(200, $this->request('PATCH', $path, ['assigned_to' => $id], $this->admin())[0]);

        [$status, $changed] = $this->request('PUT', "/users/$id", ['role' => 'resident', 'home_building_id' => 1, 'stairway_id' => 1], $this->admin());
        $this->assertSame(200, $status, json_encode($changed));

        [, $workers] = $this->request('GET', '/buildings/1/workers', null, $this->admin());
        $this->assertNotContains($id, array_column($workers, 'user_id'));
        [, $after] = $this->request('GET', $path, null, $this->admin());
        $this->assertSame('in_review', $after['status']);
        $this->assertNull($after['assigned_to']);
    }
}
