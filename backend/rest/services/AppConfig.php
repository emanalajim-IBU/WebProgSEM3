<?php

/**
 * Reads settings from backend/config/config.php (not committed).
 * The file is loaded once per request; a missing file or key returns the default.
 */
class AppConfig
{
    private static ?array $values = null;

    public static function get(string $key, $default = null)
    {
        if (self::$values === null) {
            $path = __DIR__ . '/../../config/config.php';
            $loaded = file_exists($path) ? require $path : [];
            self::$values = is_array($loaded) ? $loaded : [];
        }
        return self::$values[$key] ?? $default;
    }
}
