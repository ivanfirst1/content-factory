<?php
declare(strict_types=1);

/**
 * Copy this file to config.php and fill in the values.
 * Keep config.php outside the public web root whenever possible.
 */
return [
    'app' => [
        'env' => 'production',
        'base_url' => 'https://factory.ivanfirst.ru',
        'session_name' => 'IFCFSESSID',
        'setup_key' => 'REPLACE_WITH_A_LONG_RANDOM_ONE_TIME_KEY',
    ],
    'database' => [
        'host' => 'localhost',
        'name' => 'YOUR_DATABASE_NAME',
        'user' => 'YOUR_DATABASE_USER',
        'password' => 'YOUR_DATABASE_PASSWORD',
        'charset' => 'utf8mb4',
    ],
    'github' => [
        'token' => 'YOUR_GITHUB_FINE_GRAINED_TOKEN',
        'repository' => 'ivanfirst1/content-factory',
        'workflow' => 'generate-horoscope-video.yml',
        'ref' => 'main',
    ],
];
