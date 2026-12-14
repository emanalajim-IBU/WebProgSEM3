<?php

use PHPUnit\Framework\MockObject\MockObject;

/**
 * UserService: four roles, unique email, hashed passwords, temporary passwords, a resident needs a building,
 * managers only create residents of their buildings, the building always keeps an admin, summary.
 */
class UserServiceTest extends ServiceTestCase
{
    private UserDao&MockObject $dao;

    protected function setUp(): void
    {
        $this->dao = $this->createMock(UserDao::class);
    }

    private function service(array $user): UserService
    {
        return new UserService($user, $this->dao, $this->policy($user));
    }

    private function user(array $overrides = []): array
    {
        return array_merge(['user_id' => 5, 'full_name' => 'Mia Duran', 'email' => 'mia.duran@example.com', 'role' => 'resident', 'home_building_id' => 2], $overrides);
    }

    public function test_an_admin_cannot_delete_their_own_account(): void
    {
        $this->dao->method('getById')->willReturn(TestUsers::ADMIN);
        $this->dao->expects($this->never())->method('delete');

        $this->expectException(ApiException::class);
        $this->expectExceptionCode(400);
        $this->service(TestUsers::ADMIN)->delete(1);
    }

    public function test_an_admin_can_delete_another_user(): void
    {
        $this->dao->method('getById')->willReturn($this->user());
        $this->dao->expects($this->once())->method('delete')->with(5);

        $this->service(TestUsers::ADMIN)->delete(5);
    }

    public function test_an_admin_cannot_change_their_own_role_to_any_other_role(): void
    {
        $this->dao->method('getById')->willReturn(TestUsers::ADMIN);
        $this->dao->method('countByRole')->willReturn(2);
        $this->dao->expects($this->never())->method('update');

        foreach (['resident', 'manager', 'worker'] as $role) {
            try {
                $this->service(TestUsers::ADMIN)->update(1, ['role' => $role]);
                $this->fail("Expected ApiException for $role");
            } catch (ApiException $e) {
                $this->assertSame(400, $e->getStatus());
                $this->assertSame('You cannot change your own role', $e->getMessage());
            }
        }
    }

    public function test_the_last_admin_cannot_get_any_other_role(): void
    {
        $this->dao->method('getById')->willReturn($this->user(['user_id' => 6, 'role' => 'admin', 'home_building_id' => null]));
        $this->dao->method('countByRole')->with('admin')->willReturn(1);
        $this->dao->expects($this->never())->method('update');

        foreach (['resident', 'manager', 'worker'] as $role) {
            try {
                $this->service(TestUsers::ADMIN)->update(6, ['role' => $role]);
                $this->fail("Expected ApiException for $role");
            } catch (ApiException $e) {
                $this->assertSame(400, $e->getStatus());
                $this->assertSame('The building must keep at least one admin', $e->getMessage());
            }
        }
    }

    public function test_the_last_admin_cannot_be_deleted(): void
    {
        $this->dao->method('getById')->willReturn($this->user(['user_id' => 6, 'role' => 'admin', 'home_building_id' => null]));
        $this->dao->method('countByRole')->with('admin')->willReturn(1);
        $this->dao->expects($this->never())->method('delete');

        $this->expectException(ApiException::class);
        $this->expectExceptionCode(400);
        $this->service(TestUsers::ADMIN)->delete(6);
    }

    public function test_another_admin_can_become_a_manager_when_two_admins_exist(): void
    {
        $this->dao->method('getById')->willReturn($this->user(['user_id' => 6, 'role' => 'admin', 'home_building_id' => null]));
        $this->dao->method('countByRole')->with('admin')->willReturn(2);
        $this->dao->expects($this->once())->method('update')->with(6, ['role' => 'manager']);

        $this->service(TestUsers::ADMIN)->update(6, ['role' => 'manager']);
    }

    public function test_the_summary_contains_only_numbers(): void
    {
        $this->dao->method('countByRole')->willReturnMap([['resident', 4], ['admin', 1], ['manager', 2], ['worker', 1]]);
        $this->dao->expects($this->never())->method('getAll');

        $summary = $this->service(TestUsers::LIAM)->summary();

        $this->assertSame(['residents' => 4, 'admins' => 1, 'managers' => 2, 'workers' => 1], $summary);
    }

