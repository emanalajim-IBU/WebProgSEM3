<?php

use PHPUnit\Framework\MockObject\MockObject;

/**
 * MaintenanceRequestService: who sees which request, who may change what, the assignment that opens
 * the ticket chat, status changes per role.
 */
class MaintenanceRequestServiceTest extends ServiceTestCase
{
    private MaintenanceRequestDao&MockObject $dao;
    private ChannelDao&MockObject $channels;
    private UserDao&MockObject $users;

    protected function setUp(): void
    {
        $this->dao = $this->createMock(MaintenanceRequestDao::class);
        $this->channels = $this->createMock(ChannelDao::class);
        $this->users = $this->createMock(UserDao::class);
    }

    private function service(array $user): MaintenanceRequestService
    {
        return new MaintenanceRequestService($user, $this->dao, $this->channels, $this->users, $this->policy($user));
    }

    /** Liam's request 1 in building 1 */
    private function request(array $overrides = []): array
    {
        return array_merge([
            'request_id' => 1, 'user_id' => 2, 'building_id' => 1, 'assigned_to' => null,
            'building_name' => 'Maple Court', 'title' => 'Broken light', 'category' => 'electrical', 'priority' => 'normal', 'status' => 'new',
        ], $overrides);
    }

    // ----- create -----

    public function test_the_requester_and_the_building_come_from_the_logged_in_resident_not_the_body(): void
    {
        $this->dao->expects($this->once())->method('insert')
            ->with(['user_id' => 2, 'building_id' => 1, 'status' => 'new', 'title' => 'Broken lamp', 'category' => 'other', 'priority' => 'normal'])
            ->willReturn(10);
        $this->dao->method('getById')->willReturn($this->request(['request_id' => 10, 'title' => 'Broken lamp']));

        // tries to create it for Sofia, in building 2, already resolved
        $created = $this->service(TestUsers::LIAM)
            ->create(['user_id' => 3, 'building_id' => 2, 'status' => 'done', 'title' => 'Broken lamp']);

        $this->assertSame(2, $created['user_id']);
    }

    public function test_only_residents_and_managers_with_a_home_building_create_requests(): void
    {
        $this->dao->expects($this->never())->method('insert');

        // admin and worker: 403; a manager without a home building: 400
        foreach ([TestUsers::ADMIN, TestUsers::MARKO] as $user) {
            try {
                $this->service($user)->create(['title' => 'Broken lamp']);
                $this->fail('Expected ApiException');
            } catch (ApiException $e) {
                $this->assertSame(403, $e->getStatus());
            }
        }
    }

    public function test_a_manager_who_lives_in_a_building_creates_a_request_for_it(): void
    {
        $ana = array_merge(TestUsers::ANA, ['home_building_id' => 2]);
        $this->dao->expects($this->once())->method('insert')
            ->with(['user_id' => 6, 'building_id' => 2, 'status' => 'new', 'title' => 'Noisy pipe', 'category' => 'other', 'priority' => 'normal'])
            ->willReturn(11);
        $this->dao->method('getById')->willReturn($this->request(['request_id' => 11, 'user_id' => 6, 'building_id' => 2]));

        $this->service($ana)->create(['title' => 'Noisy pipe', 'building_id' => 1]);

        // a manager without a home building has nothing to report
        try {
            $this->service(TestUsers::ANA)->create(['title' => 'x']);
            $this->fail('Expected ApiException');
        } catch (ApiException $e) {
            $this->assertSame(400, $e->getStatus());
        }
    }

    public function test_a_manager_is_only_a_resident_in_the_building_they_do_not_manage(): void
    {
        // Ana (manager of building 1) lives in building 2: her own request there
        $ana = array_merge(TestUsers::ANA, ['home_building_id' => 2]);
        $own = $this->request(['request_id' => 11, 'user_id' => 6, 'building_id' => 2]);
        $this->dao->method('getById')->willReturn($own);
        $this->dao->expects($this->once())->method('update')->with(11, ['status' => 'cancelled']);

        $this->service($ana)->update(11, ['status' => 'cancelled']); // may cancel while new

        foreach ([['priority' => 'urgent'], ['assigned_to' => 8], ['status' => 'done']] as $change) {
            try {
                $this->service($ana)->update(11, $change);   // no management powers there
                $this->fail('Expected ApiException');
            } catch (ApiException $e) {
                $this->assertSame(403, $e->getStatus());
            }
        }
    }

    public function test_a_resident_without_a_building_gets_400(): void
    {
        $this->expectException(ApiException::class);
        $this->expectExceptionCode(400);
        $this->service(array_merge(TestUsers::LIAM, ['home_building_id' => null]))->create(['title' => 'Broken lamp']);
    }

