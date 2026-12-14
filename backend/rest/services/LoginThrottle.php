<?php

require_once __DIR__ . '/ApiException.php';

/**
 * Brute-force protection for POST /auth/login.
 *
 * Failed logins are counted per email AND per IP address for 15 minutes:
 *  - 5 failures for one email  -> that email is blocked (stops password guessing for one account)
 *  - 50 failures from one IP   -> that IP is blocked (stops trying many emails from one machine)
 * While blocked, every login answers 429, even with the correct password; the block ends
 * by itself when the oldest failure is older than 15 minutes. A successful login clears the
 * counter of that email.
 *
 * Stored in small JSON files (one per email / IP, file name = sha256 hash) in the system temp
 * folder, so no database table is needed. Losing the files only resets the counters.
 */
class LoginThrottle
{
    public const MAX_FAILURES_PER_EMAIL = 5;
    public const MAX_FAILURES_PER_IP = 50;
    public const WINDOW_SECONDS = 900;

    /** Folder of the counter files; the unit tests point it to their own temporary folder. */
    private static ?string $defaultDirectory = null;

    private string $directory;

    public function __construct(?string $directory = null)
    {
        $this->directory = $directory
            ?? self::$defaultDirectory
            ?? sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'bms-login-throttle';
    }

    public static function setDirectory(string $directory): void
    {
        self::$defaultDirectory = $directory;
    }

    /** 429 when the email or the IP has too many recent failures. */
    public function check(string $email, string $ip): void
    {
        $this->checkKey('email:' . $email, self::MAX_FAILURES_PER_EMAIL);
        if ($ip !== '') {
            $this->checkKey('ip:' . $ip, self::MAX_FAILURES_PER_IP);
        }
    }

    public function recordFailure(string $email, string $ip): void
    {
        $this->addFailure('email:' . $email);
        if ($ip !== '') {
            $this->addFailure('ip:' . $ip);
        }
    }

    /** After a successful login the email starts again from zero (the IP counter stays). */
    public function clear(string $email): void
    {
        $file = $this->fileFor('email:' . $email);
        if (is_file($file)) {
            @unlink($file);
        }
    }

    private function checkKey(string $key, int $max): void
    {
        $failures = $this->recentFailures($key);
        if (count($failures) >= $max) {
            $secondsLeft = min($failures) + self::WINDOW_SECONDS - time();
            $minutes = max(1, (int) ceil($secondsLeft / 60));
            throw new ApiException("Too many failed login attempts. Please try again in $minutes minute(s).", 429);
        }
    }

    private function addFailure(string $key): void
    {
        if (!is_dir($this->directory) && !@mkdir($this->directory, 0777, true) && !is_dir($this->directory)) {
            return;   // without a writable folder the login still works, only without the limit
        }
        $failures = $this->recentFailures($key);
        $failures[] = time();
        @file_put_contents($this->fileFor($key), json_encode($failures), LOCK_EX);
    }

    /** Timestamps of the failures in the last WINDOW_SECONDS. */
    private function recentFailures(string $key): array
    {
        $file = $this->fileFor($key);
        if (!is_file($file)) {
            return [];
        }
        $data = json_decode((string) @file_get_contents($file), true);
        if (!is_array($data)) {
            return [];
        }
        $since = time() - self::WINDOW_SECONDS;
        return array_values(array_filter($data, fn ($time) => is_int($time) && $time > $since));
    }

    /** The email or IP is hashed, so it never appears as a file name. */
    private function fileFor(string $key): string
    {
        return $this->directory . DIRECTORY_SEPARATOR . hash('sha256', $key) . '.json';
    }
}
