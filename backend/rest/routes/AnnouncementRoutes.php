<?php

require_once __DIR__ . '/RouteHelper.php';
require_once __DIR__ . '/../services/AnnouncementService.php';

class AnnouncementRoutes
{
    public static function register(): void
    {
        // Reading: everybody, all announcements; writing: admins only
        RouteHelper::registerCrud(
            '/announcements',
            fn () => new AnnouncementService(Flight::get('user')),
            ['create', 'update', 'delete']
        );
    }
}
