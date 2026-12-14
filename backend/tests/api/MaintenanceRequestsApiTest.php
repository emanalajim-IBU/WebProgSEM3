<?php

require_once __DIR__ . '/ApiTestCase.php';

/**
 * Maintenance requests and the ticket chat. Each test makes its own resident, and deleting that user
 * (tearDown) also removes the requests, the ticket channel and its messages.
 */
class MaintenanceRequestsApiTest extends ApiTestCase
{
    public function test_a_request_takes_user_building_and_status_from_the_server(): void
    {
        [$resident, $token] = $this->newResident(1);

        [$status, $created] = $this->request('POST', '/maintenance-requests',
            ['user_id' => 3, 'building_id' => 2, 'status' => 'done', 'title' => 'API test: broken door'], $token);

        $this->assertSame(201, $status);
        $this->assertSame($resident['user_id'], $created['user_id']);
        $this->assertSame(1, $created['building_id']);
        $this->assertSame('new', $created['status']);
    }

    public function test_a_manager_who_lives_in_a_building_can_report_a_problem_there(): void
    {
        // a manager (of no building) who lives in Linden Tower (building 2)
        $manager = $this->newUser(['role' => 'manager', 'home_building_id' => 2]);
        [, $token] = $this->chooseOwnPassword($manager);

        [$status, $created] = $this->request('POST', '/maintenance-requests', ['title' => 'API test: lift noise', 'building_id' => 1], $token);
        $this->assertSame(201, $status);
        $this->assertSame(2, $created['building_id']);
        $id = $created['request_id'];

        [, $own] = $this->request('GET', '/maintenance-requests', null, $token);
        $this->assertSame([$id], array_column($own, 'request_id'));

        // in a building they do not manage they have no management powers
        [$priorityStatus] = $this->request('PATCH', "/maintenance-requests/$id", ['priority' => 'urgent'], $token);
        $this->assertSame(403, $priorityStatus);
        [$cancelStatus, $cancelled] = $this->request('PATCH', "/maintenance-requests/$id", ['status' => 'cancelled'], $token);
        $this->assertSame(200, $cancelStatus);
        $this->assertSame('cancelled', $cancelled['status']);

        // the manager of that building (Omar) still sees it
        [$omarRead] = $this->request('GET', "/maintenance-requests/$id", null, $this->omar());
        $this->assertSame(200, $omarRead);
    }

    public function test_a_resident_sees_only_their_own_requests(): void
    {
        [$resident, $token] = $this->newResident(1);
        [, $created] = $this->request('POST', '/maintenance-requests', ['title' => 'API test: lamp'], $token);
        $id = $created['request_id'];

        [, $own] = $this->request('GET', '/maintenance-requests', null, $token);
        $this->assertSame([$id], array_column($own, 'request_id'));

        [, $sofiasList] = $this->request('GET', '/maintenance-requests', null, $this->sofia());
        $this->assertNotContains($id, array_column($sofiasList, 'request_id'));
        [$sofiaRead] = $this->request('GET', "/maintenance-requests/$id", null, $this->sofia());
        $this->assertSame(403, $sofiaRead);

        // the manager of the building and the admin see it, the other manager does not
        [, $anaList] = $this->request('GET', '/maintenance-requests', null, $this->ana());
        $this->assertContains($id, array_column($anaList, 'request_id'));
        [$omarRead] = $this->request('GET', "/maintenance-requests/$id", null, $this->omar());
        $this->assertSame(403, $omarRead);
    }

    public function test_a_resident_edits_the_title_but_cannot_change_the_status(): void
    {
        [, $token] = $this->newResident(1);
        [, $created] = $this->request('POST', '/maintenance-requests', ['title' => 'API test: door'], $token);
        $id = $created['request_id'];

        [$titleStatus, $updated] = $this->request('PUT', "/maintenance-requests/$id", ['title' => 'API test: front door'], $token);
        $this->assertSame(200, $titleStatus);
        $this->assertSame('API test: front door', $updated['title']);

        [$doneStatus] = $this->request('PATCH', "/maintenance-requests/$id", ['status' => 'done'], $token);
        [$priorityStatus] = $this->request('PATCH', "/maintenance-requests/$id", ['priority' => 'urgent'], $token);
        $this->assertSame(403, $doneStatus);
        $this->assertSame(403, $priorityStatus);

        [$cancelStatus, $cancelled] = $this->request('PATCH', "/maintenance-requests/$id", ['status' => 'cancelled'], $token);
        $this->assertSame(200, $cancelStatus);
        $this->assertSame('cancelled', $cancelled['status']);
    }

