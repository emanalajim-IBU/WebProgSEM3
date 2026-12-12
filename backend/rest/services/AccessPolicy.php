<?php

require_once __DIR__ . '/ApiException.php';
require_once __DIR__ . '/../dao/BuildingDao.php';
require_once __DIR__ . '/../dao/StairwayDao.php';

/**
 * Who may see and do what, per building. The services call this class from checkCanRead()
 * and checkCanModify(); the rules are written here once.
 *
 * Roles (think of one Discord server):
 *  - admin    sees and does everything
 *  - manager  runs the buildings in buildings.manager_id
 *  - worker   serves the buildings in building_workers; sees only the requests assigned to them
 *  - resident lives in one building (users.home_building_id)
 * A manager or worker who also has a home building reads that building's chat like a resident.
 *
 * $user is the logged-in user (user_id, role, home_building_id, stairway_id). The DAOs are created only
 * when a lookup needs them, so unit tests that never ask for a building do not need a database.
 */
class AccessPolicy
{
    private ?array $user;
    private ?BuildingDao $buildingDao;
    private ?StairwayDao $stairwayDao;
    private ?array $managedIds = null;
    private ?array $servedIds = null;

    public function __construct(?array $user, ?BuildingDao $buildingDao = null, ?StairwayDao $stairwayDao = null)
    {
        $this->stairwayDao = $stairwayDao;
        $this->user = $user;
        $this->buildingDao = $buildingDao;
    }

    // ----- who is asking -----

    public function role(): ?string
    {
        return $this->user['role'] ?? null;
    }

    public function isAdmin(): bool
    {
        return $this->role() === 'admin';
    }

    public function isManager(): bool
    {
        return $this->role() === 'manager';
    }

    public function isWorker(): bool
    {
        return $this->role() === 'worker';
    }

    public function isResident(): bool
    {
        return $this->role() === 'resident';
    }

    public function userId(): int
    {
        if (!isset($this->user['user_id'])) {
            throw new ApiException('Authentication required', 401);
        }
        return (int) $this->user['user_id'];
    }

    public function homeBuildingId(): ?int
    {
        // living in a deactivated building gives no access to it
        $home = self::isArchived(['building_active' => $this->user['home_building_active'] ?? null])
            ? null : ($this->user['home_building_id'] ?? null);
        return $home === null ? null : (int) $home;
    }

    public function homeStairwayId(): ?int
    {
        $stairway = $this->user['stairway_id'] ?? null;
        return $stairway === null ? null : (int) $stairway;
    }

    // ----- deactivated buildings (sold, closed): history for the admin, read-only for everybody -----

    /** $row has building_active from the DAO (null or missing = no building, or active). */
    public static function isArchived(array $row): bool
    {
        return isset($row['building_active']) && (int) $row['building_active'] === 0;
    }

    public static function requireActive(array $row): void
    {
        if (self::isArchived($row)) {
            throw new ApiException('This building is deactivated, it can only be read', 400);
        }
    }

    // ----- buildings -----

    /** Ids of the buildings the current user manages (empty unless the role is manager). */
    public function managedBuildingIds(): array
    {
        if (!$this->isManager()) {
            return [];
        }
        return $this->managedIds ??= $this->buildings()->getManagedIds($this->userId());
    }

    /** Ids of the buildings the current user serves as a worker (empty unless the role is worker). */
    public function servedBuildingIds(): array
    {
        if (!$this->isWorker()) {
            return [];
        }
        return $this->servedIds ??= $this->buildings()->getServedIds($this->userId());
    }

    /** Admin, or the manager of this building. */
    public function canManageBuilding(?int $buildingId): bool
    {
        if ($this->isAdmin()) {
            return true;
        }
        return $buildingId !== null && in_array($buildingId, $this->managedBuildingIds(), true);
    }