    public function test_a_request_without_title_is_400_with_details(): void
    {
        try {
            $this->service(TestUsers::LIAM)->create(['category' => 'plumbing']);
            $this->fail('Expected ApiException');
        } catch (ApiException $e) {
            $this->assertSame(400, $e->getStatus());
            $this->assertArrayHasKey('title', $e->getDetails());
        }
    }

    public function test_an_unknown_category_is_400(): void
    {
        $this->expectException(ApiException::class);
        $this->expectExceptionCode(400);
        $this->service(TestUsers::LIAM)->create(['title' => 'Leak', 'category' => 'magic']);
    }

    // ----- who sees what -----

    public function test_the_list_is_limited_by_role(): void
    {
        $seen = [];
        $this->dao->method('getAllWithRequester')->willReturnCallback(function (array $filters) use (&$seen) {
            $seen[] = $filters;
            return [];
        });

        $this->service(TestUsers::LIAM)->listFiltered(['user_id' => '3']);   // asking for Sofia's requests
        $this->service(TestUsers::ANA)->listFiltered([]);
        $this->service(TestUsers::MARKO)->listFiltered(['status' => 'assigned']);
        $this->service(TestUsers::ADMIN)->listFiltered([]);

        $this->assertSame(['user_id' => 2], $seen[0]);
        $this->assertSame(['building_ids' => [1], 'also_user_id' => 6], $seen[1]);
        $this->assertSame(['status' => 'assigned', 'assigned_to' => 8], $seen[2]);
        $this->assertSame([], $seen[3]);
    }

    public function test_an_unknown_status_filter_is_400(): void
    {
        $this->expectException(ApiException::class);
        $this->expectExceptionCode(400);
        $this->service(TestUsers::LIAM)->listFiltered(['status' => 'open']);
    }

    public function test_a_neighbour_cannot_open_the_request(): void
    {
        $this->dao->method('getById')->willReturn($this->request());

        $this->expectException(ApiException::class);
        $this->expectExceptionCode(403);
        $this->service(TestUsers::SOFIA)->getById(1);
    }

    public function test_a_missing_request_is_404(): void
    {
        $this->dao->method('getById')->willReturn(null);

        $this->expectException(ApiException::class);
        $this->expectExceptionCode(404);
        $this->service(TestUsers::ADMIN)->getById(999);
    }

    // ----- resident -----

    public function test_a_resident_can_cancel_a_new_request(): void
    {
        $this->dao->method('getById')->willReturn($this->request());
        $this->dao->expects($this->once())->method('update')->with(1, ['status' => 'cancelled']);

        $this->service(TestUsers::LIAM)->update(1, ['status' => 'cancelled']);
    }

    public function test_a_resident_cannot_cancel_once_a_worker_is_assigned(): void
    {
        $this->dao->method('getById')->willReturn($this->request(['status' => 'assigned', 'assigned_to' => 8]));
        $this->dao->expects($this->never())->method('update');

        $this->expectException(ApiException::class);
        $this->expectExceptionCode(403);
        $this->service(TestUsers::LIAM)->update(1, ['status' => 'cancelled']);
    }

    public function test_a_resident_cannot_set_priority_category_status_or_a_worker(): void
    {
        $this->dao->method('getById')->willReturn($this->request());
        $this->dao->expects($this->never())->method('update');

        foreach ([['priority' => 'urgent'], ['category' => 'plumbing'], ['status' => 'done'], ['assigned_to' => 8]] as $body) {
            try {
                $this->service(TestUsers::LIAM)->update(1, $body);
                $this->fail('Expected ApiException for ' . json_encode($body));
            } catch (ApiException $e) {
                $this->assertSame(403, $e->getStatus());
            }
        }
    }

    public function test_the_unchanged_fields_of_the_edit_form_are_accepted(): void
    {
        $this->dao->method('getById')->willReturn($this->request());
        $this->dao->expects($this->once())->method('update')->with(1, ['title' => 'Broken light, 3rd floor']);

        $this->service(TestUsers::LIAM)->update(1, [
            'title' => 'Broken light, 3rd floor', 'status' => 'new', 'category' => 'electrical', 'priority' => 'normal',
        ]);
    }

    public function test_sending_nothing_new_is_not_an_error(): void
    {
        $this->dao->method('getById')->willReturn($this->request());
        $this->dao->expects($this->never())->method('update');

        $result = $this->service(TestUsers::LIAM)->update(1, ['status' => 'new']);

        $this->assertSame(1, $result['request_id']);
    }

    public function test_a_resident_cannot_change_a_neighbours_request(): void
    {
        $this->dao->method('getById')->willReturn($this->request(['user_id' => 3]));
        $this->dao->expects($this->never())->method('update');

        $this->expectException(ApiException::class);
        $this->expectExceptionCode(403);
        $this->service(TestUsers::LIAM)->update(1, ['title' => 'Mine now']);
    }

