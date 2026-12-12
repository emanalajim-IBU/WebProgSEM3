<?php

require_once __DIR__ . '/BaseService.php';
require_once __DIR__ . '/../dao/BuildingDao.php';
require_once __DIR__ . '/../dao/UserDao.php';
require_once __DIR__ . '/../dao/StairwayDao.php';
require_once __DIR__ . '/../dao/ChannelDao.php';
require_once __DIR__ . '/../dao/MaintenanceRequestDao.php';

/**
 * Buildings (the Discord categories). Admins create, change and delete them and choose the manager.
 * Everybody else only sees the buildings that concern them (AccessPolicy::visibleBuildingIds).
 * The workers of a building are managed by an admin or by the manager of that building.
 * A building has 1 to 4 stairways (A to D). Its general chat and one chat per stairway are created and
 * renamed here; the foreign keys delete them together with the stairway or building.
 */
class BuildingService extends BaseService
{
    private const STAIRWAY_NAMES = ['A', 'B', 'C', 'D'];
    /** channels.name is 100 characters and must still fit "<name> Stairway A" */
    private const MAX_NAME = 89;

    private BuildingDao $buildingDao;
    private UserDao $userDao;
    private StairwayDao $stairwayDao;
    private ChannelDao $channelDao;
    private MaintenanceRequestDao $requestDao;

    public function __construct(
        ?array $currentUser = null,
        ?BuildingDao $buildingDao = null,
        ?UserDao $userDao = null,
        ?AccessPolicy $accessPolicy = null,
        ?StairwayDao $stairwayDao = null,
        ?ChannelDao $channelDao = null,
        ?MaintenanceRequestDao $requestDao = null
    ) {
        $this->requestDao = $requestDao ?? new MaintenanceRequestDao();
        $this->stairwayDao = $stairwayDao ?? new StairwayDao();
        $this->channelDao = $channelDao ?? new ChannelDao();
        $this->buildingDao = $buildingDao ?? new BuildingDao();
        $this->userDao = $userDao ?? new UserDao();
        parent::__construct($this->buildingDao, $currentUser, $accessPolicy ?? new AccessPolicy($currentUser, $this->buildingDao));
    }

    protected function entityName(): string
    {
        return 'Building';
    }

    public function listFiltered(array $query): array
    {
        $visible = $this->access()->visibleBuildingIds();
        return $this->withStairways($visible === null ? $this->buildingDao->getAll() : $this->buildingDao->getByIds($visible));
    }

    public function getById(int $id): array
    {
        return $this->withStairways([parent::getById($id)])[0];
    }

    public function create(array $data): array
    {
        $clean = $this->validate($data, true);
        $stairways = $clean['stairways'];
        unset($clean['stairways']);

        $id = $this->buildingDao->insert($clean);
        $this->saveStairways($id, $stairways);
        $this->syncChannels($id, $clean['name']);
        return $this->withStairways([$this->find($id)])[0];
    }

    public function update(int $id, array $data): array
    {
        $current = $this->find($id);
        $this->checkCanModify($current);
        if (empty($data['is_active'])) {
            $this->requireActive($current); // the only change for a deactivated building is to activate it
        }
        $clean = $this->validate($data, false, $id);
        if (empty($clean)) {
            throw new ApiException('No valid fields to update', 400);
        }
        $stairways = $clean['stairways'] ?? null;
        unset($clean['stairways']);

        if (!empty($clean)) {
            $this->buildingDao->update($id, $clean);
        }
        if ($stairways !== null) {
            $this->saveStairways($id, $stairways);
        }
        if ($stairways !== null || isset($clean['name'])) {
            $this->syncChannels($id, $clean['name'] ?? $current['name']);
        }
        return $this->withStairways([$this->find($id)])[0];
    }

    /** A deactivated building keeps its history: reactivate it before deleting it. */
    public function delete(int $id): void
    {
        $current = $this->find($id);
        $this->checkCanModify($current);
        $this->requireActive($current);
        $this->buildingDao->delete($id);
    }

