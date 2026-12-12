<?php

use PHPUnit\Framework\MockObject\MockObject;

/** BuildingService: admins manage buildings, stairways and their chats; managers the workers; everybody sees only their own buildings. */
class BuildingServiceTest extends ServiceTestCase
{
    private BuildingDao&MockObject $dao;
    private UserDao&MockObject $users;
    private StairwayDao&MockObject $stairways;
    private ChannelDao&MockObject $channels;
    private MaintenanceRequestDao&MockObject $requests;

    protected function setUp(): void
    {
        $this->dao = $this->createMock(BuildingDao::class);
        $this->users = $this->createMock(UserDao::class);
        $this->stairways = $this->createMock(StairwayDao::class);
        $this->channels = $this->createMock(ChannelDao::class);
        $this->requests = $this->createMock(MaintenanceRequestDao::class);
    }

    private function service(array $user): BuildingService
    {
        // the same BuildingDao mock for the service and the policy: Ana manages building 1
        $this->dao->method('getManagedIds')->willReturn([1]);
        $this->dao->method('getServedIds')->willReturn([1, 2]);
        return new BuildingService($user, $this->dao, $this->users, new AccessPolicy($user, $this->dao), $this->stairways, $this->channels, $this->requests);
    }

    public function test_an_admin_lists_every_building(): void
    {
        $this->dao->expects($this->once())->method('getAll')->willReturn([]);

        $this->service(TestUsers::ADMIN)->listFiltered([]);
    }

    public function test_a_resident_only_lists_their_own_building(): void
    {
        $this->dao->expects($this->once())->method('getByIds')->with([1])->willReturn([]);

        $this->service(TestUsers::LIAM)->listFiltered([]);
    }

    private const TWO = [['floors' => 6, 'apartments_per_floor' => 3], ['floors' => 5, 'apartments_per_floor' => 2]];

    private function stairway(int $id, string $name): array
    {
        return ['stairway_id' => $id, 'building_id' => 1, 'name' => $name, 'floors' => 6, 'apartments_per_floor' => 3];
    }

    public function test_every_role_gets_the_stairways_with_its_building(): void
    {
        $this->dao->method('getById')->willReturn(['building_id' => 1]);
        $this->stairways->method('getByBuildingIds')->willReturn([$this->stairway(1, 'A')]);
        $expected = [['stairway_id' => 1, 'name' => 'A', 'floors' => 6, 'apartments_per_floor' => 3]];

        foreach ([TestUsers::ADMIN, TestUsers::ANA, TestUsers::LIAM, TestUsers::MARKO] as $user) {
            $this->assertSame($expected, $this->service($user)->getById(1)['stairways']);
        }
    }

    public function test_a_new_building_gets_stairways_a_and_b_and_their_chats(): void
    {
        $this->dao->method('insert')->willReturn(3);
        $this->dao->method('getById')->willReturn(['building_id' => 3, 'name' => 'New Tower']);
        $this->stairways->method('getByBuildingIds')->willReturnOnConsecutiveCalls(
            [],                                                   // before saving
            [$this->stairway(5, 'A'), $this->stairway(6, 'B')],   // for the chats
            []                                                    // for the answer
        );
        $names = [];
        $this->stairways->expects($this->exactly(2))->method('insert')->willReturnCallback(function (array $data) use (&$names) {
            $names[] = $data['name'];
            return 5;
        });
        $chats = [];
        $this->channels->method('insert')->willReturnCallback(function (array $data) use (&$chats) {
            $chats[] = $data;
            return 9;
        });

        $this->service(TestUsers::ADMIN)->create(['name' => 'New Tower', 'address' => 'Somewhere 1', 'stairways' => self::TWO]);

        $this->assertSame(['A', 'B'], $names);
        $this->assertSame(['New Tower General', 'New Tower Stairway A', 'New Tower Stairway B'], array_column($chats, 'name'));
        $this->assertSame(['name' => 'New Tower General', 'type' => 'public', 'building_id' => 3, 'is_general' => 1], $chats[0]);
        $this->assertSame(6, $chats[2]['stairway_id']);
    }

