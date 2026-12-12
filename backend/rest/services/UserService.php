<?php

require_once __DIR__ . '/BaseService.php';
require_once __DIR__ . '/../dao/UserDao.php';
require_once __DIR__ . '/../dao/BuildingDao.php';
require_once __DIR__ . '/../dao/MaintenanceRequestDao.php';

/**
 * Users. Roles: admin, manager, worker, resident.
 * /users is for admins (everything) and managers (they see, create, change and delete the residents of their buildings);
 * managers may also change and delete the residents of their buildings (never other roles). Residents and
 * workers only get the numbers from summary().
 * There is no public registration: an admin or manager creates the account. If no password is sent,
 * a random temporary password is generated and returned ONCE as "temporary_password". Every account that
 * somebody else creates must change its password at the first login (users.must_change_password).
 * The building must never be left without an admin (see update() and delete()).
 */
class UserService extends BaseService
{
    public const ROLES = ['admin', 'manager', 'worker', 'resident'];

    private UserDao $userDao;
    private ?BuildingDao $buildingDao;
    private ?MaintenanceRequestDao $requestDao;

    public function __construct(?array $currentUser = null, ?UserDao $userDao = null, ?AccessPolicy $accessPolicy = null,
        ?BuildingDao $buildingDao = null, ?MaintenanceRequestDao $requestDao = null)
    {
        // only needed for a role change, so they are created on first use
        $this->buildingDao = $buildingDao;
        $this->requestDao = $requestDao;
        $this->userDao = $userDao ?? new UserDao();
        parent::__construct($this->userDao, $currentUser, $accessPolicy);
    }

    protected function entityName(): string
    {
        return 'User';
    }

    /** Numbers for the dashboard: no names or emails, so every logged-in user may see them. */
    public function summary(): array
    {
        return [
            'residents' => $this->userDao->countByRole('resident'),
            'admins' => $this->userDao->countByRole('admin'),
            'managers' => $this->userDao->countByRole('manager'),
            'workers' => $this->userDao->countByRole('worker'),
        ];
    }

    /** Admins see everybody, managers the residents and workers of their buildings. */
    public function listFiltered(array $query): array
    {
        if ($this->access()->isAdmin()) {
            return $this->userDao->getAll();
        }
        return $this->userDao->getAllInBuildings($this->access()->managedBuildingIds());
    }

    protected function checkCanRead(array $row): void
    {
        // No current user = AuthService changing its own account (it has already identified the user)
        if ($this->currentUser === null || $this->access()->isAdmin()) {
            return;
        }
        $managed = $this->access()->managedBuildingIds();
        $home = $row['home_building_id'] === null ? null : (int) $row['home_building_id'];
        $workerBuildings = $row['role'] === 'worker' ? $this->access()->buildingsServedBy((int) $row['user_id']) : [];
        if (!in_array($home, $managed, true) && empty(array_intersect($workerBuildings, $managed))) {
            throw new ApiException('You can only see users of the buildings you manage', 403);
        }
    }

    /** Admins change anybody; a manager only residents whose home building they manage. */
    protected function checkCanModify(array $row): void
    {
        if ($this->currentUser === null || $this->access()->isAdmin()) {
            return;
        }
        $home = $row['home_building_id'] === null ? null : (int) $row['home_building_id'];
        if ($row['role'] !== 'resident' || !$this->access()->canManageBuilding($home)) {
            throw new ApiException('Managers can only change the residents of their own buildings', 403);
        }
    }

    /**
     * Creates the account. Without "password" a random one is generated and returned once as
     * "temporary_password". The new user must change it at the first login.
     */
    public function create(array $data): array
    {
        $temporary = null;
        if (!array_key_exists('password', $data)) {
            $temporary = $this->randomPassword();
            $data['password'] = $temporary;
        }
        $user = parent::create($data);
        if ($temporary !== null) {
            $user['temporary_password'] = $temporary;
        }
        return $user;
    }

    /** 12 random letters and digits, without look-alike characters (0/O, 1/l/I). */
    private function randomPassword(): string
    {
        $alphabet = 'abcdefghjkmnpqrstuvwxyzABCDEFGHJKLMNPQRSTUVWXYZ23456789';
        $password = '';
        for ($i = 0; $i < 12; $i++) {
            $password .= $alphabet[random_int(0, strlen($alphabet) - 1)];
        }
        return $password;
    }

    /**
     * Rules: an admin cannot change their own role, and the last admin cannot get any other role.
     */
    public function update(int $id, array $data): array
    {
        $user = $this->find($id);
        // Invalid role values are reported by validate() as usual
        if ($user['role'] === 'admin' && isset($data['role']) && $data['role'] !== 'admin') {
            if ($this->currentUser !== null && $id === $this->currentUserId()) {
                throw new ApiException('You cannot change your own role', 400);
            }
            $this->requireAnotherAdmin();
        }
        $updated = parent::update($id, $data);
        if (($data['role'] ?? $user['role']) !== $user['role']) {
            $this->dropRoleLinks($id, $user['role']);
        }
        return $updated;
    }

    /** A former manager or worker must not keep buildings or requests (or get them back later). */
    private function dropRoleLinks(int $userId, string $oldRole): void
    {
        if ($oldRole === 'manager') {
            ($this->buildingDao ??= new BuildingDao())->clearManager($userId);
        } elseif ($oldRole === 'worker') {
            ($this->buildingDao ??= new BuildingDao())->removeWorkerEverywhere($userId);
            ($this->requestDao ??= new MaintenanceRequestDao())->unassignOpen($userId);
        }
    }

