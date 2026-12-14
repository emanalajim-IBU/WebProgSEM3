<?php

require_once __DIR__ . '/RouteHelper.php';
require_once __DIR__ . '/../services/MaintenanceRequestService.php';

class MaintenanceRequestRoutes
{
    public static function register(): void
    {
        // Residents (and managers with a home building) create requests; MaintenanceRequestService checks the rules
        RouteHelper::registerCrud(
            '/maintenance-requests',
            fn () => new MaintenanceRequestService(Flight::get('user'))
        );
    }
}
