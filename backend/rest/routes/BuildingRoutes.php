<?php

require_once __DIR__ . '/RouteHelper.php';
require_once __DIR__ . '/../services/BuildingService.php';

class BuildingRoutes
{
    public static function register(): void
    {
        // Reading: everybody sees the buildings that concern them; writing: admins only
        RouteHelper::registerCrud(
            '/buildings',
            fn () => new BuildingService(Flight::get('user')),
            ['create', 'update', 'delete']
        );

        // The workers of a building: admins and the manager of that building (BuildingService checks)
        $workers = fn () => new BuildingService(Flight::get('user'));
        $management = new RoleMiddleware(['admin', 'manager']);

        Flight::route('GET /buildings/@id:[0-9]+/workers', function ($id) use ($workers) {
            Flight::json($workers()->getWorkers((int) $id));
        })->addMiddleware($management);

        Flight::route('POST /buildings/@id:[0-9]+/workers', function ($id) use ($workers) {
            Flight::json($workers()->addWorker((int) $id, RouteHelper::readJsonBody()), 201);
        })->addMiddleware($management);

        Flight::route('DELETE /buildings/@id:[0-9]+/workers/@userId:[0-9]+', function ($id, $userId) use ($workers) {
            $workers()->removeWorker((int) $id, (int) $userId);
            Flight::json(['message' => 'Deleted successfully']);
        })->addMiddleware($management);
    }
}
