<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/src/Config.php';

use Supplier\Config;

$projectRoot = dirname(__DIR__);
Config::load($projectRoot . '/.env');

$host = getenv('DB_HOST') ?: '127.0.0.1';
$port = getenv('DB_PORT') ?: '3306';
$charset = getenv('DB_CHARSET') ?: 'utf8mb4';
$user = getenv('DB_USER') ?: 'root';
$password = getenv('DB_PASSWORD') ?: '';

try {
    $server = new PDO(
        "mysql:host={$host};port={$port};charset={$charset}",
        $user,
        $password,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
    );

    $schema = file_get_contents($projectRoot . '/database/schema.sql');
    if ($schema === false) {
        throw new RuntimeException('Unable to read database/schema.sql');
    }

    $server->exec($schema);
    fwrite(STDOUT, "Supplier database schema installed\n");
} catch (Throwable $exception) {
    fwrite(STDERR, 'Database setup failed: ' . $exception->getMessage() . PHP_EOL);
    exit(1);
}
