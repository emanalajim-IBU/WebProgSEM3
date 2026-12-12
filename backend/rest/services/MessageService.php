<?php

require_once __DIR__ . '/BaseService.php';
require_once __DIR__ . '/../dao/MessageDao.php';
require_once __DIR__ . '/../dao/ChannelDao.php';

/**
 * Chat messages.
 * Rules: the author is always the logged-in user; a user can read and write in a channel only when
 * AccessPolicy::canReadChannel allows it (building chat, private channels, ticket chats);
 * users can edit and delete only their own messages, admins every message.
 */
class MessageService extends BaseService
{
    private MessageDao $messageDao;
    private ChannelDao $channelDao;

    public function __construct(
        ?array $currentUser = null,
        ?MessageDao $messageDao = null,
        ?ChannelDao $channelDao = null,
        ?AccessPolicy $accessPolicy = null
    ) {
        $this->messageDao = $messageDao ?? new MessageDao();
        $this->channelDao = $channelDao ?? new ChannelDao();
        parent::__construct($this->messageDao, $currentUser, $accessPolicy);
    }

    protected function entityName(): string
    {
        return 'Message';
    }

    /** Messages with the author's name; optional filters channel_id and user_id. */
    public function listFiltered(array $query): array
    {
        if (isset($query['channel_id'])) {
            return $this->getByChannel($this->queryId($query, 'channel_id'), $query);
        }
        $userId = isset($query['user_id']) ? $this->queryId($query, 'user_id') : null;

        // shortcut: the readable channels are worked out in PHP, fine for a few dozen channels; use SQL if there are thousands
        $channelIds = $this->access()->isAdmin() ? null : array_map(
            fn (array $channel) => (int) $channel['channel_id'],
            array_filter($this->channelDao->getAll(), fn (array $channel) => $this->access()->canReadChannel($channel))
        );
        return $this->messageDao->getAllWithAuthor($userId, $channelIds === null ? null : array_values($channelIds));
    }

    /** Page size used when only ?offset= is sent, and the largest allowed ?limit=. */
    public const DEFAULT_LIMIT = 50;
    public const MAX_LIMIT = 100;

    /**
     * Messages of one channel, with the author's name, oldest first.
     * Pagination: ?limit=1..100 and ?offset=0.. (without both parameters: all messages,
     * which is what the chat view uses).
     */
    public function getByChannel(int $channelId, array $query = []): array
    {
        $this->findReadableChannel($channelId);

        if (!isset($query['limit']) && !isset($query['offset'])) {
            return $this->messageDao->getByChannelIdWithAuthor($channelId);
        }
        $limit = isset($query['limit']) ? $this->queryInt($query, 'limit', 1, self::MAX_LIMIT) : self::DEFAULT_LIMIT;
        $offset = isset($query['offset']) ? $this->queryInt($query, 'offset', 0, PHP_INT_MAX) : 0;
        return $this->messageDao->getByChannelIdWithAuthor($channelId, $limit, $offset);
    }

    /** A whole number between $min and $max from the query string, or 400. */
    private function queryInt(array $query, string $key, int $min, int $max): int
    {
        $value = $query[$key];
        if (!is_string($value) || !ctype_digit($value) || (int) $value < $min || (int) $value > $max) {
            $range = $max === PHP_INT_MAX ? "$min or more" : "between $min and $max";
            throw new ApiException("$key must be a whole number $range", 400);
        }
        return (int) $value;
    }

    protected function checkCanRead(array $row): void
    {
        $this->findReadableChannel((int) $row['channel_id']);
    }

    /** The author or an admin may delete; so may the manager of the channel's building (moderation). */
    public function delete(int $id): void
    {
        $row = $this->find($id);
        $channel = $this->findReadableChannel((int) $row['channel_id']);
        AccessPolicy::requireActive($channel);
        if ($this->access()->isManager() && $this->access()->canManageBuilding($channel['building_id'] === null ? null : (int) $channel['building_id'])) {
            $this->messageDao->delete($id);
            return;
        }
        parent::delete($id);
    }

    protected function checkCanModify(array $row): void
    {
        AccessPolicy::requireActive($this->findReadableChannel((int) $row['channel_id']));
        $this->requireOwnerOrAdmin((int) $row['user_id']);
    }

    /** The channel, or 404 if it does not exist, or 403 if the user may not use it. */
    private function findReadableChannel(int $channelId): array
    {
        $channel = $this->channelDao->getById($channelId);
        if ($channel === null) {
            throw new ApiException('Channel not found', 404);
        }
        if (!$this->access()->canReadChannel($channel)) {
            throw new ApiException('You do not have access to this channel', 403);
        }
        return $channel;
    }

    protected function validate(array $data, bool $isCreate, ?int $id = null): array
    {
        $errors = [];
        $clean = [];

        // The channel and the author cannot change after a message is created
        if ($isCreate) {
            $channelId = $this->positiveInt($data, 'channel_id', $errors, true);
            if ($channelId !== null) {
                if ($this->channelDao->getById($channelId) === null) {
                    $errors['channel_id'] = 'channel does not exist';
                } else {
                    AccessPolicy::requireActive($this->findReadableChannel($channelId)); // 403 when the user may not use it
                    $clean['channel_id'] = $channelId;
                }
            }

            // The author is the logged-in user; a user_id in the body is ignored
            $clean['user_id'] = $this->currentUserId();
        }

        $text = $this->readString($data, 'message_text', 2000, $errors, $isCreate);
        if ($text !== null) {
            $clean['message_text'] = $text;
        }

        $this->throwIfErrors($errors);
        return $clean;
    }
}
