<?php

require_once __DIR__ . '/../services/ApiException.php';
require_once __DIR__ . '/../../middleware/RoleMiddleware.php';

class RouteHelper
{
    /** Names of the five CRUD actions, used for $adminOnly below. */
    public const ACTIONS = ['list', 'read', 'create', 'update', 'delete'];

    /**
     * Registers the CRUD routes for one entity.
     * $factory creates the service when a request arrives (routes never call DAO classes).
     * It receives nothing; the service gets the logged-in user from Flight::get('user').
     * $adminOnly lists the actions that get ->addMiddleware(new RoleMiddleware(['admin'])).
     * $adminAndManager lists the actions that admins and managers may call (the service then checks
     * which buildings a manager may touch).
     */
    public static function registerCrud(string $path, callable $factory, array $adminOnly = [], array $adminAndManager = []): void
    {
        $routes = [];

        $routes['list'] = Flight::route("GET $path", function () use ($factory) {
            Flight::json($factory()->listFiltered($_GET));
        });

        $routes['read'] = Flight::route("GET $path/@id:[0-9]+", function ($id) use ($factory) {
            Flight::json($factory()->getById((int) $id));
        });

        $routes['create'] = Flight::route("POST $path", function () use ($factory) {
            Flight::json($factory()->create(self::readJsonBody()), 201);
        });

        // PUT and PATCH both change only the fields that are sent
        $routes['update'] = Flight::route("PUT|PATCH $path/@id:[0-9]+", function ($id) use ($factory) {
            Flight::json($factory()->update((int) $id, self::readJsonBody()));
        });

        $routes['delete'] = Flight::route("DELETE $path/@id:[0-9]+", function ($id) use ($factory) {
            $factory()->delete((int) $id);
            Flight::json(['message' => 'Deleted successfully']);
        });

        foreach ($adminOnly as $action) {
            $routes[$action]->addMiddleware(new RoleMiddleware(['admin']));
        }
        foreach ($adminAndManager as $action) {
            $routes[$action]->addMiddleware(new RoleMiddleware(['admin', 'manager']));
        }
    }

    /** Reads the request body as a JSON object (400 if it is missing or invalid). */
    public static function readJsonBody(): array
    {
        $raw = file_get_contents('php://input');
        $data = json_decode($raw === false ? '' : $raw, true);
        if (!is_array($data)) {
            throw new ApiException('Request body must be a valid JSON object', 400);
        }
        return $data;
    }
}