    public function test_full_flow_assign_ticket_chat_work_and_close(): void
    {
        [$resident, $token] = $this->newResident(1);
        [, $created] = $this->request('POST', '/maintenance-requests', ['title' => 'API test: leaking pipe'], $token);
        $id = $created['request_id'];

        // another building's manager cannot assign; this building's manager can
        [$omarAssign] = $this->request('PATCH', "/maintenance-requests/$id", ['assigned_to' => self::MARKO_ID], $this->omar());
        $this->assertSame(403, $omarAssign);
        [$assignStatus, $assigned] = $this->request('PATCH', "/maintenance-requests/$id", ['assigned_to' => self::MARKO_ID, 'category' => 'plumbing', 'priority' => 'urgent'], $this->ana());
        $this->assertSame(200, $assignStatus);
        $this->assertSame('assigned', $assigned['status']);
        $this->assertSame('plumbing', $assigned['category']);

        // the ticket chat exists with the name <Building>_<id>
        [, $chats] = $this->request('GET', '/channels', null, $token);
        $ticket = array_values(array_filter($chats, fn ($c) => $c['request_id'] === $id));
        $this->assertCount(1, $ticket);
        $this->assertSame("Maple Court_$id", $ticket[0]['name']);
        $channelId = $ticket[0]['channel_id'];

        // resident and worker can talk, an unrelated resident and the other manager cannot even read
        [$postStatus] = $this->request('POST', '/messages', ['channel_id' => $channelId, 'message_text' => 'When can you come?'], $token);
        $this->assertSame(201, $postStatus);
        [$workerRead, $messages] = $this->request('GET', "/channels/$channelId/messages", null, $this->marko());
        $this->assertSame(200, $workerRead);
        $this->assertSame('When can you come?', $messages[0]['message_text']);
        [$sofiaRead] = $this->request('GET', "/channels/$channelId/messages", null, $this->sofia());
        [$omarRead] = $this->request('GET', "/channels/$channelId/messages", null, $this->omar());
        $this->assertSame(403, $sofiaRead);
        $this->assertSame(403, $omarRead);

        // the worker moves it forward; the resident cannot; done is final
        [$workerStart, $started] = $this->request('PATCH', "/maintenance-requests/$id", ['status' => 'in_progress'], $this->marko());
        $this->assertSame(200, $workerStart);
        $this->assertSame('in_progress', $started['status']);
        [$residentDone] = $this->request('PATCH', "/maintenance-requests/$id", ['status' => 'done'], $token);
        $this->assertSame(403, $residentDone);
        [$workerDone, $done] = $this->request('PATCH', "/maintenance-requests/$id", ['status' => 'done'], $this->marko());
        $this->assertSame(200, $workerDone);
        $this->assertSame('done', $done['status']);
        [$reopen] = $this->request('PATCH', "/maintenance-requests/$id", ['status' => 'new'], $this->ana());
        $this->assertSame(400, $reopen);
    }

    public function test_a_resident_cannot_delete_a_request_that_is_being_worked_on(): void
    {
        [, $token] = $this->newResident(1);
        [, $created] = $this->request('POST', '/maintenance-requests', ['title' => 'API test: noise'], $token);
        $id = $created['request_id'];
        $this->request('PATCH', "/maintenance-requests/$id", ['assigned_to' => self::MARKO_ID], $this->ana());

        [$deleteStatus] = $this->request('DELETE', "/maintenance-requests/$id", null, $token);

        $this->assertSame(403, $deleteStatus);
    }

    public function test_an_unknown_status_filter_is_400(): void
    {
        [$status, $body] = $this->request('GET', '/maintenance-requests?status=open', null, $this->liam());

        $this->assertSame(400, $status);
        $this->assertStringContainsString('status must be one of', $body['error']);
    }

    public function test_a_request_without_title_is_400_with_details(): void
    {
        [$status, $body] = $this->request('POST', '/maintenance-requests', ['category' => 'other'], $this->liam());

        $this->assertSame(400, $status);
        $this->assertSame('Validation failed', $body['error']);
        $this->assertArrayHasKey('title', $body['details']);
    }
}
