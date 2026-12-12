<?php

require_once __DIR__ . '/ApiTestCase.php';

/** Messages: author from the token, edit own, others cannot delete, building managers and admins moderate. */
class MessagesApiTest extends ApiTestCase
{
    /** The general chat of building 1 (Liam and Sofia live there). */
    private function generalChannelId(): int
    {
        [, $channels] = $this->request('GET', '/channels', null, $this->liam());
        $general = array_values(array_filter($channels, fn ($c) => $c['building_id'] === 1 && $c['is_general'] === 1));
        return $general[0]['channel_id'];
    }

    public function test_message_cycle_with_ownership_rules(): void
    {
        $channelId = $this->generalChannelId();
        [, $liam] = $this->request('GET', '/auth/me', null, $this->liam());

        [$status, $message] = $this->request('POST', '/messages', ['channel_id' => $channelId, 'user_id' => 1, 'message_text' => 'API test message'], $this->liam());
        $this->assertSame(201, $status);
        $id = $message['message_id'];

        try {
            $this->assertSame($liam['user_id'], $message['user_id']); // not user 1 from the body

            [$editStatus, $edited] = $this->request('PUT', "/messages/$id", ['message_text' => 'API test message (edited)'], $this->liam());
            $this->assertSame(200, $editStatus);
            $this->assertSame('API test message (edited)', $edited['message_text']);

            [$sofiaDelete] = $this->request('DELETE', "/messages/$id", null, $this->sofia());
            $this->assertSame(403, $sofiaDelete);

            [, $inChannel] = $this->request('GET', "/channels/$channelId/messages", null, $this->sofia());
            $found = array_values(array_filter($inChannel, fn ($m) => $m['message_id'] === $id));
            $this->assertSame($liam['full_name'], $found[0]['full_name']);
        } finally {
            [$adminDelete] = $this->request('DELETE', "/messages/$id", null, $this->admin());
            $this->assertSame(200, $adminDelete);
        }
    }

    public function test_a_manager_deletes_messages_in_their_building_but_not_in_another(): void
    {
        $lobbyId = $this->generalChannelId();

        [, $message] = $this->request('POST', '/messages', ['channel_id' => $lobbyId, 'message_text' => 'API moderation test'], $this->liam());
        $id = $message['message_id'];

        try {
            [$omarDelete] = $this->request('DELETE', "/messages/$id", null, $this->omar());
            $this->assertSame(403, $omarDelete);

            [$anaDelete] = $this->request('DELETE', "/messages/$id", null, $this->ana());
            $this->assertSame(200, $anaDelete);
            [$goneStatus] = $this->request('DELETE', "/messages/$id", null, $this->admin());
            $this->assertSame(404, $goneStatus);
        } finally {
            $this->request('DELETE', "/messages/$id", null, $this->admin());
        }
    }

    public function test_channel_messages_can_be_paginated(): void
    {
        $channelId = $this->generalChannelId();

        [, $all] = $this->request('GET', "/channels/$channelId/messages", null, $this->liam());
        [$status, $page] = $this->request('GET', "/channels/$channelId/messages?limit=1&offset=1", null, $this->liam());

        $this->assertSame(200, $status);
        $this->assertSame(array_slice($all, 1, 1), $page);
    }

    public function test_an_invalid_limit_is_400(): void
    {
        $channelId = $this->generalChannelId();
        [$status, $body] = $this->request('GET', "/channels/$channelId/messages?limit=0", null, $this->liam());

        $this->assertSame(400, $status);
        $this->assertStringContainsString('limit must be', $body['error']);
    }

    public function test_a_message_in_a_missing_channel_is_400(): void
    {
        [$status, $body] = $this->request('POST', '/messages', ['channel_id' => 99999, 'message_text' => 'x'], $this->liam());

        $this->assertSame(400, $status);
        $this->assertArrayHasKey('channel_id', $body['details']);
    }

    public function test_only_channel_members_read_a_message_and_only_the_author_edits_it(): void
    {
        [, $message] = $this->request('POST', '/messages', ['channel_id' => 4, 'message_text' => 'API stairway A'], $this->liam());
        $path = '/messages/' . $message['message_id'];

        try {
            $this->assertSame(200, $this->request('GET', $path, null, $this->liam())[0]);
            $this->assertSame(403, $this->request('GET', $path, null, $this->sofia())[0]);   // stairway B
            $this->assertSame(403, $this->request('PUT', $path, ['message_text' => 'x'], $this->ana())[0]);
            $this->assertSame(403, $this->request('PUT', $path, ['message_text' => 'x'], $this->sofia())[0]);
        } finally {
            $this->request('DELETE', $path, null, $this->admin());
        }
    }
}
