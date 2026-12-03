#!/usr/bin/env php
<?php

use Illuminate\Contracts\Console\Kernel;

require __DIR__.'/../vendor/autoload.php';

$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$config = config('database.connections.mysql');

if (! is_array($config)) {
    fwrite(STDERR, "MySQL configuration is not available.\n");
    exit(1);
}

$database = (string) $config['database'].'_test';
$host = (string) $config['host'];
$port = (string) $config['port'];
$username = (string) $config['username'];
$password = (string) $config['password'];

$pdo = new PDO(
    "mysql:host={$host};port={$port};charset=utf8mb4",
    $username,
    $password,
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
);

$pdo->exec("CREATE DATABASE IF NOT EXISTS `{$database}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");

putenv('DB_CONNECTION=mysql');
putenv("DB_DATABASE={$database}");
putenv("DB_HOST={$host}");
putenv("DB_PORT={$port}");
putenv("DB_USERNAME={$username}");
putenv("DB_PASSWORD={$password}");

$command = escapeshellarg(PHP_BINARY).' artisan test tests/Integration/ConcurrencySafetyTest.php --fail-on-skipped';
passthru($command, $exitCode);

exit($exitCode);
