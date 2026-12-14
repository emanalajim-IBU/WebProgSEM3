<?php

require_once __DIR__ . '/BaseDao.php';

class MessageDao extends BaseDao
{
    public function __construct()
    {
        parent::__construct('messages', 'message_id', ['channel_id', 'user_id', 'message_text']);
    }

    /**
     * All messages with the author's name.
     * $userId: only messages of this author (null = all authors).
     * $channelIds: only messages of these channels (null = every channel, [] = none).
     */
    public function getAllWithAuthor(?int $userId = null, ?array $channelIds = null): array
    {
        $where = [];
        $params = [];
        if ($userId !== null) {
            $where[] = 'm.user_id = :user_id';
            $params['user_id'] = $userId;
        }
        if ($channelIds !== null) {
            $where[] = 'm.channel_id IN ' . $this->inList($channelIds, 'c', $params);
        }

        return $this->query(
            'SELECT m.message_id, m.channel_id, m.user_id, m.message_text, COALESCE(u.full_name, \'Deleted user\') AS full_name
             FROM messages m
             LEFT JOIN users u ON u.user_id = m.user_id'
            . (empty($where) ? '' : ' WHERE ' . implode(' AND ', $where))
            . ' ORDER BY m.message_id ASC',
            $params
        );
    }

    /**
     * Messages of one channel together with the author's name (for the chat view), oldest first.
     * $limit null = all messages; otherwise $limit messages starting after the first $offset.
     * (There is no created_at column, so message_id gives the order.)
     */
    public function getByChannelIdWithAuthor(int $channelId, ?int $limit = null, int $offset = 0): array
    {
        $sql = 'SELECT m.message_id, m.channel_id, m.user_id, m.message_text, COALESCE(u.full_name, \'Deleted user\') AS full_name
                FROM messages m
                LEFT JOIN users u ON u.user_id = m.user_id
                WHERE m.channel_id = :channel_id
                ORDER BY m.message_id ASC';
        if ($limit === null) {
            return $this->query($sql, ['channel_id' => $channelId]);
        }

        // LIMIT and OFFSET must be bound as integers, so bindValue() is used here instead of query()
        $statement = $this->connection->prepare($sql . ' LIMIT :limit OFFSET :offset');
        $statement->bindValue('channel_id', $channelId, PDO::PARAM_INT);
        $statement->bindValue('limit', $limit, PDO::PARAM_INT);
        $statement->bindValue('offset', $offset, PDO::PARAM_INT);
        $statement->execute();
        return $statement->fetchAll();
    }
}
