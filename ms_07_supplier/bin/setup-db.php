<?php
declare(strict_types=1);

// Creates the SQLite database and loads sample data. Use --fresh to start over.

require_once __DIR__ . '/../src/Config.php';
require_once __DIR__ . '/../src/Database.php';

use Supplier\Config;
use Supplier\Database;

Config::load(__DIR__ . '/../.env');
$path = Database::path();
if (in_array('--fresh', $argv, true)) {
    foreach ([$path, $path . '-wal', $path . '-shm'] as $file) {
        if (is_file($file)) {
            unlink($file);
        }
    }
}

$isNew = !is_file($path);
$db = Database::connection();
$db->exec((string) file_get_contents(__DIR__ . '/../database/schema.sql'));
if ($isNew) {
    $db->exec((string) file_get_contents(__DIR__ . '/../database/seed.sql'));
}
fwrite(STDOUT, ($isNew ? 'Created and seeded ' : 'Schema checked for ') . $path . PHP_EOL);