    /** Rules: an admin cannot delete their own account, and the last admin cannot be deleted. */
    public function delete(int $id): void
    {
        $user = $this->find($id);
        $this->checkCanModify($user);
        if ($this->currentUser !== null && $id === $this->currentUserId()) {
            throw new ApiException('You cannot delete your own account', 400);
        }
        if ($user['role'] === 'admin') {
            $this->requireAnotherAdmin();
        }
        $this->userDao->delete($id);
    }

    /** 400 when the user being changed is the only admin left. */
    private function requireAnotherAdmin(): void
    {
        if ($this->userDao->countByRole('admin') <= 1) {
            throw new ApiException('The building must keep at least one admin', 400);
        }
    }

    protected function validate(array $data, bool $isCreate, ?int $id = null): array
    {
        $errors = [];
        $clean = [];
        $current = $id === null ? null : $this->find($id);

        $fullName = $this->readString($data, 'full_name', 100, $errors, $isCreate);
        if ($fullName !== null) {
            $clean['full_name'] = $fullName;
        }

        $email = $this->readString($data, 'email', 150, $errors, $isCreate);
        if ($email !== null) {
            $email = strtolower($email);
            if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $errors['email'] = 'email must be a valid email address';
            } else {
                $existing = $this->userDao->getByEmail($email);
                if ($existing !== null && (int) $existing['user_id'] !== $id) {
                    $errors['email'] = 'A user with this email already exists';
                } else {
                    $clean['email'] = $email;
                }
            }
        }

        // The own password needs the current one, which only PUT /auth/me asks for (it has no current user here)
        if (array_key_exists('password', $data) && $this->currentUser !== null && $id !== null && $id === $this->currentUserId()) {
            $errors['password'] = 'change your own password on the profile page';
        }

        // The password is hashed here and only the hash is stored
        if (array_key_exists('password', $data) && !isset($errors['password'])) {
            $password = $data['password'];
            if (!is_string($password) || strlen($password) < 8 || strlen($password) > 72) {
                $errors['password'] = 'password must be between 8 and 72 characters';
            } else {
                $clean['password_hash'] = password_hash($password, PASSWORD_DEFAULT);
                // A password that somebody else sets is temporary: the user must change it at the next login.
                // (Own password changes go through AuthService, which has no current user here.)
                if ($isCreate || ($this->currentUser !== null && $id !== $this->currentUserId())) {
                    $clean['must_change_password'] = 1;
                }
            }
        } elseif ($isCreate) {
            $errors['password'] = 'password is required';
        }

        $role = $this->oneOf($data, 'role', self::ROLES, $errors, false, $isCreate ? 'resident' : null);
        if ($role !== null) {
            $clean['role'] = $role;
        }

        $this->validateBuilding($data, $role ?? ($current['role'] ?? 'resident'), $current, $clean, $errors);
        $this->validateStairway($data, $role ?? ($current['role'] ?? 'resident'), $current, $clean, $errors);

        $this->throwIfErrors($errors);

        // A manager only handles residents, and only inside buildings they manage
        if ($this->currentUser !== null && !$this->access()->isAdmin()) {
            if (($clean['role'] ?? 'resident') !== 'resident') {
                throw new ApiException('Managers can only work with residents', 403);
            }
            if ($isCreate || array_key_exists('home_building_id', $clean)) {
                $this->access()->requireManagerOf($clean['home_building_id'] ?? null, 'You can only add residents to a building you manage');
            }
        }
        return $clean;
    }

    /** home_building_id: required for residents, optional for the others, and the building must exist. */
    private function validateBuilding(array $data, string $role, ?array $current, array &$clean, array &$errors): void
    {
        $home = $current['home_building_id'] ?? null;
        if (array_key_exists('home_building_id', $data)) {
            $home = null;
            if ($data['home_building_id'] !== null) {
                $home = $this->positiveInt($data, 'home_building_id', $errors, false);
                if ($home !== null && !$this->access()->buildingExists($home)) {
                    $errors['home_building_id'] = 'building does not exist';
                    $home = null;
                } elseif ($home !== null && $home != ($current['home_building_id'] ?? null) && $this->access()->isArchivedBuilding($home)) {
                    $errors['home_building_id'] = 'this building is deactivated';
                    $home = null;
                }
            }
            if (!array_key_exists('home_building_id', $errors)) {
                $clean['home_building_id'] = $home;
            }
        }
        if ($role === 'resident' && $home === null && !array_key_exists('home_building_id', $errors)) {
            $errors['home_building_id'] = 'a resident needs a home building';
        }
    }

    /**
     * stairway_id: must be a stairway of the home building; required when a resident is created.
     * A new home building without a stairway_id clears the old one.
     */
    private function validateStairway(array $data, string $role, ?array $current, array &$clean, array &$errors): void
    {
        if (isset($errors['home_building_id'])) {
            return;
        }
        $oldHome = $current['home_building_id'] ?? null;
        $home = array_key_exists('home_building_id', $clean) ? $clean['home_building_id'] : $oldHome;

        if (($data['stairway_id'] ?? null) !== null) {
            $stairwayId = $this->positiveInt($data, 'stairway_id', $errors, false);
            if ($stairwayId === null) {
                return;
            }
            if ($home === null || !$this->access()->isStairwayOf($stairwayId, (int) $home)) {
                $errors['stairway_id'] = 'stairway_id must be a stairway of the home building';
                return;
            }
            $clean['stairway_id'] = $stairwayId;
        } elseif ($current === null && $role === 'resident') {
            $errors['stairway_id'] = 'a resident needs a stairway';
        } elseif (array_key_exists('stairway_id', $data) || ($current !== null && $home != $oldHome)) {
            $clean['stairway_id'] = null;
        }
    }
}
