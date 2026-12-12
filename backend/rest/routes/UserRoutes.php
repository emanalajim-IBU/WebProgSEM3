<?php

require_once __DIR__ . '/RouteHelper.php';
require_once __DIR__ . '/../services/UserService.php';

class UserRoutes
{
    public static function register(): void
    {
        // Numbers only (no names or emails): every logged-in user, used by the dashboard
        Flight::route('GET /users/summary', function () {
            Flight::json((new UserService(Flight::get('user')))->summary());
        });

        // The user list contains email addresses: admins (everybody) and managers (the residents and
        // workers of their buildings, UserService checks) may read; admins and managers (residents of their buildings) create, change and delete
        RouteHelper::registerCrud(
            '/users',
            fn () => new UserService(Flight::get('user')),
            [],
            ['list', 'read', 'create', 'update', 'delete']
        );
    }
}
