<?php

require_once __DIR__ . '/RouteHelper.php';
require_once __DIR__ . '/../services/ChannelService.php';

class ChannelRoutes
{
    public static function register(): void
    {
        // Reading: everybody, but ChannelService only returns the channels the user may read;
        // writing: admins only
        RouteHelper::registerCrud(
            '/channels',
            fn () => new ChannelService(Flight::get('user')),
            ['create', 'update', 'delete']
        );
    }
}
