<?php
declare(strict_types=1);

function box_db_driver(): string
{
    return strtolower(getenv('BOX_DB_DRIVER') ?: 'sqlite');
}

function box_db(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }

    $driver = box_db_driver();
    if ($driver === 'sqlite') {
        $path = getenv('BOX_DB_PATH') ?: (__DIR__ . '/../database/box-dev.sqlite');
        $dir = dirname($path);
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }
        $pdo = new PDO('sqlite:' . $path);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $pdo->exec('PRAGMA foreign_keys = ON');
        $pdo->exec('PRAGMA busy_timeout = 5000');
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

function box_for_update(): string
{
    return box_db_driver() === 'sqlite' ? '' : ' FOR UPDATE';
}

function box_is_unique_violation(PDOException $e): bool
{
    $code = (string) $e->getCode();
    if (in_array($code, ['23000', '23505'], true)) {
        return true;
    }
    $msg = strtolower($e->getMessage());
    return str_contains($msg, 'unique constraint') || str_contains($msg, 'duplicate key');
}

function box_slugify(string $texto): string
{
    $texto = mb_strtolower(trim($texto), 'UTF-8');
    $ascii = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $texto);
    $base = $ascii !== false ? $ascii : $texto;
    $slug = preg_replace('/[^a-z0-9]+/', '-', $base) ?: '';
    $slug = trim($slug, '-');
    return substr($slug !== '' ? $slug : 'empresa', 0, 60);
}
