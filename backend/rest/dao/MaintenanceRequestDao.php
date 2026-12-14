<?php

require_once __DIR__ . '/BaseDao.php';

class MaintenanceRequestDao extends BaseDao
{
    private const SELECT = 'SELECT r.request_id, r.user_id, r.building_id, r.assigned_to, r.title, r.category,
                                   r.priority, r.status, COALESCE(u.full_name, \'Deleted user\') AS full_name,
                                   b.name AS building_name, b.is_active AS building_active, w.full_name AS worker_name
                            FROM maintenance_requests r
                            LEFT JOIN users u ON u.user_id = r.user_id
                            JOIN buildings b ON b.building_id = r.building_id
                            LEFT JOIN users w ON w.user_id = r.assigned_to';

    public function __construct()
    {
        parent::__construct(
            'maintenance_requests',
            'request_id',
            ['user_id', 'building_id', 'assigned_to', 'title', 'category', 'priority', 'status']
        );
    }

    /** Requests of this building that the worker still has to finish. */
    public function countOpenForWorker(int $buildingId, int $workerId): int
    {
        $row = $this->queryOne(
            'SELECT COUNT(*) AS total FROM maintenance_requests
             WHERE building_id = :b AND assigned_to = :w AND status NOT IN (\'done\', \'cancelled\')',
            ['b' => $buildingId, 'w' => $workerId]
        );
        return (int) $row['total'];
    }

    /** The worker's unfinished requests go back to review without a worker. */
    public function unassignOpen(int $workerId): void
    {
        $this->execute(
            'UPDATE maintenance_requests
             SET assigned_to = NULL, status = CASE WHEN status IN (\'assigned\', \'in_progress\') THEN \'in_review\' ELSE status END
             WHERE assigned_to = :id AND status NOT IN (\'done\', \'cancelled\')',
            ['id' => $workerId]
        );
    }

    public function getById(int $id): ?array
    {
        return $this->queryOne(self::SELECT . ' WHERE r.request_id = :id', ['id' => $id]);
    }

    /**
     * Requests with the requester's, building's and worker's name.
     * Optional filters (a missing key means "do not filter"): status, user_id, building_id,
     * assigned_to, and building_ids (a list: only requests of these buildings; with also_user_id the requests
     * of that user are included as well).
     */
    public function getAllWithRequester(array $filters = []): array
    {
        $where = [];
        $params = [];
        foreach (['status', 'user_id', 'building_id', 'assigned_to'] as $column) {
            if (isset($filters[$column])) {
                $where[] = "r.$column = :$column";
                $params[$column] = $filters[$column];
            }
        }
        if (isset($filters['building_ids'])) {
            $inBuildings = 'r.building_id IN ' . $this->inList($filters['building_ids'], 'b', $params);
            if (isset($filters['also_user_id'])) {
                // or the requests this user made themselves
                $inBuildings = '(' . $inBuildings . ' OR r.user_id = :also_user_id)';
                $params['also_user_id'] = $filters['also_user_id'];
            }
            $where[] = $inBuildings;
        }

        return $this->query(
            self::SELECT
            . (empty($where) ? '' : ' WHERE ' . implode(' AND ', $where))
            . ' ORDER BY r.request_id ASC',
            $params
        );
    }
}
