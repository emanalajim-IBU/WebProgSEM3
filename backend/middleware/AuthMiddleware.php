<?php

require_once __DIR__ . '/../rest/services/ApiException.php';
require_once __DIR__ . '/../rest/services/TokenService.php';
require_once __DIR__ . '/../rest/services/AuthService.php';

/**
 * AUTHENTICATION middleware: "who are you?"
 *
 * Registered once on the protected route group in index.php.
 * FlightPHP calls before() BEFORE the route function runs.
 *  - no token, invalid token or expired token -> 401 (ApiException, answered by ErrorMiddleware)
 *  - valid token, but the account was deleted -> 401
 *  - valid token -> the CURRENT user from the database is stored in Flight::get('user')
 *    (user_id, full_name, email, role, home_building_id, must_change_password) for routes and services
 *  - must_change_password = 1 -> 403 on every route except GET and PUT/PATCH /auth/me
 *
 * Why load the user from the database? The token is valid for 1 hour. If only the token
 * were trusted, a demoted admin would keep admin rights, and a deleted user could still
 * work, until the token expires. One small query per request makes changes take effect at once.
 */
class AuthMiddleware
{
    public function before(array $params): void
    {
        $token = $this->readToken();
        if ($token === null) {
            throw new ApiException('Missing authentication token', 401);
        }
        $tokenUser = (new TokenService())->decode($token);

        // 401 for a deleted account, and for a token from before a password change
        $user = (new AuthService())->userForToken($tokenUser);
        Flight::set('user', $user);

        // A temporary password must be replaced first: until then only the own account is reachable
        if ((int) ($user['must_change_password'] ?? 0) === 1 && !$this->isOwnAccountRoute()) {
            throw new ApiException('You must change your temporary password first', 403);
        }
    }

    /** GET and PUT/PATCH /auth/me: reading the own account and changing the password. */
    private function isOwnAccountRoute(): bool
    {
        $request = Flight::request();
        return str_ends_with(parse_url($request->url, PHP_URL_PATH) ?: '', '/auth/me')
            && in_array($request->method, ['GET', 'PUT', 'PATCH'], true);
    }

    /** Header format:  Authorization: Bearer <token> */
    private function readToken(): ?string
    {
        $header = Flight::request()->getHeader('Authorization');
        if ($header === '') {
            // Some Apache setups only pass the header in this variable (see .htaccess)
            $header = $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
        }
        if (preg_match('/^Bearer\s+(\S+)$/i', $header, $matches) === 1) {
            return $matches[1];
        }
        return null;
    }
}
