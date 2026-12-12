<?php

require_once __DIR__ . '/RouteHelper.php';
require_once __DIR__ . '/../services/AuthService.php';

class AuthRoutes
{
    /** Public routes: no token needed (registered OUTSIDE the protected group in index.php). */
    public static function registerPublic(): void
    {
        // After a successful login the user is known: Flight::set('user') lets the
        // request log line show "user=.. role=.." instead of "user=- role=-"
        Flight::route('POST /auth/login', function () {
            $result = (new AuthService())->login(RouteHelper::readJsonBody(), Flight::request()->ip);
            Flight::set('user', $result['user']);
            Flight::json($result);
        });
    }

    /** Own account: registered INSIDE the protected group, so AuthMiddleware has set Flight::get('user'). */
    public static function registerProtected(): void
    {
        Flight::route('GET /auth/me', function () {
            Flight::json((new AuthService())->me(Flight::get('user')['user_id']));
        });

        Flight::route('PUT|PATCH /auth/me', function () {
            Flight::json((new AuthService())->updateMe(Flight::get('user')['user_id'], RouteHelper::readJsonBody()));
        });
    }
}
