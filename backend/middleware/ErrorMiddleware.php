<?php

require_once __DIR__ . '/../rest/services/ApiException.php';
require_once __DIR__ . '/../rest/services/Logger.php';

/**
 * ERROR HANDLING middleware: turns every exception into a JSON answer {"error": "..."}.
 *
 * Registered once in index.php:  Flight::map('error', [new ErrorMiddleware(), 'handle'])
 *  - ApiException (thrown on purpose by services/middleware) -> its status and message
 *  - PDOException 23000 (duplicate value, missing parent row) -> 400
 *  - anything else -> 500 with a generic message
 *  - 401, 403 and 5xx are written to logs/error.log, with the full details only there:
 *    the client never sees stack traces, SQL or file paths
 */
class ErrorMiddleware
{
    public function handle(Throwable $e): void
    {
        if ($e instanceof ApiException) {
            $status = $e->getStatus();
            $body = ['error' => $e->getMessage()];
            if (!empty($e->getDetails())) {
                $body['details'] = $e->getDetails();
            }
            if ($status === 401 || $status === 403 || $status >= 500) {
                $this->log($status, $e->getMessage());
            }
            $this->send($status, $body);
            return;
        }

        $details = get_class($e) . ': ' . $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')';

        // Integrity constraint (duplicate value, missing parent row) is a client error
        if ($e instanceof PDOException && (string) $e->getCode() === '23000') {
            $this->log(400, $details);
            $this->send(400, ['error' => 'The request conflicts with existing data']);
            return;
        }

        $this->log(500, $details);
        $this->send(500, ['error' => 'Internal server error']);
    }

    public function notFound(): void
    {
        $this->send(404, ['error' => 'Route not found']);
    }

    private function log(int $status, string $message): void
    {
        $request = Flight::request();
        $user = Flight::get('user');
        Logger::error(sprintf(
            '%s %s %d user=%s role=%s %s',
            $request->method,
            parse_url($request->url, PHP_URL_PATH),
            $status,
            $user['user_id'] ?? '-',
            $user['role'] ?? '-',
            $message
        ));
    }

    /**
     * Flight::json() only fills the response object; inside the error handler nothing sends it
     * afterwards, so the response is sent here explicitly.
     */
    private function send(int $status, array $body): void
    {
        Flight::response()
            ->clearBody()
            ->status($status)
            ->header('Content-Type', 'application/json; charset=utf-8')
            ->write(json_encode($body))
            ->send();
    }
}
