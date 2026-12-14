<?php

/**
 * Writes lines to backend/logs/info.log and backend/logs/error.log
 *
 *   [2026-12-01 14:05:12] INFO GET /channels 200 user=2 role=resident 35ms
 *   [2026-12-01 14:05:13] ERROR POST /auth/login 401 user=- role=- Invalid email or password
 *
 * Never log passwords or tokens.
 */
class Logger
{
    /** Folder of the log files; the tests point it to a temporary folder. */
    private static string $directory = __DIR__ . '/../../logs';

    public static function setDirectory(string $directory): void
    {
        self::$directory = $directory;
    }

    public static function info(string $message): void
    {
        self::write('info.log', 'INFO', $message);
    }

    public static function error(string $message): void
    {
        self::write('error.log', 'ERROR', $message);
    }

    private static function write(string $file, string $level, string $message): void
    {
        if (!is_dir(self::$directory)) {
            return;
        }
        // One line per entry, so a message cannot fake extra log lines
        $message = mb_substr(str_replace(["\r", "\n"], ' ', $message), 0, 1000);
        $line = '[' . date('Y-m-d H:i:s') . '] ' . $level . ' ' . $message . PHP_EOL;
        // "@": a full disk or a missing permission must never break the request itself
        @file_put_contents(self::$directory . '/' . $file, $line, FILE_APPEND | LOCK_EX);
    }
}
