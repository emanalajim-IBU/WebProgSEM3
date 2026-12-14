<?php

/** AccessPolicy: who sees which channel, building and request. */
class AccessPolicyTest extends ServiceTestCase
{
    private function channel(array $overrides = []): array
    {
        return array_merge(
            ['channel_id' => 5, 'type' => 'public', 'building_id' => 1, 'stairway_id' => null, 'request_id' => null, 'requester_id' => null, 'assigned_to' => null],
            $overrides
        );
    }

    public function test_the_general_chat_is_for_everyone_in_the_building(): void
    {
        $general = $this->channel();
        foreach ([TestUsers::ADMIN, TestUsers::ANA, TestUsers::LIAM, TestUsers::SOFIA] as $user) {
            $this->assertTrue($this->policy($user)->canReadChannel($general), $user['full_name']);
        }
        $this->assertFalse($this->policy(TestUsers::NOAH)->canReadChannel($general));
        $this->assertFalse($this->policy(TestUsers::MARKO)->canReadChannel($general));   // serves it, does not live there
    }

    public function test_a_stairway_chat_is_for_its_residents_the_manager_and_admins(): void
    {
        $stairwayA = $this->channel(['stairway_id' => 1]);
        $this->assertTrue($this->policy(TestUsers::ADMIN)->canReadChannel($stairwayA));
        $this->assertTrue($this->policy(TestUsers::ANA)->canReadChannel($stairwayA));
        $this->assertTrue($this->policy(TestUsers::LIAM)->canReadChannel($stairwayA));
        $this->assertFalse($this->policy(TestUsers::SOFIA)->canReadChannel($stairwayA));   // stairway B
        $this->assertFalse($this->policy(TestUsers::NOAH)->canReadChannel($stairwayA));
        $this->assertFalse($this->policy(TestUsers::MARKO)->canReadChannel($stairwayA));
    }

    public function test_a_manager_or_worker_reads_their_home_building_like_a_resident(): void
    {
        foreach ([TestUsers::ANA, TestUsers::MARKO] as $user) {
            $policy = $this->policy(array_merge($user, ['home_building_id' => 2, 'stairway_id' => 3]));
            $this->assertTrue($policy->canReadChannel($this->channel(['building_id' => 2])));
            $this->assertTrue($policy->canReadChannel($this->channel(['building_id' => 2, 'stairway_id' => 3])));
            $this->assertFalse($policy->canReadChannel($this->channel(['building_id' => 2, 'stairway_id' => 4])));
            $this->assertFalse($policy->canReadChannel($this->channel(['building_id' => 2, 'type' => 'private'])));
        }
    }

    public function test_the_management_channel_is_for_admins_and_managers_only(): void
    {
        $committee = $this->channel(['type' => 'private', 'building_id' => null]);
        $this->assertTrue($this->policy(TestUsers::ADMIN)->canReadChannel($committee));
        $this->assertTrue($this->policy(TestUsers::ANA)->canReadChannel($committee));
        $this->assertFalse($this->policy(TestUsers::LIAM)->canReadChannel($committee));
        $this->assertFalse($this->policy(TestUsers::MARKO)->canReadChannel($committee));
        $this->assertFalse($this->policy(array_merge(TestUsers::MARKO, ['home_building_id' => 1]))->canReadChannel($committee));
    }

    public function test_private_building_channels_are_for_the_management_of_that_building(): void
    {
        $private = $this->channel(['type' => 'private']);
        $this->assertTrue($this->policy(TestUsers::ADMIN)->canReadChannel($private));
        $this->assertTrue($this->policy(TestUsers::ANA)->canReadChannel($private));
        $this->assertFalse($this->policy(TestUsers::LIAM)->canReadChannel($private));
        $this->assertFalse($this->policy(TestUsers::MARKO)->canReadChannel($private));
    }

