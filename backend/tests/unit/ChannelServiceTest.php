<?php

use PHPUnit\Framework\MockObject\MockObject;

/** ChannelService: who sees which channel, only admins write, unique and reserved names. */
class ChannelServiceTest extends ServiceTestCase
{
    private ChannelDao&MockObject $dao;

    protected function setUp(): void
    {
        $this->dao = $this->createMock(ChannelDao::class);
    }

    private function service(array $user): ChannelService
    {
        return new ChannelService($user, $this->dao, $this->policy($user));
    }

    private function channel(int $id, string $type, ?int $building, ?int $request = null, int $requester = 2, ?int $stairway = null, int $general = 0): array
    {
        return ['stairway_id' => $stairway, 'is_general' => $general, 'channel_id' => $id, 'name' => "c$id", 'type' => $type, 'building_id' => $building,
            'request_id' => $request, 'requester_id' => $request === null ? null : $requester, 'assigned_to' => $request === null ? null : 8];
    }

    public function test_each_role_only_gets_the_channels_it_may_read(): void
    {
        $this->dao->method('getAll')->willReturn([
            $this->channel(1, 'private', null),                          // committee
            $this->channel(2, 'public', 1, general: 1),
            $this->channel(3, 'public', 2, general: 1),
            $this->channel(4, 'public', 1, stairway: 1),
            $this->channel(5, 'public', 1, stairway: 2),
            $this->channel(7, 'private', 1, 1),                          // ticket of Liam's request
            $this->channel(8, 'private', 2, 3, 4),                       // ticket of somebody else
        ]);
        $ids = fn (array $user) => array_column($this->service($user)->listFiltered([]), 'channel_id');

        $this->assertSame([1, 2, 3, 4, 5, 7, 8], $ids(TestUsers::ADMIN));
        $this->assertSame([1, 2, 4, 5, 7], $ids(TestUsers::ANA));
        $this->assertSame([2, 4, 7], $ids(TestUsers::LIAM));
        $this->assertSame([7, 8], $ids(TestUsers::MARKO));
    }

    public function test_a_resident_opening_a_private_channel_gets_403(): void
    {
        $this->dao->method('getById')->willReturn($this->channel(4, 'private', null));

        $this->expectException(ApiException::class);
        $this->expectExceptionCode(403);
        $this->service(TestUsers::LIAM)->getById(4);
    }

    public function test_an_admin_can_create_an_extra_building_channel(): void
    {
        $this->dao->method('getByName')->willReturn(null);
        $this->dao->expects($this->once())->method('insert')
            ->with(['name' => 'Garden', 'type' => 'public', 'building_id' => 1])
            ->willReturn(9);
        $this->dao->method('getById')->willReturn($this->channel(9, 'public', 1));

        $this->service(TestUsers::ADMIN)->create(['name' => 'Garden', 'building_id' => 1, 'is_general' => 1, 'stairway_id' => 1]);
    }

    public function test_a_channel_without_a_building_is_always_private(): void
    {
        $this->dao->method('getByName')->willReturn(null);
        $this->dao->expects($this->once())->method('insert')->with(['name' => 'Board', 'type' => 'private', 'building_id' => null])->willReturn(9);
        $this->dao->method('getById')->willReturn($this->channel(9, 'private', null));
        $this->dao->expects($this->once())->method('update')->with(9, ['type' => 'private']);

        $this->service(TestUsers::ADMIN)->create(['name' => 'Board', 'type' => 'public']);
        $this->service(TestUsers::ADMIN)->update(9, ['type' => 'public']);
    }

    public function test_managers_workers_and_residents_cannot_create_change_or_delete_channels(): void
    {
        $this->dao->method('getById')->willReturn($this->channel(9, 'public', 1));
        $this->dao->expects($this->never())->method('insert');
        $this->dao->expects($this->never())->method('update');
        $this->dao->expects($this->never())->method('delete');

        foreach ([TestUsers::ANA, TestUsers::MARKO, TestUsers::LIAM] as $user) {
            $service = $this->service($user);
            foreach ([
                fn () => $service->create(['name' => 'Garden', 'building_id' => 1]),
                fn () => $service->update(9, ['name' => 'Yard']),
                fn () => $service->delete(9),
            ] as $write) {
                try {
                    $write();
                    $this->fail('Expected ApiException for ' . $user['role']);
                } catch (ApiException $e) {
                    $this->assertSame(403, $e->getStatus());
                }
            }
        }
    }

    public function test_general_and_stairway_chats_cannot_be_changed_or_deleted_by_hand(): void
    {
        $general = $this->channel(2, 'public', 1, general: 1);
        $stairway = $this->channel(4, 'public', 1, stairway: 1);
        $this->dao->method('getById')->willReturnCallback(fn (int $id) => $id === 2 ? $general : $stairway);
        $this->dao->expects($this->never())->method('update');
        $this->dao->expects($this->never())->method('delete');
        $service = $this->service(TestUsers::ADMIN);

        foreach ([2, 4] as $id) {
            foreach ([fn () => $service->update($id, ['name' => 'Other']), fn () => $service->delete($id)] as $write) {
                try {
                    $write();
                    $this->fail('Expected ApiException');
                } catch (ApiException $e) {
                    $this->assertSame(403, $e->getStatus());
                }
            }
        }
    }

    public function test_the_names_of_building_chats_are_reserved(): void
    {
        $this->dao->method('getByName')->willReturn(null);
        $this->dao->expects($this->never())->method('insert');

        foreach (['New Tower General', 'New Tower Stairway C'] as $name) {
            try {
                $this->service(TestUsers::ADMIN)->create(['name' => $name]);
                $this->fail('Expected ApiException');
            } catch (ApiException $e) {
                $this->assertArrayHasKey('name', $e->getDetails());
            }
        }
    }

    public function test_ticket_chats_cannot_be_deleted_by_hand(): void
    {
        $this->dao->method('getById')->willReturn($this->channel(7, 'private', 1, 1));
        $this->dao->expects($this->never())->method('delete');

        $this->expectException(ApiException::class);
        $this->expectExceptionCode(403);
        $this->service(TestUsers::ADMIN)->delete(7);
    }

    public function test_a_duplicate_channel_name_is_400(): void
    {
        $this->dao->method('getByName')->willReturn(['channel_id' => 1, 'name' => 'General', 'type' => 'public']);
        $this->dao->expects($this->never())->method('insert');

        try {
            $this->service(TestUsers::ADMIN)->create(['name' => 'General']);
            $this->fail('Expected ApiException');
        } catch (ApiException $e) {
            $this->assertSame(400, $e->getStatus());
            $this->assertArrayHasKey('name', $e->getDetails());
        }
    }

    public function test_the_names_of_ticket_chats_are_reserved(): void
    {
        $this->dao->method('getByName')->willReturn(null);

        $this->expectException(ApiException::class);
        $this->expectExceptionCode(400);
        $this->service(TestUsers::ADMIN)->create(['name' => 'Maple Court_5']);
    }

    public function test_an_unknown_channel_type_is_400(): void
    {
        $this->dao->method('getByName')->willReturn(null);

        $this->expectException(ApiException::class);
        $this->expectExceptionCode(400);
        $this->service(TestUsers::ADMIN)->create(['name' => 'Garden', 'type' => 'secret']);
    }
}