    private function requireActive(array $building): void
    {
        AccessPolicy::requireActive(['building_active' => $building['is_active'] ?? 1]);
    }

    /** Adds "stairways" to every building. */
    private function withStairways(array $buildings): array
    {
        $byBuilding = [];
        foreach ($this->stairwayDao->getByBuildingIds(array_column($buildings, 'building_id')) as $stairway) {
            $buildingId = $stairway['building_id'];
            unset($stairway['building_id']);
            $byBuilding[$buildingId][] = $stairway;
        }
        return array_map(
            fn (array $building) => $building + ['stairways' => $byBuilding[$building['building_id']] ?? []],
            $buildings
        );
    }

    /** Replaces the stairways by position: update A, B, ..., add the new ones, delete the extra ones at the end. */
    private function saveStairways(int $buildingId, array $stairways): void
    {
        $existing = $this->stairwayDao->getByBuildingIds([$buildingId]);
        foreach ($stairways as $i => $stairway) {
            if (isset($existing[$i])) {
                $this->stairwayDao->update((int) $existing[$i]['stairway_id'], $stairway);
            } else {
                $this->stairwayDao->insert($stairway + ['building_id' => $buildingId, 'name' => self::STAIRWAY_NAMES[$i]]);
            }
        }
        // their chats are deleted and the residents' stairway_id cleared by the foreign keys
        foreach (array_slice($existing, count($stairways)) as $extra) {
            $this->stairwayDao->delete((int) $extra['stairway_id']);
        }
    }

    /** Creates the missing general and stairway chats of a building and renames the ones with an old name. */
    private function syncChannels(int $buildingId, string $buildingName): void
    {
        $general = null;
        $byStairway = [];
        foreach ($this->channelDao->getByBuildingId($buildingId) as $channel) {
            if (!empty($channel['is_general'])) {
                $general = $channel;
            } elseif ($channel['stairway_id'] !== null) {
                $byStairway[$channel['stairway_id']] = $channel;
            }
        }

        $wanted = [[$general, "$buildingName General", ['is_general' => 1]]];
        foreach ($this->stairwayDao->getByBuildingIds([$buildingId]) as $stairway) {
            $wanted[] = [
                $byStairway[$stairway['stairway_id']] ?? null,
                "$buildingName Stairway {$stairway['name']}",
                ['stairway_id' => (int) $stairway['stairway_id']],
            ];
        }

        foreach ($wanted as [$channel, $name, $kind]) {
            if ($channel === null) {
                $this->channelDao->insert(['name' => $name, 'type' => 'public', 'building_id' => $buildingId] + $kind);
            } elseif ($channel['name'] !== $name) {
                $this->channelDao->update((int) $channel['channel_id'], ['name' => $name]);
            }
        }
    }

    protected function checkCanRead(array $row): void
    {
        if (!$this->access()->canSeeBuilding((int) $row['building_id'])) {
            throw new ApiException('You do not have access to this building', 403);
        }
    }

    protected function checkCanModify(array $row): void
    {
        $this->requireAdmin();
    }

    private function requireAdmin(): void
    {
        if (!$this->access()->isAdmin()) {
            throw new ApiException('Only admins can change buildings', 403);
        }
    }

    // ----- workers of a building -----

    public function getWorkers(int $buildingId): array
    {
        $this->findManaged($buildingId);
        return $this->buildingDao->getWorkers($buildingId);
    }

    /** Lets a worker serve this building. Returns the updated list of workers. */
    public function addWorker(int $buildingId, array $data): array
    {
        $this->requireActive($this->findManaged($buildingId));
        $errors = [];
        $workerId = $this->positiveInt($data, 'user_id', $errors, true);
        $this->throwIfErrors($errors);

        $worker = $this->userDao->getById($workerId);
        if ($worker === null || $worker['role'] !== 'worker') {
            throw new ApiException('Validation failed', 400, ['user_id' => 'user_id must be the id of a worker']);
        }
        if ($this->buildingDao->isWorkerOf($buildingId, $workerId)) {
            throw new ApiException('This worker already serves the building', 400);
        }
        $this->buildingDao->addWorker($buildingId, $workerId);
        return $this->buildingDao->getWorkers($buildingId);
    }

