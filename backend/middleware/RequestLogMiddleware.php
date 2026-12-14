<?php

require_once __DIR__ . '/../rest/services/Logger.php';

/**
 * REQUEST LOGGING middleware: writes EVERY request to logs/info.log
 *
 *   [2026-12-01 14:05:12] INFO GET /channels 200 user=2 role=resident 35ms
 *
 * Registered once in index.php with Flight::before('start', ...), so it runs before routing.
 *
 * Why a shutdown function? The status code is only known at the very end, and a request that
 * is rejected (401, 403, error) never reaches an "after" hook. PHP runs shutdown functions
 * for every request, so rejected requests are logged too.
 */
class RequestLogMiddleware
{
    public function before(): void
    {
        $start = microtime(true);

        register_shutdown_function(function () use ($start) {
            $request = Flight::request();
            $user = Flight::get('user');

            Logger::info(sprintf(
                '%s %s %d user=%s role=%s %dms',
                $request->method,
                parse_url($request->url, PHP_URL_PATH),
                http_response_code(),
                $user['user_id'] ?? '-',
                $user['role'] ?? '-',
                round((microtime(true) - $start) * 1000)
            ));
        });
    }
}
