<?php
// Copy this file to config.php (same folder) and fill in your own values.
// config.php is excluded from Git. Never commit real secrets.
return [
    'db' => [
        'host'    => 'localhost',
        'name'    => 'building_management',
        'user'    => 'root',
        'pass'    => '',            // XAMPP default: empty password
        'charset' => 'utf8mb4',
    ],


    'jwtSecret'     => 'CHANGE-ME',
    // How long a login token is valid, in seconds (3600 = 1 hour)
    'jwtExpiration' => 3600,

    'weatherCity'      => 'Sarajevo',
    'weatherLatitude'  => 43.8563,
    'weatherLongitude' => 18.4131,
];