    public function test_an_email_that_is_already_used_is_400(): void
    {
        $this->dao->method('getByEmail')->willReturn(['user_id' => 2, 'email' => 'liam.novak@example.com']);

        try {
            $this->service(TestUsers::ADMIN)->create(['full_name' => 'Copy', 'email' => 'liam.novak@example.com', 'password' => 'Secret123', 'home_building_id' => 1, 'stairway_id' => 1]);
            $this->fail('Expected ApiException');
        } catch (ApiException $e) {
            $this->assertSame(400, $e->getStatus());
            $this->assertArrayHasKey('email', $e->getDetails());
        }
    }

    public function test_nobody_changes_their_own_password_through_the_users_route(): void
    {
        $this->dao->method('getById')->willReturn(TestUsers::ADMIN);
        $this->dao->expects($this->never())->method('update');

        $this->expectException(ApiException::class);
        $this->service(TestUsers::ADMIN)->update(1, ['password' => 'Secret123']);
    }

    public function test_the_password_is_stored_only_as_a_hash_and_must_be_changed(): void
    {
        $this->dao->method('getByEmail')->willReturn(null);
        $this->dao->expects($this->once())->method('insert')
            ->with($this->callback(function (array $data) {
                return !isset($data['password']) && password_verify('Secret123', $data['password_hash']) && $data['must_change_password'] === 1;
            }))
            ->willReturn(8);
        $this->dao->method('getById')->willReturn($this->user(['user_id' => 8, 'role' => 'worker', 'home_building_id' => null]));

        $created = $this->service(TestUsers::ADMIN)->create(['full_name' => 'New', 'email' => 'new@example.com', 'password' => 'Secret123', 'role' => 'worker']);

        $this->assertArrayNotHasKey('temporary_password', $created);   // the creator chose it, nothing to hand out
    }

    public function test_without_a_password_a_random_temporary_one_is_generated_and_returned_once(): void
    {
        $this->dao->method('getByEmail')->willReturn(null);
        $saved = null;
        $this->dao->expects($this->once())->method('insert')->willReturnCallback(function (array $data) use (&$saved) {
            $saved = $data;
            return 8;
        });
        $this->dao->method('getById')->willReturn($this->user(['user_id' => 8]));

        $created = $this->service(TestUsers::ADMIN)->create(['full_name' => 'New', 'email' => 'new@example.com', 'home_building_id' => 2, 'stairway_id' => 3]);

        $this->assertSame(12, strlen($created['temporary_password']));
        $this->assertTrue(password_verify($created['temporary_password'], $saved['password_hash']));
        $this->assertSame(1, $saved['must_change_password']);
        $this->assertArrayNotHasKey('temporary_password', $saved);   // never stored in plain text
    }

    public function test_two_generated_passwords_differ(): void
    {
        $this->dao->method('getByEmail')->willReturn(null);
        $this->dao->method('insert')->willReturn(8);
        $this->dao->method('getById')->willReturn($this->user(['user_id' => 8]));
        $service = $this->service(TestUsers::ADMIN);

        $first = $service->create(['full_name' => 'A', 'email' => 'a@example.com', 'home_building_id' => 2, 'stairway_id' => 3])['temporary_password'];
        $second = $service->create(['full_name' => 'B', 'email' => 'b@example.com', 'home_building_id' => 2, 'stairway_id' => 3])['temporary_password'];

        $this->assertNotSame($first, $second);
    }

    public function test_a_resident_needs_a_home_building_that_exists(): void
    {
        $this->dao->method('getByEmail')->willReturn(null);
        $this->dao->expects($this->never())->method('insert');

        foreach ([[], ['home_building_id' => 99]] as $extra) {
            try {
                $this->service(TestUsers::ADMIN)->create($extra + ['full_name' => 'New', 'email' => 'new@example.com', 'password' => 'Secret123']);
                $this->fail('Expected ApiException');
            } catch (ApiException $e) {
                $this->assertSame(400, $e->getStatus());
                $this->assertArrayHasKey('home_building_id', $e->getDetails());
            }
        }
    }

