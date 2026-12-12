<?php

if (!defined('APP_DIR')) {
    define('APP_DIR', __DIR__);
}

if (!defined('APP_ENV')) {
    define('APP_ENV', getenv('APP_ENV') ?: 'production');
}

$parametersFile = __DIR__ . '/config/parameters.' . APP_ENV . '.php';
if (!is_file($parametersFile)) {
    // Printed even when display_errors is off (shared hosting CLIs)
    fwrite(STDERR, 'Missing ' . $parametersFile . ' (APP_ENV=' . APP_ENV . '). On a server, create it from config/parameters.production.php.dist.' . PHP_EOL);
    exit(1);
}
$config = require $parametersFile;
$db = $config['db'] ?? [];

if (empty($db['name'])) {
    fwrite(STDERR, 'No database name in config/parameters.' . APP_ENV . '.php.' . PHP_EOL);
    exit(1);
}

return [
    'paths' => [
        'migrations' => '%%PHINX_CONFIG_DIR%%/db/migrations',
    ],
    'environments' => [
        'default_migration_table' => 'notifications_phinxlog',
        'default_environment' => 'main',
        'main' => [
            'adapter' => 'mysql',
            'host' => $db['host'] ?? 'localhost',
            'port' => (int) ($db['port'] ?? 3306),
            'name' => $db['name'],
            'user' => $db['username'] ?? '',
            'pass' => $db['password'] ?? '',
            'charset' => 'utf8mb4',
            'collation' => 'utf8mb4_unicode_ci',
            'unix_socket' => $db['unix_socket'] ?? null,
        ],
    ],
    'version_order' => 'creation',
];
