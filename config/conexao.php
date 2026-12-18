<?php
declare(strict_types=1);

function box_db(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }

    $driver = strtolower(getenv('BOX_DB_DRIVER') ?: 'sqlite');
    if ($driver === 'sqlite') {
        $path = getenv('BOX_DB_PATH') ?: (__DIR__ . '/../database/box-dev.sqlite');
        $pdo = new PDO('sqlite:' . $path);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $pdo->exec('PRAGMA foreign_keys = ON');
        return $pdo;
    }

    if ($driver === 'pgsql') {
        $dsn = getenv('BOX_DB_DSN') ?: '';
        if ($dsn === '') {
            $host = getenv('BOX_DB_HOST') ?: '127.0.0.1';
            $port = getenv('BOX_DB_PORT') ?: '5432';
            $name = getenv('BOX_DB_NAME') ?: 'standard_box';
            $timeout = max(1, (int) (getenv('BOX_DB_CONNECT_TIMEOUT') ?: 10));
            $dsn = "pgsql:host={$host};port={$port};dbname={$name};sslmode=require;connect_timeout={$timeout}";
        }
        $pdo = new PDO($dsn, getenv('BOX_DB_USER') ?: '', getenv('BOX_DB_PASS') ?: '', [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ]);
        return $pdo;
    }

    $host = getenv('BOX_DB_HOST') ?: '127.0.0.1';
    $port = getenv('BOX_DB_PORT') ?: '3306';
    $name = getenv('BOX_DB_NAME') ?: 'standard_box';
    $user = getenv('BOX_DB_USER') ?: 'root';
    $pass = getenv('BOX_DB_PASS') ?: '';

    $dsn = "mysql:host={$host};port={$port};dbname={$name};charset=utf8mb4";
    $pdo = new PDO($dsn, $user, $pass, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
    ]);

    return $pdo;
}