    public function test_a_manager_creates_a_resident_in_their_own_building(): void
    {
        $this->dao->method('getByEmail')->willReturn(null);
        $this->dao->expects($this->once())->method('insert')
            ->with($this->callback(fn (array $data) => $data['role'] === 'resident' && $data['home_building_id'] === 1))
            ->willReturn(8);
        $this->dao->method('getById')->willReturn($this->user(['user_id' => 8, 'home_building_id' => 1]));

        $this->service(TestUsers::ANA)->create(['full_name' => 'New Resident', 'email' => 'new@example.com', 'home_building_id' => 1, 'stairway_id' => 1]);
    }

    public function test_a_manager_cannot_create_residents_elsewhere_or_other_roles(): void
    {
        $this->dao->method('getByEmail')->willReturn(null);
        $this->dao->expects($this->never())->method('insert');

        foreach ([['home_building_id' => 2, 'stairway_id' => 3], ['home_building_id' => 1, 'role' => 'admin'], ['home_building_id' => 1, 'role' => 'worker']] as $extra) {
            try {
                $this->service(TestUsers::ANA)->create($extra + ['full_name' => 'New', 'email' => 'new@example.com']);
                $this->fail('Expected ApiException for ' . json_encode($extra));
            } catch (ApiException $e) {
                $this->assertSame(403, $e->getStatus());
            }
        }
    }

    public function test_a_manager_sees_only_the_users_of_their_buildings(): void
    {
        $this->dao->expects($this->once())->method('getAllInBuildings')->with([1])->willReturn([]);
        $this->dao->expects($this->never())->method('getAll');

        $this->service(TestUsers::ANA)->listFiltered([]);
    }

    public function test_a_manager_cannot_open_a_resident_of_another_building(): void
    {
        $this->dao->method('getById')->willReturn($this->user(['home_building_id' => 2]));

        $this->expectException(ApiException::class);
        $this->expectExceptionCode(403);
        $this->service(TestUsers::ANA)->getById(5);
    }

    public function test_a_manager_changes_and_deletes_a_resident_of_their_building(): void
    {
        $this->dao->method('getById')->willReturn($this->user(['home_building_id' => 1]));
        $this->dao->method('getByEmail')->willReturn(null);
        $this->dao->expects($this->once())->method('update')->with(5, ['full_name' => 'Renamed']);
        $this->dao->expects($this->once())->method('delete')->with(5);

        $this->service(TestUsers::ANA)->update(5, ['full_name' => 'Renamed']);
        $this->service(TestUsers::ANA)->delete(5);
    }

    public function test_a_manager_cannot_change_other_roles_or_move_a_resident_away(): void
    {
        $this->dao->expects($this->never())->method('update');
        $this->dao->expects($this->never())->method('delete');
        $this->dao->method('getByEmail')->willReturn(null);

        // another building's resident, an admin and a worker
        foreach ([$this->user(['home_building_id' => 2]), $this->user(['role' => 'admin']), $this->user(['role' => 'worker', 'home_building_id' => null])] as $target) {
            $dao = $this->createMock(UserDao::class);
            $dao->method('getById')->willReturn($target);
            $dao->expects($this->never())->method('delete');
            try {
                (new UserService(TestUsers::ANA, $dao, $this->policy(TestUsers::ANA)))->delete(5);
                $this->fail('Expected ApiException');
            } catch (ApiException $e) {
                $this->assertSame(403, $e->getStatus());
            }
        }

        // own resident, but a new role or a building that is not theirs
        $this->dao->method('getById')->willReturn($this->user(['home_building_id' => 1]));
        foreach ([['role' => 'manager'], ['home_building_id' => 2]] as $change) {
            try {
                $this->service(TestUsers::ANA)->update(5, $change);
                $this->fail('Expected ApiException');
            } catch (ApiException $e) {
                $this->assertSame(403, $e->getStatus());
            }
        }
    }

