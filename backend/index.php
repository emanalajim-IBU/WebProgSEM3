<?php

/*
 * Entry point of the REST API (FlightPHP).
 *
 *   request -> RequestLogMiddleware -> AuthMiddleware -> (RoleMiddleware) -> route -> service -> DAO -> MySQL
 *   exception anywhere -> ErrorMiddleware -> JSON {"error": "..."} (+ logs/error.log)
 */

// Never show PHP errors in the response; they go to backend/logs/error.log.
// Kept on purpose for debugging: PHP writes its own warnings there in PHP's native format
//   [09-Dec-2026 18:41:07 Europe/Berlin] PHP Warning:  ...
// so error.log can contain these lines next to our own "[2026-12-09 18:41:07] ERROR ..." lines.
ini_set('display_errors', '0');
ini_set('log_errors', '1');
ini_set('error_log', __DIR__ . '/logs/error.log');

require __DIR__ . '/vendor/autoload.php';

require_once __DIR__ . '/rest/services/ApiException.php';

require_once __DIR__ . '/middleware/AuthMiddleware.php';
require_once __DIR__ . '/middleware/RoleMiddleware.php';
require_once __DIR__ . '/middleware/RequestLogMiddleware.php';
require_once __DIR__ . '/middleware/ErrorMiddleware.php';

require_once __DIR__ . '/rest/routes/RouteHelper.php';
require_once __DIR__ . '/rest/routes/AuthRoutes.php';
require_once __DIR__ . '/rest/routes/UserRoutes.php';
require_once __DIR__ . '/rest/routes/BuildingRoutes.php';
require_once __DIR__ . '/rest/routes/ChannelRoutes.php';
require_once __DIR__ . '/rest/routes/MessageRoutes.php';
require_once __DIR__ . '/rest/routes/MaintenanceRequestRoutes.php';
require_once __DIR__ . '/rest/routes/AnnouncementRoutes.php';
require_once __DIR__ . '/rest/routes/WeatherRoutes.php';

// Flight must not print errors itself; ErrorMiddleware answers with JSON.
Flight::set('flight.log_errors', false);

/* ---------- Global middleware ---------- */

// 1. Request logging: every request (also rejected ones) -> logs/info.log
$requestLogger = new RequestLogMiddleware();
Flight::before('start', function () use ($requestLogger) {
    $requestLogger->before();
});

// 2. Error handling: every exception -> JSON response (+ logs/error.log)
$errorHandler = new ErrorMiddleware();
Flight::map('error', [$errorHandler, 'handle']);
Flight::map('notFound', [$errorHandler, 'notFound']);

/* ---------- Public routes (no token needed) ---------- */

Flight::route('GET /', function () {
    Flight::json([
        'name' => 'Building Management System API',
        'documentation' => Flight::request()->base . '/swagger/',
    ]);
});

// OpenAPI document; the server URL is set from the current location so "Try it out" works anywhere
Flight::route('GET /openapi.json', function () {
    $json = file_get_contents(__DIR__ . '/../docs/openapi.json');
    $spec = json_decode($json === false ? '' : $json, true);
    if (!is_array($spec)) {
        throw new ApiException('OpenAPI document is missing or invalid', 500);
    }
    $spec['servers'] = [['url' => Flight::request()->base]];
    Flight::json($spec);
});

AuthRoutes::registerPublic();

/* ---------- Protected routes ----------
 * AuthMiddleware runs before EVERY route in this group: written once, impossible to forget.
 * Admin-only routes additionally get RoleMiddleware (see RouteHelper::registerCrud).
 */
Flight::group('', function () {
    AuthRoutes::registerProtected();
    UserRoutes::register();
    BuildingRoutes::register();
    ChannelRoutes::register();
    MessageRoutes::register();
    MaintenanceRequestRoutes::register();
    AnnouncementRoutes::register();
    WeatherRoutes::register();
}, [new AuthMiddleware()]);

Flight::start();