    public function removeWorker(int $buildingId, int $workerId): void
    {
        $this->requireActive($this->findManaged($buildingId));
        $open = $this->requestDao->countOpenForWorker($buildingId, $workerId);
        if ($open > 0) {
            throw new ApiException("This worker still has $open open request(s) in this building. Reassign or close them first.", 400);
        }
        if ($this->buildingDao->removeWorker($buildingId, $workerId) === 0) {
            throw new ApiException('This worker does not serve the building', 404);
        }
    }

    /** The building, 404 if missing, 403 unless the user is admin or its manager. */
    private function findManaged(int $buildingId): array
    {
        $building = $this->find($buildingId);
        $this->access()->requireManagerOf($buildingId, 'Only admins and the manager of this building can do this');
        return $building;
    }

    protected function validate(array $data, bool $isCreate, ?int $id = null): array
    {
        $this->requireAdmin();
        $errors = [];
        $clean = [];

        $name = $this->readString($data, 'name', self::MAX_NAME, $errors, $isCreate);
        if ($name !== null) {
            $existing = $this->buildingDao->getByName($name);
            if ($existing !== null && (int) $existing['building_id'] !== $id) {
                $errors['name'] = 'A building with this name already exists';
            } else {
                $clean['name'] = $name;
            }
        }

        $address = $this->readString($data, 'address', 200, $errors, $isCreate);
        if ($address !== null) {
            $clean['address'] = $address;
        }

        // The manager must be a user with the role "manager" (or empty = no manager yet)
        if (array_key_exists('manager_id', $data)) {
            if ($data['manager_id'] === null) {
                $clean['manager_id'] = null;
            } else {
                $managerId = $this->positiveInt($data, 'manager_id', $errors, false);
                if ($managerId !== null) {
                    $manager = $this->userDao->getById($managerId);
                    if ($manager === null || $manager['role'] !== 'manager') {
                        $errors['manager_id'] = 'manager_id must be the id of a manager';
                    } else {
                        $clean['manager_id'] = $managerId;
                    }
                }
            }
        }

        if (array_key_exists('is_active', $data)) {
            if (!in_array($data['is_active'], [true, false, 0, 1], true)) {
                $errors['is_active'] = 'is_active must be true or false';
            } else {
                $clean['is_active'] = (int) $data['is_active'];
            }
        }

        // Required for a new building; on update only when sent
        if ($isCreate || array_key_exists('stairways', $data)) {
            $stairways = $this->readStairways($data['stairways'] ?? null);
            if ($stairways === null) {
                $errors['stairways'] = 'stairways must be a list of 1 to 4 items with floors (1-100) and apartments_per_floor (1-50)';
            } else {
                $clean['stairways'] = $stairways;
            }
        }

        $this->throwIfErrors($errors);
        return $clean;
    }

    /** The cleaned stairway list, or null when it is not valid. */
    private function readStairways(mixed $list): ?array
    {
        if (!is_array($list) || !array_is_list($list) || count($list) < 1 || count($list) > count(self::STAIRWAY_NAMES)) {
            return null;
        }
        $clean = [];
        foreach ($list as $item) {
            $errors = [];
            $floors = is_array($item) ? $this->positiveInt($item, 'floors', $errors, true) : null;
            $apartments = is_array($item) ? $this->positiveInt($item, 'apartments_per_floor', $errors, true) : null;
            if ($floors === null || $floors > 100 || $apartments === null || $apartments > 50) {
                return null;
            }
            $clean[] = ['floors' => $floors, 'apartments_per_floor' => $apartments];
        }
        return $clean;
    }
}
