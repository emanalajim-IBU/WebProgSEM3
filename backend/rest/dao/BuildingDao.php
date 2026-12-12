<?php

require_once __DIR__ . '/BaseDao.php';

class BuildingDao extends BaseDao
{
    public function __construct()
    {
        parent::__construct('buildings', 'building_id', ['name', 'address', 'manager_id', 'is_active']);
    }

    /** All buildings with the manager's name. */
    public function getAll(): array
    {
        return $this->query(
            'SELECT b.building_id, b.name, b.address, b.manager_id, b.is_active, m.full_name AS manager_name
             FROM buildings b LEFT JOIN users m ON m.user_id = b.manager_id
             ORDER BY b.building_id ASC'
        );
    }

    public function getById(int $id): ?array
    {
        return $this->queryOne(
            'SELECT b.building_id, b.name, b.address, b.manager_id, b.is_active, m.full_name AS manager_name
             FROM buildings b LEFT JOIN users m ON m.user_id = b.manager_id
             WHERE b.building_id = :id',
            ['id' => $id]
        );
    }

    /** Only these buildings (for managers, workers and residents). */
    public function getByIds(array $ids): array
    {
        $params = [];
        $list = $this->inList($ids, 'b', $params);
        return $this->query(
            'SELECT b.building_id, b.name, b.address, b.manager_id, b.is_active, m.full_name AS manager_name
             FROM buildings b LEFT JOIN users m ON m.user_id = b.manager_id
             WHERE b.building_id IN ' . $list . ' ORDER BY b.building_id ASC',
            $params
        );
    }

    public function getByName(string $name): ?array
    {
        return $this->queryOne('SELECT * FROM buildings WHERE name = :name', ['name' => $name]);
    }

    /** The user stops managing every building (role change). */
    public function clearManager(int $userId): void
    {
        $this->execute('UPDATE buildings SET manager_id = NULL WHERE manager_id = :id', ['id' => $userId]);
    }

    /** The user stops serving every building (role change). */
    public function removeWorkerEverywhere(int $userId): void
    {
        $this->execute('DELETE FROM building_workers WHERE user_id = :id', ['id' => $userId]);
    }

    /** Ids of the buildings this user manages. */
    public function getManagedIds(int $userId): array
    {
        $rows = $this->query('SELECT building_id FROM buildings WHERE manager_id = :id AND is_active = 1', ['id' => $userId]);
        return array_map('intval', array_column($rows, 'building_id'));
    }

    /** Ids of the buildings this worker serves. */
    public function getServedIds(int $userId): array
    {
        $rows = $this->query('SELECT bw.building_id FROM building_workers bw JOIN buildings b ON b.building_id = bw.building_id WHERE bw.user_id = :id AND b.is_active = 1', ['id' => $userId]);
        return array_map('intval', array_column($rows, 'building_id'));
    }

    /** The workers of one building (no password hashes). */
    public function getWorkers(int $buildingId): array
    {
        return $this->query(
            'SELECT u.user_id, u.full_name, u.email
             FROM building_workers bw JOIN users u ON u.user_id = bw.user_id
             WHERE bw.building_id = :id ORDER BY u.full_name',
            ['id' => $buildingId]
        );
    }

    public function isWorkerOf(int $buildingId, int $userId): bool
    {
        return $this->queryOne(
            'SELECT 1 AS found FROM building_workers WHERE building_id = :b AND user_id = :u',
            ['b' => $buildingId, 'u' => $userId]
        ) !== null;
    }

    public function addWorker(int $buildingId, int $userId): void
    {
        $this->execute(
            'INSERT INTO building_workers (building_id, user_id) VALUES (:b, :u)',
            ['b' => $buildingId, 'u' => $userId]
        );
    }

    /** Returns the number of removed links (0 = the worker did not serve this building). */
    public function removeWorker(int $buildingId, int $userId): int
    {
        return $this->execute(
            'DELETE FROM building_workers WHERE building_id = :b AND user_id = :u',
            ['b' => $buildingId, 'u' => $userId]
        );
    }
}
