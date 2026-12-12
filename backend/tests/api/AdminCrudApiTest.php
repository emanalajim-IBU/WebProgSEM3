<?php

require_once __DIR__ . '/ApiTestCase.php';

/** Admin CRUD: channels, announcements and users through the API. */
class AdminCrudApiTest extends ApiTestCase
{
    public function test_admin_channel_cycle(): void
    {
        $name = 'API test ' . uniqid();
        [$status, $channel] = $this->request('POST', '/channels', ['name' => $name, 'type' => 'private', 'building_id' => 1], $this->admin());
        $this->assertSame(201, $status);
        $id = $channel['channel_id'];

        try {
            [$dupStatus] = $this->request('POST', '/channels', ['name' => $name], $this->admin());
            $this->assertSame(400, $dupStatus); // unique name

            [$updateStatus, $updated] = $this->request('PUT', "/channels/$id", ['type' => 'public'], $this->admin());
            $this->assertSame(200, $updateStatus);
            $this->assertSame('public', $updated['type']);
        } finally {
            [$deleteStatus] = $this->request('DELETE', "/channels/$id", null, $this->admin());
            $this->assertSame(200, $deleteStatus);
        }
    }

    public function test_admin_announcement_cycle_with_author_from_token(): void
    {
        [, $admin] = $this->request('GET', '/auth/me', null, $this->admin());

        [$status, $announcement] = $this->request('POST', '/announcements', ['created_by' => 2, 'title' => 'API test', 'content' => 'Created by the API test'], $this->admin());
        $this->assertSame(201, $status);
        $id = $announcement['announcement_id'];

        try {
            $this->assertSame($admin['user_id'], $announcement['created_by']);

            [$updateStatus, $updated] = $this->request('PUT', "/announcements/$id", ['title' => 'API test (edited)'], $this->admin());
            $this->assertSame(200, $updateStatus);
            $this->assertSame('API test (edited)', $updated['title']);

            [$liamUpdate] = $this->request('PUT', "/announcements/$id", ['title' => 'x'], $this->liam());
            $this->assertSame(403, $liamUpdate);

            // everybody reads it, only the admin writes
            foreach ([$this->liam(), $this->ana(), $this->marko()] as $token) {
                [$read] = $this->request('GET', "/announcements/$id", null, $token);
                $this->assertSame(200, $read);
            }
            [$anaCreate] = $this->request('POST', '/announcements', ['title' => 'API manager', 'content' => 'x'], $this->ana());
            [$anaDelete] = $this->request('DELETE', "/announcements/$id", null, $this->ana());
            $this->assertSame(403, $anaCreate);
            $this->assertSame(403, $anaDelete);
        } finally {
            [$deleteStatus] = $this->request('DELETE', "/announcements/$id", null, $this->admin());
            $this->assertSame(200, $deleteStatus);
        }
    }

    public function test_admin_user_cycle_with_temporary_password_and_roles(): void
    {
        $user = $this->newUser(['role' => 'worker']);
        $id = $user['user_id'];

        $this->assertSame('worker', $user['role']);
        $this->assertArrayNotHasKey('password_hash', $user);
        $this->assertNotEmpty($user['temporary_password']);

        [$updateStatus, $updated] = $this->request('PUT', "/users/$id", ['role' => 'manager'], $this->admin());
        $this->assertSame(200, $updateStatus);
        $this->assertSame('manager', $updated['role']);
        $this->assertArrayNotHasKey('temporary_password', $updated);
    }

    public function test_a_resident_needs_a_stairway_of_their_home_building(): void
    {
        [$status, $body] = $this->request('POST', '/users', ['full_name' => 'API', 'email' => 'st.' . uniqid() . '@example.com', 'role' => 'resident', 'home_building_id' => 1, 'stairway_id' => 3], $this->admin());

        $this->assertSame(400, $status);
        $this->assertArrayHasKey('stairway_id', $body['details']);
    }

    public function test_a_resident_needs_an_existing_home_building(): void
    {
        [$missing, $missingBody] = $this->request('POST', '/users', ['full_name' => 'API', 'email' => 'nb.' . uniqid() . '@example.com', 'role' => 'resident'], $this->admin());
        [$unknown] = $this->request('POST', '/users', ['full_name' => 'API', 'email' => 'nb.' . uniqid() . '@example.com', 'role' => 'resident', 'home_building_id' => 99999], $this->admin());

        $this->assertSame(400, $missing);
        $this->assertArrayHasKey('home_building_id', $missingBody['details']);
        $this->assertSame(400, $unknown);
    }
}
