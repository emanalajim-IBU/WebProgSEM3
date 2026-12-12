<?php

// Loaded by PHPUnit before any test (see phpunit.xml).
require __DIR__ . '/../vendor/autoload.php';

require_once __DIR__ . '/../rest/services/AuthService.php';
require_once __DIR__ . '/../rest/services/TokenService.php';
require_once __DIR__ . '/../rest/services/UserService.php';
require_once __DIR__ . '/../rest/services/ChannelService.php';
require_once __DIR__ . '/../rest/services/MessageService.php';
require_once __DIR__ . '/../rest/services/MaintenanceRequestService.php';
require_once __DIR__ . '/../rest/services/AnnouncementService.php';
require_once __DIR__ . '/../rest/services/BuildingService.php';
require_once __DIR__ . '/unit/TestUsers.php';
require_once __DIR__ . '/unit/ServiceTestCase.php';

// Unit tests must not write into the real backend/logs files
$testLogs = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'bms-test-logs';
if (!is_dir($testLogs)) {
    mkdir($testLogs, 0777, true);
}
Logger::setDirectory($testLogs);

// Failed logins in the unit tests must not count against the real login limit, and must not
// carry over from the last run: a new empty folder per run, removed again at the end
$testThrottle = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'bms-test-throttle-' . uniqid();
mkdir($testThrottle, 0777, true);
LoginThrottle::setDirectory($testThrottle);
register_shutdown_function(function () use ($testThrottle) {
    array_map('unlink', glob($testThrottle . DIRECTORY_SEPARATOR . '*.json') ?: []);
    @rmdir($testThrottle);
});
