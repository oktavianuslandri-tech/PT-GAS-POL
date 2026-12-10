<?php
declare(strict_types=1);

$projectRoot = dirname(__DIR__);
$example = $projectRoot . DIRECTORY_SEPARATOR . '.env.example';
$target = $projectRoot . DIRECTORY_SEPARATOR . '.env';

if (is_file($target)) {
    fwrite(STDERR, "Refusing to overwrite existing .env\n");
    exit(1);
}

$content = file_get_contents($example);
if ($content === false) {
    fwrite(STDERR, "Unable to read .env.example\n");
    exit(1);
}

$replace = [
    'replace-with-a-long-random-owner-token' => bin2hex(random_bytes(32)),
    'replace-with-a-long-random-supplier-admin-token' => bin2hex(random_bytes(32)),
    'replace-with-the-admin-supplier-uuid' => 'replace-with-a-real-supplier-uuid',
    'replace-with-a-long-random-warehouse-manager-token' => bin2hex(random_bytes(32)),
    'replace-with-a-long-random-event-token' => bin2hex(random_bytes(32)),
];

$content = str_replace(array_keys($replace), array_values($replace), $content);
if (file_put_contents($target, $content) === false) {
    fwrite(STDERR, "Unable to create .env\n");
    exit(1);
}

fwrite(STDOUT, "Created .env. Set SUPPLIER_ADMIN_ID and EVENT_PUBLISH_URL before use.\n");