    public function test_a_resident_deletes_only_new_or_cancelled_requests(): void
    {
        $this->dao->method('getById')->willReturn($this->request(['status' => 'in_progress']));
        $this->dao->expects($this->never())->method('delete');

        $this->expectException(ApiException::class);
        $this->expectExceptionCode(403);
        $this->service(TestUsers::LIAM)->delete(1);
    }

    // ----- manager -----

    public function test_a_manager_assigns_a_worker_which_sets_the_status_and_opens_the_ticket_chat(): void
    {
        $this->dao->method('getById')->willReturnOnConsecutiveCalls(
            $this->request(),                                                              // find() in update()
            $this->request(),                                                              // find() in validate()
            $this->request(['assigned_to' => 8, 'status' => 'assigned'])                   // after the update
        );
        $this->users->method('getById')->willReturn(TestUsers::MARKO);
        $this->dao->expects($this->once())->method('update')->with(1, ['assigned_to' => 8, 'status' => 'assigned']);
        $this->channels->method('getByRequestId')->willReturn(null);
        $this->channels->expects($this->once())->method('insert')
            ->with(['name' => 'Maple Court_1', 'type' => 'private', 'building_id' => 1, 'request_id' => 1]);

        $result = $this->service(TestUsers::ANA)->update(1, ['assigned_to' => 8]);

        $this->assertSame('assigned', $result['status']);
    }

    public function test_assigning_again_does_not_create_a_second_ticket_chat(): void
    {
        $this->dao->method('getById')->willReturnOnConsecutiveCalls(
            $this->request(['status' => 'in_review']),
            $this->request(['status' => 'in_review']),
            $this->request(['assigned_to' => 8, 'status' => 'assigned'])
        );
        $this->users->method('getById')->willReturn(TestUsers::MARKO);
        $this->channels->method('getByRequestId')->willReturn(['channel_id' => 7]);   // left from the first assignment
        $this->channels->expects($this->never())->method('insert');

        $this->service(TestUsers::ANA)->update(1, ['assigned_to' => 8]);
    }

    public function test_a_very_long_building_name_is_cut_so_the_ticket_chat_name_fits_100_characters(): void
    {
        $longName = str_repeat('B', 120);
        $this->dao->method('getById')->willReturnOnConsecutiveCalls(
            $this->request(['request_id' => 123, 'building_name' => $longName]),
            $this->request(['request_id' => 123, 'building_name' => $longName]),
            $this->request(['request_id' => 123, 'building_name' => $longName, 'assigned_to' => 8, 'status' => 'assigned'])
        );
        $this->users->method('getById')->willReturn(TestUsers::MARKO);
        $this->channels->method('getByRequestId')->willReturn(null);
        $this->channels->expects($this->once())->method('insert')->with($this->callback(function (array $channel) {
            return strlen($channel['name']) === 100 && str_ends_with($channel['name'], '_123');
        }));

        $this->service(TestUsers::ANA)->update(123, ['assigned_to' => 8]);
    }

    public function test_a_started_request_whose_worker_was_deleted_can_get_a_new_worker(): void
    {
        // the worker account is gone, so assigned_to is NULL while the status is still in_progress
        $stuck = $this->request(['status' => 'in_progress', 'assigned_to' => null]);
        $this->dao->method('getById')->willReturnOnConsecutiveCalls($stuck, $stuck, $this->request(['status' => 'assigned', 'assigned_to' => 8]));
        $this->users->method('getById')->willReturn(TestUsers::MARKO);
        $this->dao->expects($this->once())->method('update')->with(1, ['assigned_to' => 8, 'status' => 'assigned']);   // the new worker starts the work again
        $this->channels->method('getByRequestId')->willReturn(['channel_id' => 7]);

        $result = $this->service(TestUsers::ANA)->update(1, ['assigned_to' => 8]);

        $this->assertSame(8, $result['assigned_to']);
    }

    public function test_a_worker_cannot_be_swapped_while_the_work_is_in_progress(): void
    {
        $running = $this->request(['status' => 'in_progress', 'assigned_to' => 8]);
        $this->dao->method('getById')->willReturn($running);
        $this->dao->expects($this->never())->method('update');

        $this->expectException(ApiException::class);
        $this->expectExceptionMessage('before the work has started');
        $this->service(TestUsers::ANA)->update(1, ['assigned_to' => null]);
    }

    public function test_a_worker_of_another_building_cannot_be_assigned(): void
    {
        $this->dao->method('getById')->willReturn($this->request());
        $this->users->method('getById')->willReturn(array_merge(TestUsers::MARKO, ['user_id' => 9]));
        $this->dao->expects($this->never())->method('update');

        try {
            $this->service(TestUsers::ANA)->update(1, ['assigned_to' => 9]);   // the policy mock: only worker 8 serves a building
            $this->fail('Expected ApiException');
        } catch (ApiException $e) {
            $this->assertSame(400, $e->getStatus());
        }
    }

