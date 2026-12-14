<?php

require_once __DIR__ . '/ApiException.php';
require_once __DIR__ . '/AppConfig.php';
require_once __DIR__ . '/Logger.php';

use Firebase\JWT\ExpiredException;
use Firebase\JWT\JWT;
use Firebase\JWT\Key;

/**
 * Creates and checks JSON Web Tokens (HS256, firebase/php-jwt).
 *
 * A token has three parts: header.payload.signature
 * The payload is only Base64 encoded, so anybody can READ it: it never contains a password.
 * The signature is made with jwtSecret, so only this server can CREATE a valid token,
 * and changing one character of the payload makes the signature invalid.
 */
class TokenService
{
    private const ALGORITHM = 'HS256';
    private const MIN_SECRET_LENGTH = 32;

    private string $secret;
    private int $lifetimeSeconds;

    /** Both values come from config.php unless a test passes its own. */
    public function __construct(?string $secret = null, ?int $lifetimeSeconds = null)
    {
        $this->secret = $secret ?? (string) AppConfig::get('jwtSecret', '');
        $this->lifetimeSeconds = $lifetimeSeconds ?? (int) AppConfig::get('jwtExpiration', 3600);
    }

    /** $user is a row from UserDao (without password_hash). */
    public function create(array $user, string $passwordStamp = ''): string
    {
        $this->checkSecret();
        $now = time();
        $payload = [
            'user' => [
                'user_id'   => (int) $user['user_id'],
                'full_name' => $user['full_name'],
                'email'     => $user['email'],
                'role'      => $user['role'],
            ],
            'pw'  => $passwordStamp,
            'iat' => $now,                            // issued at
            'exp' => $now + $this->lifetimeSeconds,   // without "exp" a token would be valid forever
        ];
        return JWT::encode($payload, $this->secret, self::ALGORITHM);
    }

    /** Returns the user stored in the token, or throws ApiException 401. */
    public function decode(string $token): array
    {
        $this->checkSecret();
        try {
            $decoded = JWT::decode($token, new Key($this->secret, self::ALGORITHM));
        } catch (ExpiredException $e) {
            throw new ApiException('Your session has expired. Please log in again.', 401);
        } catch (Throwable $e) {
            // Wrong signature, broken format, wrong algorithm...
            throw new ApiException('Invalid authentication token', 401);
        }

        $user = isset($decoded->user) ? (array) $decoded->user : [];
        if (!isset($user['user_id'], $user['role'])) {
            throw new ApiException('Invalid authentication token', 401);
        }
        $user['user_id'] = (int) $user['user_id'];
        $user['password_stamp'] = (string) ($decoded->pw ?? '');
        return $user;
    }

    private function checkSecret(): void
    {
        if (strlen($this->secret) < self::MIN_SECRET_LENGTH) {
            Logger::error('JWT: jwtSecret in backend/config/config.php is missing or shorter than 32 characters');
            throw new ApiException('Authentication is not configured on the server', 500);
        }
    }
}
