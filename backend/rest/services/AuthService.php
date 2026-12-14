<?php

require_once __DIR__ . '/ApiException.php';
require_once __DIR__ . '/Logger.php';
require_once __DIR__ . '/TokenService.php';
require_once __DIR__ . '/LoginThrottle.php';
require_once __DIR__ . '/UserService.php';
require_once __DIR__ . '/../dao/UserDao.php';

/**
 * Login and the own profile (/auth/me). There is no public registration: accounts are created by
 * an admin or a manager (UserService), with a temporary password that must be changed at the first login.
 * login is a public route; me() and updateMe() need a valid token.
 * me() is also used by AuthMiddleware on every request to load the current user.
 */
class AuthService
{
    private UserDao $userDao;
    private UserService $userService;
    private TokenService $tokenService;
    private LoginThrottle $loginThrottle;

    /** The parameters exist for the unit tests (mocks); the routes use the defaults. */
    public function __construct(
        ?UserDao $userDao = null,
        ?UserService $userService = null,
        ?TokenService $tokenService = null,
        ?LoginThrottle $loginThrottle = null
    ) {
        $this->userDao = $userDao ?? new UserDao();
        $this->userService = $userService ?? new UserService(null, $this->userDao);
        $this->tokenService = $tokenService ?? new TokenService();
        $this->loginThrottle = $loginThrottle ?? new LoginThrottle();
    }

    /** $ip is the client's IP address, used only for the brute-force limit (LoginThrottle). */
    public function login(array $data, string $ip = ''): array
    {
        $email = isset($data['email']) && is_string($data['email']) ? strtolower(trim($data['email'])) : '';
        $password = isset($data['password']) && is_string($data['password']) ? $data['password'] : '';
        if ($email === '' || $password === '') {
            throw new ApiException('email and password are required', 400);
        }

        // Not an address: same 401, and no counter. This also stops "ána@..." (same account for the database,
        // a new counter for us) and "me:5" (the counter of the profile page)
        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            Logger::error('LOGIN FAILED invalid email');
            throw new ApiException('Invalid email or password', 401);
        }

        // Too many recent failures -> 429 before the password is even checked
        try {
            $this->loginThrottle->check($email, $ip);
        } catch (ApiException $e) {
            Logger::error('LOGIN BLOCKED email=' . $email . ' ip=' . ($ip === '' ? '-' : $ip));
            throw $e;
        }

        $user = $this->userDao->getByEmailForLogin($email);

        // Same answer for "unknown email" and "wrong password": attackers must not learn which emails exist
        // An unknown email still pays for one password_verify, so both cases take the same time
        $hash = $user['password_hash'] ?? '$2y$10$1gv0Rkbn9VuVl/Tpf9mJcOVdH/feCwnAWyep6llztUI8DXCrjZo5C';
        if (!password_verify($password, $hash) || $user === null) {
            $this->loginThrottle->recordFailure($email, $ip);
            Logger::error('LOGIN FAILED email=' . $email);
            throw new ApiException('Invalid email or password', 401);
        }

        $this->loginThrottle->clear($email);
        unset($user['password_hash']);
        Logger::info('LOGIN user=' . $user['user_id'] . ' role=' . $user['role']);
        return ['user' => $user, 'token' => $this->tokenFor($user)];
    }

    /** The user of a decoded token; 401 when the account is gone or the password changed since the login. */
    public function userForToken(array $tokenUser): array
    {
        $user = $this->me((int) $tokenUser['user_id']);
        $stamp = (string) $this->userDao->getPasswordStamp((int) $tokenUser['user_id']);
        if (!hash_equals($stamp, (string) ($tokenUser['password_stamp'] ?? ''))) {
            throw new ApiException('Your password was changed. Please log in again.', 401);
        }
        return $user;
    }

    private function tokenFor(array $user): string
    {
        return $this->tokenService->create($user, (string) $this->userDao->getPasswordStamp((int) $user['user_id']));
    }

    /** The logged-in user's own account. */
    public function me(int $userId): array
    {
        $user = $this->userDao->getById($userId);
        if ($user === null) {
            // The token is valid, but the account was deleted in the meantime
            throw new ApiException('Your account no longer exists', 401);
        }
        return $user;
    }

    /**
     * Users may change their own name, email and password, but never their role.
     * A new password or a new email needs the current password. Returns a fresh token, because the old one
     * still contains the old name and email.
     */
    public function updateMe(int $userId, array $data): array
    {
        $current = $this->me($userId);
        $changes = array_intersect_key($data, array_flip(['full_name', 'email', 'password']));
        $newEmail = isset($changes['email']) && is_string($changes['email'])
            && strtolower(trim($changes['email'])) !== strtolower($current['email']);

        if (array_key_exists('password', $changes)) {
            $this->checkConfirmation($data);
        }
        // Both can take over the account, so a stolen token alone is not enough
        if ($newEmail || array_key_exists('password', $changes)) {
            $currentPassword = $this->checkCurrentPassword($current, $data);
            // The temporary password must really be replaced
            if (array_key_exists('password', $changes) && $changes['password'] === $currentPassword) {
                throw new ApiException('Validation failed', 400, ['password' => 'the new password must be different from the current one']);
            }
        }

        $user = $this->userService->update($userId, $changes);
        if (array_key_exists('password', $changes)) {
            // A chosen password ends the "must change your temporary password" state
            $this->userDao->update($userId, ['must_change_password' => 0]);
            $user = $this->me($userId);
        }
        return ['user' => $user, 'token' => $this->tokenFor($user)];
    }

    /** Returns the current password if it is correct. 5 wrong tries in 15 minutes -> 429, like the login. */
    private function checkCurrentPassword(array $user, array $data): string
    {
        $key = 'me:' . $user['user_id']; // its own counter: guessing here does not lock the login
        $this->loginThrottle->check($key, '');
        $password = isset($data['current_password']) && is_string($data['current_password']) ? $data['current_password'] : '';
        $stored = $this->userDao->getByEmailForLogin($user['email']);
        if ($stored === null || !password_verify($password, $stored['password_hash'])) {
            $this->loginThrottle->recordFailure($key, '');
            Logger::error('WRONG CURRENT PASSWORD user=' . $user['user_id']);
            throw new ApiException('Validation failed', 400, ['current_password' => 'current password is not correct']);
        }
        $this->loginThrottle->clear($key);
        return $password;
    }

    /** confirm_password is optional for API clients, but must match when it is sent. */
    private function checkConfirmation(array $data): void
    {
        if (array_key_exists('confirm_password', $data) && $data['confirm_password'] !== ($data['password'] ?? null)) {
            throw new ApiException('Validation failed', 400, ['confirm_password' => 'Passwords do not match']);
        }
    }
}
