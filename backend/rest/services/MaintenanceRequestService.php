<?php

require_once __DIR__ . '/BaseService.php';
require_once __DIR__ . '/../dao/MaintenanceRequestDao.php';
require_once __DIR__ . '/../dao/ChannelDao.php';
require_once __DIR__ . '/../dao/UserDao.php';

/**
 * Maintenance requests (the tickets).
 *
 * Who sees what (AccessPolicy::canSeeRequest): admins all, managers the requests of their buildings,
 * workers the requests assigned to them, residents their own.
 * Who does what:
 *  - resident: creates a request (for their home building) and cancels it while it is "new";
 *    can edit the title while it is "new".
 *  - manager (of that building) and admin: set category, priority and status, and assign a worker.
 *  - worker: marks an assigned request "in_progress" and then "done".
 * Assigning a worker sets the status to "assigned" and opens the private ticket chat for the request.
 * A "done" or "cancelled" request is closed: its status never changes again.
 */
class MaintenanceRequestService extends BaseService
{
    public const STATUSES = ['new', 'in_review', 'assigned', 'in_progress', 'done', 'cancelled'];
    public const CATEGORIES = ['plumbing', 'electrical', 'heating', 'elevator', 'common_area', 'other'];
    public const PRIORITIES = ['low', 'normal', 'urgent'];
    private const CLOSED = ['done', 'cancelled'];

    private MaintenanceRequestDao $requestDao;
    private ChannelDao $channelDao;
    private UserDao $userDao;

    public function __construct(
        ?array $currentUser = null,
        ?MaintenanceRequestDao $requestDao = null,
        ?ChannelDao $channelDao = null,
        ?UserDao $userDao = null,
        ?AccessPolicy $accessPolicy = null
    ) {
        $this->requestDao = $requestDao ?? new MaintenanceRequestDao();
        $this->channelDao = $channelDao ?? new ChannelDao();
        $this->userDao = $userDao ?? new UserDao();
        parent::__construct($this->requestDao, $currentUser, $accessPolicy);
    }

    protected function entityName(): string
    {
        return 'Maintenance request';
    }

    /** The requests this user may see; optional filters: status, user_id, building_id. */
    public function listFiltered(array $query): array
    {
        $filters = [];
        if (isset($query['status'])) {
            if (!in_array($query['status'], self::STATUSES, true)) {
                throw new ApiException('status must be one of: ' . implode(', ', self::STATUSES), 400);
            }
            $filters['status'] = $query['status'];
        }
        if (isset($query['user_id'])) {
            $filters['user_id'] = $this->queryId($query, 'user_id');
        }
        if (isset($query['building_id'])) {
            $filters['building_id'] = $this->queryId($query, 'building_id');
        }

        // The role decides what the user may see; the filters above only narrow it down
        $access = $this->access();
        if ($access->isManager()) {
            // their buildings, plus the requests they made themselves as a resident of some building
            $filters['building_ids'] = $access->managedBuildingIds();
            $filters['also_user_id'] = $access->userId();
        } elseif ($access->isWorker()) {
            $filters['assigned_to'] = $access->userId();
        } elseif ($access->isResident()) {
            $filters['user_id'] = $access->userId();
        }

        // Filtering happens in SQL, so only the matching rows are loaded
        $requests = $this->requestDao->getAllWithRequester($filters);
        if ($access->isAdmin()) {
            return $requests;
        }
        return array_values(array_filter($requests, fn (array $request) => !AccessPolicy::isArchived($request)));
    }

    protected function checkCanRead(array $row): void
    {
        if (!$this->access()->canSeeRequest($row)) {
            throw new ApiException('You do not have access to this request', 403);
        }
    }

    protected function checkCanModify(array $row): void
    {
        $this->checkCanRead($row);
        AccessPolicy::requireActive($row);
    }

    /**
     * Changes only the fields that differ (the edit form sends all of them); a body with nothing
     * new is not an error. Opens the ticket chat when a worker is assigned.
     */
    public function update(int $id, array $data): array
    {
        $current = $this->find($id);
        $this->checkCanModify($current);
        if (empty(array_intersect_key($data, array_flip(['title', 'category', 'priority', 'status', 'assigned_to'])))) {
            throw new ApiException('No valid fields to update', 400);
        }

        $clean = $this->validate($data, false, $id);
        if (empty($clean)) {
            return $current;
        }
        $this->requestDao->update($id, $clean);
        $request = $this->find($id);
        if (isset($clean['assigned_to'])) {
            $this->ensureTicketChannel($request);
        }
        return $request;
    }

    public function delete(int $id): void
    {
        $row = $this->find($id);
        $this->checkCanModify($row);
        $access = $this->access();
        if ($access->isWorker()) {
            throw new ApiException('Workers cannot delete requests', 403);
        }
        if (!$this->manages($row) && !in_array($row['status'], ['new', 'cancelled'], true)) {
            throw new ApiException('You can only delete a request that is new or cancelled', 403);
        }
        $this->requestDao->delete($id);
    }

    /** Admin, or the manager of the building the request belongs to (a manager's own request elsewhere is just a resident's). */
    private function manages(array $request): bool
    {
        return $this->access()->canManageBuilding((int) $request['building_id']);
    }

    /** One private chat per request; asking twice (a second assignment) does nothing. */
    private function ensureTicketChannel(array $request): void
    {
        if ($this->channelDao->getByRequestId((int) $request['request_id']) === null) {
            $this->channelDao->insert([
                // channels.name is 100 characters: cut a very long building name, never the number
                'name' => mb_substr($request['building_name'], 0, 100 - strlen('_' . $request['request_id'])) . '_' . $request['request_id'],
                'type' => 'private',
                'building_id' => (int) $request['building_id'],
                'request_id' => (int) $request['request_id'],
            ]);
        }
    }