    public function test_an_invalid_stairway_list_is_400(): void
    {
        $this->dao->expects($this->never())->method('insert');
        $ok = self::TWO[0];

        foreach ([null, [], array_fill(0, 5, $ok), [['floors' => 101, 'apartments_per_floor' => 1]], [['floors' => 1, 'apartments_per_floor' => 51]], [['floors' => 1]], ['x']] as $list) {
            try {
                $this->service(TestUsers::ADMIN)->create(['name' => 'New Tower', 'address' => 'Somewhere 1', 'stairways' => $list]);
                $this->fail('Expected ApiException for ' . json_encode($list));
            } catch (ApiException $e) {
                $this->assertSame(400, $e->getStatus());
                $this->assertArrayHasKey('stairways', $e->getDetails());
            }
        }
    }

    public function test_a_shorter_list_removes_the_last_stairway(): void
    {
        $this->dao->method('getById')->willReturn(['building_id' => 1, 'name' => 'Maple Court']);
        $this->stairways->method('getByBuildingIds')->willReturn([$this->stairway(1, 'A'), $this->stairway(2, 'B')]);
        $this->stairways->expects($this->once())->method('update')->with(1, self::TWO[0]);
        $this->stairways->expects($this->once())->method('delete')->with(2);
        $this->stairways->expects($this->never())->method('insert');
        $this->dao->expects($this->never())->method('update');   // only stairways were sent

        $this->service(TestUsers::ADMIN)->update(1, ['stairways' => [self::TWO[0]]]);
    }

    public function test_renaming_a_building_renames_its_general_and_stairway_chats_only(): void
    {
        $this->dao->method('getById')->willReturn(['building_id' => 1, 'name' => 'Maple Court']);
        $this->stairways->method('getByBuildingIds')->willReturn([$this->stairway(1, 'A')]);
        $this->channels->method('getByBuildingId')->willReturn([
            ['channel_id' => 2, 'name' => 'Maple Court General', 'stairway_id' => null, 'is_general' => 1],
            ['channel_id' => 4, 'name' => 'Maple Court Stairway A', 'stairway_id' => 1, 'is_general' => 0],
            ['channel_id' => 8, 'name' => 'Maple Court_1', 'stairway_id' => null, 'is_general' => 0],
        ]);
        $renamed = [];
        $this->channels->method('update')->willReturnCallback(function (int $id, array $data) use (&$renamed) {
            $renamed[$id] = $data['name'];
            return 1;
        });
        $this->channels->expects($this->never())->method('insert');

        $this->service(TestUsers::ADMIN)->update(1, ['name' => 'Oak Court']);

        $this->assertSame([2 => 'Oak Court General', 4 => 'Oak Court Stairway A'], $renamed);
    }

    public function test_managers_workers_and_residents_cannot_change_buildings_or_stairways(): void
    {
        $this->dao->method('getById')->willReturn(['building_id' => 1, 'name' => 'Maple Court']);
        $this->stairways->expects($this->never())->method('update');
        $this->stairways->expects($this->never())->method('insert');

        foreach ([TestUsers::ANA, TestUsers::MARKO, TestUsers::LIAM] as $user) {
            try {
                $this->service($user)->update(1, ['stairways' => self::TWO]);
                $this->fail('Expected ApiException');
            } catch (ApiException $e) {
                $this->assertSame(403, $e->getStatus());
            }
        }
    }

    public function test_only_admins_create_buildings(): void
    {
        $this->dao->expects($this->never())->method('insert');

        $this->expectException(ApiException::class);
        $this->expectExceptionCode(403);
        $this->service(TestUsers::ANA)->create(['name' => 'New Tower', 'address' => 'Somewhere 1']);
    }

