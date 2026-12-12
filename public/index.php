<?php

require __DIR__ . '/../vendor/autoload.php';

define('APP_ENV', getenv('APP_ENV') ?: 'production');
define('APP_DIR', dirname(__DIR__));

App\Application::fromEnvironment(APP_ENV)->kernel()->run();
