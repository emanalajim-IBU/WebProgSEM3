<?php

require_once __DIR__ . '/BaseDao.php';

class ChannelDao extends BaseDao
{
    /** Channel columns plus the two ids a ticket chat needs for its access rule (NULL for normal channels). */
    private const WITH_REQUEST = 'SELECT c.channel_id, c.name, c.type, c.building_id, c.request_id,
                                         c.stairway_id, c.is_general,
                                         r.user_id AS requester_id, r.assigned_to, b.is_active AS building_active
                                  FROM channels c LEFT JOIN maintenance_requests r ON r.request_id = c.request_id
                                  LEFT JOIN buildings b ON b.building_id = c.building_id';

    public function __construct()
    {
        parent::__construct('channels', 'channel_id', ['name', 'type', 'building_id', 'request_id', 'stairway_id', 'is_general']);
    }

    public function getAll(): array
    {
        return $this->query(self::WITH_REQUEST . ' ORDER BY c.channel_id ASC');
    }

    public function getById(int $id): ?array
    {
        return $this->queryOne(self::WITH_REQUEST . ' WHERE c.channel_id = :id', ['id' => $id]);
    }

    public function getByName(string $name): ?array
    {
        return $this->queryOne('SELECT * FROM channels WHERE name = :name', ['name' => $name]);
    }

    /** Every channel of one building. */
    public function getByBuildingId(int $buildingId): array
    {
        return $this->query('SELECT * FROM channels WHERE building_id = :id', ['id' => $buildingId]);
    }

    /** The ticket chat of a maintenance request, or null if it has none yet. */
    public function getByRequestId(int $requestId): ?array
    {
        return $this->queryOne(self::WITH_REQUEST . ' WHERE c.request_id = :id', ['id' => $requestId]);
    }
}