    public function test_the_manager_of_a_building_must_have_the_role_manager(): void
    {
        $this->dao->method('getByName')->willReturn(null);
        $this->users->method('getById')->willReturn(TestUsers::LIAM);   // a resident
        $this->dao->expects($this->never())->method('insert');

        try {
            $this->service(TestUsers::ADMIN)->create(['name' => 'New Tower', 'address' => 'Somewhere 1', 'manager_id' => 2]);
            $this->fail('Expected ApiException');
        } catch (ApiException $e) {
            $this->assertSame(400, $e->getStatus());
            $this->assertArrayHasKey('manager_id', $e->getDetails());
        }
    }

    public function test_a_manager_adds_a_worker_to_their_building(): void
    {
        $this->dao->method('getById')->willReturn(['building_id' => 1]);
        $this->users->method('getById')->willReturn(TestUsers::MARKO);
        $this->dao->method('isWorkerOf')->willReturn(false);
        $this->dao->expects($this->once())->method('addWorker')->with(1, 8);
        $this->dao->method('getWorkers')->willReturn([['user_id' => 8]]);

        $this->assertCount(1, $this->service(TestUsers::ANA)->addWorker(1, ['user_id' => 8]));
    }

    public function test_a_manager_cannot_add_a_worker_to_another_building(): void
    {
        $this->dao->method('getById')->willReturn(['building_id' => 2]);
        $this->dao->expects($this->never())->method('addWorker');

        $this->expectException(ApiException::class);
        $this->expectExceptionCode(403);
        $this->service(TestUsers::ANA)->addWorker(2, ['user_id' => 8]);
    }

    public function test_only_a_worker_can_be_added_as_a_worker(): void
    {
        $this->dao->method('getById')->willReturn(['building_id' => 1]);
        $this->users->method('getById')->willReturn(TestUsers::LIAM);
        $this->dao->expects($this->never())->method('addWorker');

        $this->expectException(ApiException::class);
        $this->expectExceptionCode(400);
        $this->service(TestUsers::ADMIN)->addWorker(1, ['user_id' => 2]);
    }

    public function test_removing_a_worker_who_does_not_serve_the_building_is_404(): void
    {
        $this->dao->method('getById')->willReturn(['building_id' => 1]);
        $this->dao->method('removeWorker')->willReturn(0);

        $this->expectException(ApiException::class);
        $this->expectExceptionCode(404);
        $this->service(TestUsers::ADMIN)->removeWorker(1, 8);
    }

    public function test_a_worker_with_open_requests_cannot_be_removed(): void
    {
        $this->dao->method('getById')->willReturn(['building_id' => 1]);
        $this->requests->method('countOpenForWorker')->with(1, 8)->willReturn(2);
        $this->dao->expects($this->never())->method('removeWorker');

        foreach ([TestUsers::ADMIN, TestUsers::ANA] as $user) {
            try {
                $this->service($user)->removeWorker(1, 8);
                $this->fail('expected 400');
            } catch (ApiException $e) {
                $this->assertSame(400, $e->getCode());
            }
        }
    }

    public function test_a_deactivated_building_can_only_be_activated_again(): void
    {
        $this->dao->method('getById')->willReturn(['building_id' => 1, 'name' => 'Old', 'is_active' => 0]);
        $this->dao->expects($this->never())->method('delete');
        $this->dao->expects($this->once())->method('update')->with(1, ['is_active' => 1]);

        foreach ([fn () => $this->service(TestUsers::ADMIN)->delete(1),
                  fn () => $this->service(TestUsers::ADMIN)->update(1, ['name' => 'New'])] as $call) {
            try {
                $call();
                $this->fail('expected 400');
            } catch (ApiException $e) {
                $this->assertSame(400, $e->getCode());
            }
        }
        $this->service(TestUsers::ADMIN)->update(1, ['is_active' => true]);
    }
}
