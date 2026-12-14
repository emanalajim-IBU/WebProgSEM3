<?php

require_once __DIR__ . '/ApiException.php';
require_once __DIR__ . '/../dao/BaseDao.php';
require_once __DIR__ . '/AccessPolicy.php';

/**
 * Shared service logic: reading, creating, updating and deleting with validation.
 * Child services only describe their own validation and permission rules.
 * Services are the only layer that calls the DAO classes.
 *
 * $currentUser is the logged-in user from the JWT (Flight::get('user')):
 * ['user_id' => 2, 'full_name' => ..., 'email' => ..., 'role' => 'resident'].
 * Identity always comes from here, never from the request body.
 */
abstract class BaseService
{
    protected BaseDao $dao;
    protected ?array $currentUser;
    private ?AccessPolicy $accessPolicy;

    public function __construct(BaseDao $dao, ?array $currentUser = null, ?AccessPolicy $accessPolicy = null)
    {
        $this->dao = $dao;
        $this->currentUser = $currentUser;
        $this->accessPolicy = $accessPolicy;
    }

    /** Name used in "not found" messages, for example "User". */
    abstract protected function entityName(): string;

    /**
     * Checks the input and returns only the allowed, cleaned columns.
     * $isCreate is true when a new row is created; $id is the row being updated.
     */
    abstract protected function validate(array $data, bool $isCreate, ?int $id = null): array;

    public function getAll(): array
    {
        return $this->dao->getAll();
    }

    /** List for GET requests; child services add query filters. */
    public function listFiltered(array $query): array
    {
        return $this->getAll();
    }

    public function getById(int $id): array
    {
        $row = $this->find($id);
        $this->checkCanRead($row);
        return $row;
    }

    public function create(array $data): array
    {
        $clean = $this->validate($data, true);
        $id = $this->dao->insert($clean);
        return $this->find($id);
    }

    public function update(int $id, array $data): array
    {
        $this->checkCanModify($this->find($id));
        $clean = $this->validate($data, false, $id);
        if (empty($clean)) {
            throw new ApiException('No valid fields to update', 400);
        }
        $this->dao->update($id, $clean);
        return $this->find($id);
    }

    public function delete(int $id): void
    {
        $this->checkCanModify($this->find($id));
        $this->dao->delete($id);
    }

    /** The row with this id, or 404. No permission check. */
    protected function find(int $id): array
    {
        $row = $this->dao->getById($id);
        if ($row === null) {
            throw new ApiException($this->entityName() . ' not found', 404);
        }
        return $row;
    }

    // ----- permission hooks (child services override them) -----

    /** Throws 403 when the current user may not see this row. Default: everybody may. */
    protected function checkCanRead(array $row): void
    {
    }

    /** Throws 403 when the current user may not change or delete this row. Default: read rule. */
    protected function checkCanModify(array $row): void
    {
        $this->checkCanRead($row);
    }

    // ----- current user helpers -----

    /** The building and role rules (see AccessPolicy). */
    protected function access(): AccessPolicy
    {
        return $this->accessPolicy ??= new AccessPolicy($this->currentUser);
    }

    protected function isAdmin(): bool
    {
        return ($this->currentUser['role'] ?? null) === 'admin';
    }

    /** Id of the logged-in user; 401 when the service runs without one. */
    protected function currentUserId(): int
    {
        if (!isset($this->currentUser['user_id'])) {
            throw new ApiException('Authentication required', 401);
        }
        return (int) $this->currentUser['user_id'];
    }

    /** Ownership rule: admins may change everything, residents only their own rows. */
    protected function requireOwnerOrAdmin(int $ownerId): void
    {
        if (!$this->isAdmin() && $ownerId !== $this->currentUserId()) {
            throw new ApiException('You can only change your own ' . strtolower($this->entityName()) . 's', 403);
        }
    }

    // ----- validation helpers -----

    protected function throwIfErrors(array $errors): void
    {
        if (!empty($errors)) {
            throw new ApiException('Validation failed', 400, $errors);
        }
    }

    protected function readString(array $data, string $field, int $max, array &$errors, bool $required): ?string
    {
        if (!array_key_exists($field, $data)) {
            if ($required) {
                $errors[$field] = "$field is required";
            }
            return null;
        }
        if (!is_string($data[$field])) {
            $errors[$field] = "$field must be a string";
            return null;
        }
        $value = trim($data[$field]);
        if ($value === '' || mb_strlen($value) > $max) {
            $errors[$field] = "$field must be between 1 and $max characters";
            return null;
        }
        return $value;
    }

    protected function positiveInt(array $data, string $field, array &$errors, bool $required): ?int
    {
        if (!array_key_exists($field, $data)) {
            if ($required) {
                $errors[$field] = "$field is required";
            }
            return null;
        }
        $value = $data[$field];
        if (is_string($value) && ctype_digit($value)) {
            $value = (int) $value;
        }
        if (!is_int($value) || $value < 1) {
            $errors[$field] = "$field must be a positive integer";
            return null;
        }
        return $value;
    }

    protected function oneOf(array $data, string $field, array $allowed, array &$errors, bool $required, ?string $default = null): ?string
    {
        if (!array_key_exists($field, $data)) {
            if ($default !== null) {
                return $default;
            }
            if ($required) {
                $errors[$field] = "$field is required";
            }
            return null;
        }
        if (!is_string($data[$field]) || !in_array($data[$field], $allowed, true)) {
            $errors[$field] = "$field must be one of: " . implode(', ', $allowed);
            return null;
        }
        return $data[$field];
    }

    /** Reads a positive integer from the query string (for filters). */
    protected function queryId(array $query, string $key): int
    {
        $value = $query[$key] ?? null;
        if (!is_string($value) || !ctype_digit($value) || (int) $value < 1) {
            throw new ApiException("$key must be a positive integer", 400);
        }
        return (int) $value;
    }
}