    public function test_a_ticket_chat_is_for_the_requester_the_assigned_worker_the_manager_and_admins(): void
    {
        $ticket = $this->channel(['type' => 'private', 'request_id' => 1, 'requester_id' => 2, 'assigned_to' => 8]);

        $this->assertTrue($this->policy(TestUsers::LIAM)->canReadChannel($ticket));
        $this->assertTrue($this->policy(TestUsers::MARKO)->canReadChannel($ticket));
        $this->assertTrue($this->policy(TestUsers::ANA)->canReadChannel($ticket));
        $this->assertTrue($this->policy(TestUsers::ADMIN)->canReadChannel($ticket));
        $this->assertFalse($this->policy(TestUsers::SOFIA)->canReadChannel($ticket));   // same building, not her request
    }

    public function test_a_former_worker_who_is_still_assigned_loses_the_ticket_chat(): void
    {
        $ticket = $this->channel(['type' => 'private', 'request_id' => 1, 'requester_id' => 2, 'assigned_to' => 8]);
        $markoNowResident = array_merge(TestUsers::MARKO, ['role' => 'resident', 'home_building_id' => 2]);

        $this->assertFalse($this->policy($markoNowResident)->canReadChannel($ticket));
    }

    public function test_a_reassigned_worker_loses_the_ticket_chat(): void
    {
        $reassigned = $this->channel(['type' => 'private', 'request_id' => 1, 'requester_id' => 2, 'assigned_to' => 9]);

        $this->assertFalse($this->policy(TestUsers::MARKO)->canReadChannel($reassigned));
    }

    public function test_the_visible_buildings(): void
    {
        $this->assertNull($this->policy(TestUsers::ADMIN)->visibleBuildingIds());
        $this->assertSame([1], $this->policy(TestUsers::LIAM)->visibleBuildingIds());
        $this->assertSame([1], $this->policy(TestUsers::ANA)->visibleBuildingIds());
        $this->assertSame([1, 2], $this->policy(TestUsers::MARKO)->visibleBuildingIds());
    }

    public function test_who_sees_which_request(): void
    {
        $request = ['request_id' => 1, 'user_id' => 2, 'building_id' => 1, 'assigned_to' => 8];

        $this->assertTrue($this->policy(TestUsers::ADMIN)->canSeeRequest($request));
        $this->assertTrue($this->policy(TestUsers::ANA)->canSeeRequest($request));
        $this->assertTrue($this->policy(TestUsers::LIAM)->canSeeRequest($request));
        $this->assertTrue($this->policy(TestUsers::MARKO)->canSeeRequest($request));
        $this->assertFalse($this->policy(TestUsers::SOFIA)->canSeeRequest($request));   // a neighbour
        $this->assertFalse($this->policy(TestUsers::NOAH)->canSeeRequest(array_merge($request, ['building_id' => 2, 'user_id' => 3])));
        $this->assertFalse($this->policy(TestUsers::MARKO)->canSeeRequest(array_merge($request, ['assigned_to' => null])));
    }

    public function test_a_manager_manages_only_their_own_buildings(): void
    {
        $this->assertTrue($this->policy(TestUsers::ANA)->canManageBuilding(1));
        $this->assertFalse($this->policy(TestUsers::ANA)->canManageBuilding(2));
        $this->assertFalse($this->policy(TestUsers::ANA)->canManageBuilding(null));
        $this->assertTrue($this->policy(TestUsers::ADMIN)->canManageBuilding(null));
        $this->assertFalse($this->policy(TestUsers::LIAM)->canManageBuilding(1));
    }

    public function test_a_deactivated_building_is_visible_to_the_admin_only(): void
    {
        $channel = $this->channel(['building_active' => 0]);
        $request = ['building_id' => 1, 'user_id' => 2, 'assigned_to' => 8, 'building_active' => 0];
        $this->assertTrue($this->policy(TestUsers::ADMIN)->canReadChannel($channel));
        $this->assertTrue($this->policy(TestUsers::ADMIN)->canSeeRequest($request));
        foreach ([TestUsers::ANA, TestUsers::LIAM, TestUsers::MARKO] as $user) {
            $this->assertFalse($this->policy($user)->canReadChannel($channel), $user['full_name']);
            $this->assertFalse($this->policy($user)->canSeeRequest($request), $user['full_name']);
        }
        $this->assertNull($this->policy(array_merge(TestUsers::LIAM, ['home_building_active' => 0]))->homeBuildingId());
    }
}
