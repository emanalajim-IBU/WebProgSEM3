<?php

use PHPUnit\Framework\MockObject\MockObject;

/** MessageService: channel access (building chat, private channels, ticket chats), author from the token, ownership. */
class MessageServiceTest extends ServiceTestCase
{
    private const GENERAL_ONE = ['channel_id' => 1, 'name' => 'Maple Court General', 'type' => 'public', 'building_id' => 1, 'stairway_id' => null, 'request_id' => null, 'requester_id' => null, 'assigned_to' => null];
    private const COMMITTEE = ['channel_id' => 4, 'name' => 'Committee', 'type' => 'private', 'building_id' => null, 'stairway_id' => null, 'request_id' => null, 'requester_id' => null, 'assigned_to' => null];
    private const STAIRWAY_A = ['channel_id' => 5, 'name' => 'Maple Court Stairway A', 'type' => 'public', 'building_id' => 1, 'stairway_id' => 1, 'request_id' => null, 'requester_id' => null, 'assigned_to' => null];
    private const GENERAL_TWO = ['channel_id' => 6, 'name' => 'Linden Tower General', 'type' => 'public', 'building_id' => 2, 'stairway_id' => null, 'request_id' => null, 'requester_id' => null, 'assigned_to' => null];
    private const TICKET = ['channel_id' => 7, 'name' => 'Maple Court_1', 'type' => 'private', 'building_id' => 1, 'stairway_id' => null, 'request_id' => 1, 'requester_id' => 2, 'assigned_to' => 8];

    private MessageDao&MockObject $messages;
    private ChannelDao&MockObject $channels;

    protected function setUp(): void
    {
        $this->messages = $this->createMock(MessageDao::class);
        $this->channels = $this->createMock(ChannelDao::class);
        $all = [self::GENERAL_ONE, self::COMMITTEE, self::STAIRWAY_A, self::GENERAL_TWO, self::TICKET];
        $this->channels->method('getAll')->willReturn($all);
        $this->channels->method('getById')->willReturnCallback(
            fn (int $id) => array_values(array_filter($all, fn (array $c) => $c['channel_id'] === $id))[0] ?? null
        );
    }

    private function service(array $user): MessageService
    {
        return new MessageService($user, $this->messages, $this->channels, $this->policy($user));
    }

    public function test_a_resident_cannot_read_a_private_channel(): void
    {
        $this->expectException(ApiException::class);
        $this->expectExceptionCode(403);
        $this->service(TestUsers::LIAM)->getByChannel(4);
    }

    public function test_an_admin_can_read_a_private_channel(): void
    {
        $this->messages->expects($this->once())->method('getByChannelIdWithAuthor')->with(4)->willReturn([]);

        $this->assertSame([], $this->service(TestUsers::ADMIN)->getByChannel(4));
    }

    public function test_a_resident_cannot_write_into_a_private_channel(): void
    {
        $this->messages->expects($this->never())->method('insert');

        $this->expectException(ApiException::class);
        $this->expectExceptionCode(403);
        $this->service(TestUsers::LIAM)->create(['channel_id' => 4, 'message_text' => 'Hello']);
    }

    public function test_a_resident_cannot_use_the_chat_of_another_building(): void
    {
        $this->messages->expects($this->never())->method('insert');

        $this->expectException(ApiException::class);
        $this->expectExceptionCode(403);
        $this->service(TestUsers::LIAM)->create(['channel_id' => 6, 'message_text' => 'Hello']);
    }

    public function test_the_requester_and_the_worker_can_write_in_the_ticket_chat_but_a_neighbour_cannot(): void
    {
        $this->messages->expects($this->exactly(2))->method('insert')->willReturn(20);
        $this->messages->method('getById')->willReturn(['message_id' => 20, 'channel_id' => 7, 'user_id' => 2, 'message_text' => 'Hi']);

        $this->service(TestUsers::LIAM)->create(['channel_id' => 7, 'message_text' => 'Hi']);
        $this->service(TestUsers::MARKO)->create(['channel_id' => 7, 'message_text' => 'Hi']);

        $this->expectException(ApiException::class);
        $this->expectExceptionCode(403);
        $this->service(TestUsers::SOFIA)->create(['channel_id' => 7, 'message_text' => 'Hi']);
    }

    public function test_a_worker_without_a_home_cannot_read_a_general_chat(): void
    {
        $this->expectException(ApiException::class);
        $this->expectExceptionCode(403);
        $this->service(TestUsers::MARKO)->getByChannel(1);
    }

    public function test_a_missing_channel_is_404(): void
    {
        $this->expectException(ApiException::class);
        $this->expectExceptionCode(404);
        $this->service(TestUsers::LIAM)->getByChannel(999);
    }

