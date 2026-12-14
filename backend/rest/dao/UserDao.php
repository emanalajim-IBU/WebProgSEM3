<?php

require_once __DIR__ . '/BaseDao.php';

class UserDao extends BaseDao
{
    //making this variable means that the passwords are safe.
    private const SAFE_COLUMNS = 'user_id, full_name, email, role, home_building_id, stairway_id, must_change_password';

    public function __construct()
    {
        parent::__construct('users', 'user_id', ['full_name', 'email', 'password_hash', 'role', 'home_building_id', 'stairway_id', 'must_change_password']);
    }

    public function getAll(): array
    {
        return $this->query('SELECT ' . self::SAFE_COLUMNS . ' FROM users');
    }

    /**
     * Users who live in one of these buildings or work as a worker in one of them
     * (what a manager is allowed to see).
     */
    public function getAllInBuildings(array $buildingIds): array
    {
        $params = [];
        $homes = $this->inList($buildingIds, 'h', $params);
        $served = $this->inList($buildingIds, 's', $params);
        return $this->query(
            'SELECT ' . self::SAFE_COLUMNS . ' FROM users
             WHERE home_building_id IN ' . $homes . '
                OR user_id IN (SELECT user_id FROM building_workers WHERE building_id IN ' . $served . ')',
            $params
        );
    }

    public function getById(int $id): ?array
    {
        return $this->queryOne(
            'SELECT ' . self::SAFE_COLUMNS . ',
                    (SELECT is_active FROM buildings WHERE building_id = users.home_building_id) AS home_building_active
             FROM users WHERE user_id = :id',
            ['id' => $id]
        );
    }

    public function getByEmail(string $email): ?array
    {
        return $this->queryOne('SELECT ' . self::SAFE_COLUMNS . ' FROM users WHERE email = :email', ['email' => $email]);
    }

    /** Number of users with this role (dashboard summary and the "last admin" rule). */
    public function countByRole(string $role): int
    {
        $row = $this->queryOne('SELECT COUNT(*) AS total FROM users WHERE role = :role', ['role' => $role]);
        return (int) ($row['total'] ?? 0);
    }

    /** Changes whenever the password changes; a token carries it, so old logins stop working. */
    public function getPasswordStamp(int $id): ?string
    {
        $row = $this->queryOne('SELECT LEFT(SHA2(password_hash, 256), 16) AS stamp FROM users WHERE user_id = :id', ['id' => $id]);
        return $row['stamp'] ?? null;
    }

    //only way to retrieve the passwords when they are needed.
    public function getByEmailForLogin(string $email): ?array
    {
        return $this->queryOne('SELECT * FROM users WHERE email = :email', ['email' => $email]);
    }
}