    public function test_a_new_resident_needs_a_stairway_of_their_home_building(): void
    {
        $this->dao->expects($this->never())->method('insert');

        foreach ([[], ['stairway_id' => 3], ['stairway_id' => 99]] as $extra) {
            try {
                $this->service(TestUsers::ADMIN)->create($extra + ['full_name' => 'New', 'email' => 'new@example.com', 'home_building_id' => 1]);
                $this->fail('Expected ApiException');
            } catch (ApiException $e) {
                $this->assertSame(400, $e->getStatus());
                $this->assertArrayHasKey('stairway_id', $e->getDetails());
            }
        }
    }

    public function test_a_new_home_building_clears_the_old_stairway(): void
    {
        $this->dao->method('getById')->willReturn($this->user(['stairway_id' => 3]));
        $this->dao->expects($this->once())->method('update')->with(5, ['home_building_id' => 1, 'stairway_id' => null]);

        $this->service(TestUsers::ADMIN)->update(5, ['home_building_id' => 1]);
    }

    public function test_the_same_home_building_keeps_the_stairway(): void
    {
        $this->dao->method('getById')->willReturn($this->user(['stairway_id' => 3]));
        $this->dao->expects($this->once())->method('update')->with(5, ['home_building_id' => 2]);

        $this->service(TestUsers::ADMIN)->update(5, ['home_building_id' => '2']);
    }

    public function test_a_manager_sets_the_stairway_of_their_resident(): void
    {
        $this->dao->method('getById')->willReturn($this->user(['home_building_id' => 1]));
        $this->dao->expects($this->once())->method('update')->with(5, ['stairway_id' => 2]);

        $this->service(TestUsers::ANA)->update(5, ['stairway_id' => 2]);
    }

    public function test_managers_elsewhere_residents_and_workers_cannot_set_a_stairway(): void
    {
        $this->dao->method('getById')->willReturn($this->user(['home_building_id' => 2]));
        $this->dao->expects($this->never())->method('update');

        foreach ([TestUsers::ANA, TestUsers::LIAM, TestUsers::MARKO] as $user) {
            try {
                $this->service($user)->update(5, ['stairway_id' => 3]);
                $this->fail('Expected ApiException');
            } catch (ApiException $e) {
                $this->assertSame(403, $e->getStatus());
            }
        }
    }

    public function test_a_short_password_and_a_bad_email_are_both_reported(): void
    {
        try {
            $this->service(TestUsers::ADMIN)->create(['full_name' => 'New', 'email' => 'not-an-email', 'password' => 'short', 'role' => 'worker']);
            $this->fail('Expected ApiException');
        } catch (ApiException $e) {
            $this->assertSame(400, $e->getStatus());
            $this->assertArrayHasKey('email', $e->getDetails());
            $this->assertArrayHasKey('password', $e->getDetails());
        }
    }

    public function test_a_password_set_by_an_admin_for_somebody_else_is_temporary(): void
    {
        $this->dao->method('getById')->willReturn($this->user());
        $this->dao->expects($this->once())->method('update')
            ->with(5, $this->callback(fn (array $data) => $data['must_change_password'] === 1 && isset($data['password_hash'])));

        $this->service(TestUsers::ADMIN)->update(5, ['password' => 'ResetPass1']);
    }

    public function test_leaving_a_role_drops_its_buildings_and_open_requests(): void
    {
        foreach (['manager' => [1, 0], 'worker' => [0, 1], 'resident' => [0, 0]] as $oldRole => [$managerCalls, $workerCalls]) {
            $dao = $this->createMock(UserDao::class);
            $dao->method('getById')->willReturn($this->user(['role' => $oldRole, 'stairway_id' => null]));
            $buildings = $this->createMock(BuildingDao::class);
            $requests = $this->createMock(MaintenanceRequestDao::class);
            $buildings->expects($this->exactly($managerCalls))->method('clearManager')->with(5);
            $buildings->expects($this->exactly($workerCalls))->method('removeWorkerEverywhere')->with(5);
            $requests->expects($this->exactly($workerCalls))->method('unassignOpen')->with(5);
            $policy = new AccessPolicy(TestUsers::ADMIN, $this->createMock(BuildingDao::class));
            $service = new UserService(TestUsers::ADMIN, $dao, $policy, $buildings, $requests);

            $service->update(5, ['role' => $oldRole === 'resident' ? 'manager' : 'admin']);
        }
    }
}