    public function test_the_author_is_the_logged_in_user(): void
    {
        $this->messages->expects($this->once())->method('insert')
            ->with(['channel_id' => 1, 'user_id' => 2, 'message_text' => 'Hello'])
            ->willReturn(20);
        $this->messages->method('getById')->willReturn(['message_id' => 20, 'channel_id' => 1, 'user_id' => 2, 'message_text' => 'Hello']);

        $this->service(TestUsers::LIAM)->create(['channel_id' => 1, 'user_id' => 1, 'message_text' => 'Hello']);
    }

    public function test_a_resident_cannot_delete_someone_elses_message(): void
    {
        $this->messages->method('getById')->willReturn(['message_id' => 1, 'channel_id' => 1, 'user_id' => 1, 'message_text' => 'Welcome']);
        $this->messages->expects($this->never())->method('delete');

        $this->expectException(ApiException::class);
        $this->expectExceptionCode(403);
        $this->service(TestUsers::LIAM)->delete(1);
    }

    public function test_an_admin_can_delete_any_message(): void
    {
        $this->messages->method('getById')->willReturn(['message_id' => 2, 'channel_id' => 1, 'user_id' => 2, 'message_text' => 'Question']);
        $this->messages->expects($this->once())->method('delete')->with(2);

        $this->service(TestUsers::ADMIN)->delete(2);
    }

    public function test_a_manager_deletes_messages_in_their_building_but_not_elsewhere(): void
    {
        $this->messages->method('getById')->willReturn(['message_id' => 2, 'channel_id' => 5, 'user_id' => 2, 'message_text' => 'Hi']);
        $this->channels->method('getById')->willReturn(['channel_id' => 5, 'name' => 'maple-lobby', 'type' => 'public', 'building_id' => 1, 'request_id' => null, 'requester_id' => null, 'assigned_to' => null]);
        $this->messages->expects($this->once())->method('delete')->with(2);
        $this->service(TestUsers::ANA)->delete(2);

        $this->expectException(ApiException::class);
        $this->service(TestUsers::MARKO)->delete(2);
    }

    public function test_a_resident_only_gets_messages_of_the_channels_they_may_read(): void
    {
        // their general (1) and stairway chat (5) and their own ticket (7): not the committee (4), not the other building (6)
        $this->messages->expects($this->once())->method('getAllWithAuthor')->with(null, [1, 5, 7])->willReturn([]);

        $this->service(TestUsers::LIAM)->listFiltered([]);
    }

    public function test_admins_get_messages_from_every_channel(): void
    {
        $this->messages->expects($this->once())->method('getAllWithAuthor')->with(null, null)->willReturn([]);

        $this->service(TestUsers::ADMIN)->listFiltered([]);
    }

    public function test_limit_and_offset_are_passed_to_the_dao(): void
    {
        $this->messages->expects($this->once())->method('getByChannelIdWithAuthor')->with(1, 10, 20)->willReturn([]);
        $this->service(TestUsers::LIAM)->getByChannel(1, ['limit' => '10', 'offset' => '20']);
    }

    public function test_only_an_offset_uses_the_default_page_size(): void
    {
        $this->messages->expects($this->once())->method('getByChannelIdWithAuthor')
            ->with(1, MessageService::DEFAULT_LIMIT, 5)->willReturn([]);
        $this->service(TestUsers::LIAM)->getByChannel(1, ['offset' => '5']);
    }

    public function test_a_limit_above_100_is_400(): void
    {
        $this->messages->expects($this->never())->method('getByChannelIdWithAuthor');

        $this->expectException(ApiException::class);
        $this->expectExceptionCode(400);
        $this->service(TestUsers::LIAM)->getByChannel(1, ['limit' => '500']);
    }

    public function test_a_message_is_read_by_channel_members_and_edited_by_its_author_only(): void
    {
        $this->messages->method('getById')->willReturn(['message_id' => 9, 'channel_id' => 5, 'user_id' => 2, 'message_text' => 'x']);
        $this->messages->expects($this->never())->method('update');
        $this->messages->expects($this->never())->method('delete');

        foreach ([
            fn () => $this->service(TestUsers::SOFIA)->getById(9),                                  // stairway B
            fn () => $this->service(TestUsers::ANA)->update(9, ['message_text' => 'y']),            // reads, not the author
        ] as $call) {
            try {
                $call();
                $this->fail('expected 403');
            } catch (ApiException $e) {
                $this->assertSame(403, $e->getCode());
            }
        }
    }

    public function test_a_manager_cannot_delete_a_message_in_a_building_they_only_live_in(): void
    {
        $this->messages->method('getById')->willReturn(['message_id' => 9, 'channel_id' => 6, 'user_id' => 4, 'message_text' => 'x']);
        $this->messages->expects($this->never())->method('delete');

        $this->expectException(ApiException::class);
        $this->expectExceptionCode(403);
        $this->service(array_merge(TestUsers::ANA, ['home_building_id' => 2]))->delete(9);   // reads channel 6, manages building 1
    }
}
