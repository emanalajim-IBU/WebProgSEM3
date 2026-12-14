<?php

require_once __DIR__ . '/../rest/services/ApiException.php';

/**
 * AUTHORIZATION middleware: "are you allowed to do this?"
 *
 * Reusable for any route and any roles:
 *   Flight::route('POST /channels', ...)->addMiddleware(new RoleMiddleware(['admin']));
 *
 * Runs after AuthMiddleware (group middleware runs first), so Flight::get('user') is set.
 * Wrong role -> 403 (the user IS logged in, but not allowed).
 */
class RoleMiddleware
{
    /** @var string[] */
    private array $allowedRoles;

    public function __construct(array $allowedRoles)
    {
        $this->allowedRoles = $allowedRoles;
    }

    public function before(array $params): void
    {
        $user = Flight::get('user');
        if (!is_array($user) || !in_array($user['role'] ?? null, $this->allowedRoles, true)) {
            throw new ApiException('You do not have permission to do this', 403);
        }
    }
}