    public function test_the_assigned_user_must_be_a_worker_of_that_building(): void
    {
        $this->dao->method('getById')->willReturn($this->request());
        $this->users->method('getById')->willReturn(TestUsers::SOFIA);   // a resident
        $this->dao->expects($this->never())->method('update');

        try {
            $this->service(TestUsers::ANA)->update(1, ['assigned_to' => 3]);
            $this->fail('Expected ApiException');
        } catch (ApiException $e) {
            $this->assertSame(400, $e->getStatus());
            $this->assertArrayHasKey('assigned_to', $e->getDetails());
        }
    }

    public function test_a_manager_cannot_touch_requests_of_another_building(): void
    {
        $this->dao->method('getById')->willReturn($this->request(['building_id' => 2, 'user_id' => 4]));
        $this->dao->expects($this->never())->method('update');

        $this->expectException(ApiException::class);
        $this->expectExceptionCode(403);
        $this->service(TestUsers::ANA)->update(1, ['priority' => 'urgent']);
    }

    public function test_a_manager_sets_priority_category_and_status(): void
    {
        $this->dao->method('getById')->willReturn($this->request());
        $this->dao->expects($this->once())->method('update')->with(1, ['category' => 'plumbing', 'priority' => 'urgent', 'status' => 'in_review']);

        $this->service(TestUsers::ANA)->update(1, ['category' => 'plumbing', 'priority' => 'urgent', 'status' => 'in_review']);
    }

    public function test_the_status_assigned_needs_a_worker(): void
    {
        $this->dao->method('getById')->willReturn($this->request());
        $this->dao->expects($this->never())->method('update');

        $this->expectException(ApiException::class);
        $this->expectExceptionCode(400);
        $this->service(TestUsers::ANA)->update(1, ['status' => 'assigned']);
    }

    public function test_a_closed_request_cannot_change_status_or_worker(): void
    {
        $this->dao->method('getById')->willReturn($this->request(['status' => 'done', 'assigned_to' => 8]));
        $this->dao->expects($this->never())->method('update');

        $this->expectException(ApiException::class);
        $this->expectExceptionCode(400);
        $this->service(TestUsers::ADMIN)->update(1, ['status' => 'in_review']);
    }

    public function test_a_worker_cannot_be_changed_after_the_work_started(): void
    {
        $this->dao->method('getById')->willReturn($this->request(['status' => 'in_progress', 'assigned_to' => 8]));
        $this->dao->expects($this->never())->method('update');

        $this->expectException(ApiException::class);
        $this->expectExceptionCode(400);
        $this->service(TestUsers::ANA)->update(1, ['assigned_to' => null]);
    }

    // ----- worker -----

    public function test_a_worker_starts_and_finishes_the_work(): void
    {
        $this->dao->method('getById')->willReturnOnConsecutiveCalls(
            $this->request(['status' => 'assigned', 'assigned_to' => 8]),
            $this->request(['status' => 'assigned', 'assigned_to' => 8]),
            $this->request(['status' => 'in_progress', 'assigned_to' => 8])
        );
        $this->dao->expects($this->once())->method('update')->with(1, ['status' => 'in_progress']);

        $this->service(TestUsers::MARKO)->update(1, ['status' => 'in_progress']);
    }

    public function test_a_worker_cannot_skip_a_step_or_cancel(): void
    {
        $this->dao->method('getById')->willReturn($this->request(['status' => 'assigned', 'assigned_to' => 8]));
        $this->dao->expects($this->never())->method('update');

        foreach (['done', 'cancelled', 'in_review'] as $status) {
            try {
                $this->service(TestUsers::MARKO)->update(1, ['status' => $status]);
                $this->fail("Expected ApiException for $status");
            } catch (ApiException $e) {
                $this->assertSame(403, $e->getStatus());
            }
        }
    }

    public function test_a_worker_cannot_touch_a_request_assigned_to_somebody_else(): void
    {
        $this->dao->method('getById')->willReturn($this->request(['status' => 'assigned', 'assigned_to' => 9]));
        $this->dao->expects($this->never())->method('update');

        $this->expectException(ApiException::class);
        $this->expectExceptionCode(403);
        $this->service(TestUsers::MARKO)->update(1, ['status' => 'in_progress']);
    }

    public function test_a_worker_cannot_delete_a_request(): void
    {
        $this->dao->method('getById')->willReturn($this->request(['assigned_to' => 8, 'status' => 'assigned']));
        $this->dao->expects($this->never())->method('delete');

        $this->expectException(ApiException::class);
        $this->expectExceptionCode(403);
        $this->service(TestUsers::MARKO)->delete(1);
    }
}