    protected function validate(array $data, bool $isCreate, ?int $id = null): array
    {
        return $isCreate ? $this->validateCreate($data) : $this->validateUpdate($data, $this->find((int) $id));
    }

    private function validateCreate(array $data): array
    {
        $access = $this->access();
        // Residents, and managers who live in a building (their home building)
        if (!$access->isResident() && !$access->isManager()) {
            throw new ApiException('Only residents can create maintenance requests', 403);
        }
        if ($access->homeBuildingId() === null) {
            throw new ApiException('Your account is not linked to a building yet', 400);
        }

        $errors = [];
        // The requester and the building come from the logged-in user; the body cannot change them
        $clean = [
            'user_id' => $access->userId(),
            'building_id' => $access->homeBuildingId(),
            'status' => 'new',
        ];

        $title = $this->readString($data, 'title', 200, $errors, true);
        if ($title !== null) {
            $clean['title'] = $title;
        }
        $clean['category'] = $this->oneOf($data, 'category', self::CATEGORIES, $errors, false, 'other');
        $clean['priority'] = $this->oneOf($data, 'priority', self::PRIORITIES, $errors, false, 'normal');

        $this->throwIfErrors($errors);
        return $clean;
    }

    /** $current is the stored request; fields that are sent unchanged are accepted (the edit form sends everything). */
    private function validateUpdate(array $data, array $current): array
    {
        $errors = [];
        $clean = [];
        $access = $this->access();
        $isManagement = $this->manages($current);
        $isRequester = (int) $current['user_id'] === $access->userId();

        $title = $this->readString($data, 'title', 200, $errors, false);
        if ($title !== null && $title !== $current['title']) {
            if (!$isManagement && !($isRequester && $current['status'] === 'new')) {
                throw new ApiException('You can only edit the title of your own request while it is new', 403);
            }
            $clean['title'] = $title;
        }

        foreach (['category' => self::CATEGORIES, 'priority' => self::PRIORITIES] as $field => $allowed) {
            $value = $this->oneOf($data, $field, $allowed, $errors, false);
            if ($value !== null && $value !== $current[$field]) {
                if (!$isManagement) {
                    throw new ApiException("Only the building management can change the $field", 403);
                }
                $clean[$field] = $value;
            }
        }

        $status = $this->oneOf($data, 'status', self::STATUSES, $errors, false);
        $workerId = $current['assigned_to'] === null ? null : (int) $current['assigned_to'];
        $assignmentSent = array_key_exists('assigned_to', $data);

        if ($assignmentSent) {
            $newWorkerId = $data['assigned_to'] === null ? null : $this->positiveInt($data, 'assigned_to', $errors, false);
            if ($newWorkerId !== $workerId && !array_key_exists('assigned_to', $errors)) {
                if (!$isManagement) {
                    throw new ApiException('Only the building management can assign a worker', 403);
                }
                if (in_array($current['status'], self::CLOSED, true) || ($current['status'] === 'in_progress' && $workerId !== null)) {
                    throw new ApiException('A worker can only be changed before the work has started', 400);
                }
                if ($newWorkerId !== null) {
                    $this->requireWorkerOfBuilding($newWorkerId, (int) $current['building_id'], $errors);
                }
                $clean['assigned_to'] = $newWorkerId;
                $workerId = $newWorkerId;
                // Assigning moves the request on by itself; removing the worker puts it back in review
                if ($status === null) {
                    if ($newWorkerId !== null) {
                        $status = 'assigned';
                    } elseif ($current['status'] === 'assigned') {
                        $status = 'in_review';
                    }
                }
            }
        }

        if ($status !== null && $status !== $current['status']) {
            $this->checkStatusChange($current, $status, $workerId);
            $clean['status'] = $status;
        }

        $this->throwIfErrors($errors);
        return $clean;
    }

    /** 403/400 when this user may not move the request from $from to $to. */
    private function checkStatusChange(array $current, string $to, ?int $workerId): void
    {
        $from = $current['status'];
        if (in_array($from, self::CLOSED, true)) {
            throw new ApiException('This request is closed, its status cannot change anymore', 400);
        }
        $access = $this->access();
        if ($this->manages($current)) {
            if ($to === 'assigned' && $workerId === null) {
                throw new ApiException('Assign a worker (assigned_to) to set the status "assigned"', 400);
            }
            return;
        }
        // not the management of this building: the requester may cancel while new, the assigned worker moves it on
        $allowed = (int) $current['user_id'] === $access->userId() && !$access->isWorker()
            ? ($from === 'new' && $to === 'cancelled')
            : ($access->isWorker() && (($from === 'assigned' && $to === 'in_progress') || ($from === 'in_progress' && $to === 'done')));
        if (!$allowed) {
            throw new ApiException('You are not allowed to change the status from ' . $from . ' to ' . $to, 403);
        }
    }

    private function requireWorkerOfBuilding(int $workerId, int $buildingId, array &$errors): void
    {
        $worker = $this->userDao->getById($workerId);
        if ($worker === null || $worker['role'] !== 'worker') {
            $errors['assigned_to'] = 'assigned_to must be the id of a worker';
        } elseif (!$this->access()->isWorkerOf($workerId, $buildingId)) {
            $errors['assigned_to'] = 'this worker does not serve the building of the request';
        }
    }
}
