<?php

// Used by phinx.php only: the tests build their parameters in
// tests/TestCase.php (SQLite in memory).

return [
    'db' => [
        'host' => getenv('DB_HOST') ?: 'localhost',
        'port' => getenv('DB_PORT') ?: 3306,
        'username' => getenv('DB_USERNAME') ?: '',
        'password' => getenv('DB_PASSWORD') ?: '',
        'name' => getenv('DB_NAME') ?: 'notifications_test',
    ],
    'debug' => true,
];