    /** 403 unless the user is admin or the manager of this building. */
    public function requireManagerOf(?int $buildingId, string $message = 'You can only do this in a building you manage'): void
    {
        if (!$this->canManageBuilding($buildingId)) {
            throw new ApiException($message, 403);
        }
    }

    /**
     * Buildings the user may see (name, stairways): managed, served and home building.
     * null means "all buildings" (admin).
     */
    public function visibleBuildingIds(): ?array
    {
        if ($this->isAdmin()) {
            return null;
        }
        $ids = array_merge($this->managedBuildingIds(), $this->servedBuildingIds());
        if ($this->homeBuildingId() !== null) {
            $ids[] = $this->homeBuildingId();
        }
        return array_values(array_unique($ids));
    }

    public function canSeeBuilding(int $buildingId): bool
    {
        $visible = $this->visibleBuildingIds();
        return $visible === null || in_array($buildingId, $visible, true);
    }

    // ----- chat -----

    /**
     * May the user read and write in this channel? $channel needs: type, building_id, stairway_id, request_id,
     * requester_id and assigned_to (ChannelDao returns all of them).
     * The ticket chat of a request is worked out from the request every time (nothing is stored),
     * so a worker who is reassigned loses access at once.
     */
    public function canReadChannel(array $channel): bool
    {
        if ($this->isAdmin()) {
            return true;
        }
        if (self::isArchived($channel)) {
            return false;
        }
        $buildingId = isset($channel['building_id']) ? (int) $channel['building_id'] : null;
        $me = $this->userId();

        if (($channel['request_id'] ?? null) !== null) {
            return (int) ($channel['requester_id'] ?? 0) === $me
                || ($this->isWorker() && (int) ($channel['assigned_to'] ?? 0) === $me)
                || $this->canManageBuilding($buildingId);
        }
        if ($buildingId === null) {
            return $this->isManager(); // management channel ("Committee"): admins and all managers
        }
        if ($this->canManageBuilding($buildingId)) {
            return true;
        }
        if ($channel['type'] === 'private' || $this->homeBuildingId() !== $buildingId) {
            return false;
        }
        // a stairway chat is only for the people of that stairway
        $stairwayId = $channel['stairway_id'] ?? null;
        return $stairwayId === null || (int) $stairwayId === $this->homeStairwayId();
    }

    // ----- maintenance requests -----

    /** Admin: all; manager: their buildings and their own requests; worker: assigned to them; resident: their own. */
    public function canSeeRequest(array $request): bool
    {
        if ($this->isAdmin()) {
            return true;
        }
        if (self::isArchived($request)) {
            return false;
        }
        $me = $this->userId();
        if ($this->isManager()) {
            return $this->canManageBuilding((int) $request['building_id']) || (int) $request['user_id'] === $me;
        }
        if ($this->isWorker()) {
            return (int) ($request['assigned_to'] ?? 0) === $me;
        }
        return (int) $request['user_id'] === $me;
    }

    /** Ids of the buildings another user serves as a worker (a manager looks up their workers). */
    public function buildingsServedBy(int $userId): array
    {
        return $this->buildings()->getServedIds($userId);
    }

    /** Does this worker serve this building? */
    public function isWorkerOf(int $workerId, int $buildingId): bool
    {
        return $this->buildings()->isWorkerOf($buildingId, $workerId);
    }

    public function isStairwayOf(int $stairwayId, int $buildingId): bool
    {
        $stairway = ($this->stairwayDao ??= new StairwayDao())->getById($stairwayId);
        return $stairway !== null && (int) $stairway['building_id'] === $buildingId;
    }

    public function buildingExists(int $buildingId): bool
    {
        return $this->buildings()->getById($buildingId) !== null;
    }

    public function isArchivedBuilding(int $buildingId): bool
    {
        return self::isArchived(['building_active' => $this->buildings()->getById($buildingId)['is_active'] ?? null]);
    }

    private function buildings(): BuildingDao
    {
        return $this->buildingDao ??= new BuildingDao();
    }
}
