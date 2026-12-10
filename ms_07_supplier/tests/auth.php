<?php
declare(strict_types=1);

require_once __DIR__ . '/../src/Http.php';

use Supplier\ApiException;
use Supplier\Http;

function assertSameValue(mixed $expected, mixed $actual, string $message): void
{
    if ($expected !== $actual) {
        throw new RuntimeException(
            "{$message}: expected " . var_export($expected, true) . ', got ' . var_export($actual, true)
        );
    }
}

function expectForbidden(callable $operation, string $message): void
{
    try {
        $operation();
    } catch (ApiException $exception) {
        assertSameValue(403, $exception->status, $message);
        return;
    }

    throw new RuntimeException("{$message}: expected ApiException 403");
}

$environmentKeys = [
    'TRUST_GATEWAY_HEADERS',
    'OWNER_TOKEN',
    'SUPPLIER_ADMIN_TOKEN',
    'SUPPLIER_ADMIN_ID',
    'EVENT_CONSUMER_TOKEN',
];
$originalEnvironment = [];
foreach ($environmentKeys as $key) {
    $originalEnvironment[$key] = getenv($key);
}
$originalServer = $_SERVER;

try {
    putenv('TRUST_GATEWAY_HEADERS=false');
    putenv('OWNER_TOKEN=owner-test-token');
    putenv('SUPPLIER_ADMIN_TOKEN=supplier-test-token');
    putenv('SUPPLIER_ADMIN_ID=supplier-a');
    putenv('EVENT_CONSUMER_TOKEN=event-test-token');

    $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer owner-test-token';
    assertSameValue(
        ['role' => 'OWNER', 'supplier_id' => null],
        Http::requireRole(['OWNER']),
        'Owner token should authorize the owner role'
    );

    $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer wrong-token';
    expectForbidden(
        static fn() => Http::requireRole(['OWNER']),
        'Invalid bearer token should be rejected'
    );

    $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer supplier-test-token';
    $_SERVER['HTTP_X_SUPPLIER_ID'] = 'supplier-a';
    assertSameValue(
        ['role' => 'SUPPLIER_ADMIN', 'supplier_id' => 'supplier-a'],
        Http::requireRole(['SUPPLIER_ADMIN']),
        'Supplier admin token should authorize its bound supplier'
    );

    $_SERVER['HTTP_X_SUPPLIER_ID'] = 'supplier-b';
    expectForbidden(
        static fn() => Http::requireRole(['SUPPLIER_ADMIN']),
        'Supplier admin token should not authorize another supplier'
    );

    $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer event-test-token';
    Http::requireInternalToken();
    $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer wrong-token';
    expectForbidden(
        static fn() => Http::requireInternalToken(),
        'Invalid internal token should be rejected'
    );

    putenv('TRUST_GATEWAY_HEADERS=true');
    unset($_SERVER['HTTP_AUTHORIZATION']);
    $_SERVER['HTTP_X_ROLE'] = 'WAREHOUSE_MANAGER';
    unset($_SERVER['HTTP_X_SUPPLIER_ID']);
    assertSameValue(
        ['role' => 'WAREHOUSE_MANAGER', 'supplier_id' => null],
        Http::requireRole(['WAREHOUSE_MANAGER']),
        'Trusted gateway role should be accepted when explicitly enabled'
    );

    $_SERVER['HTTP_X_ROLE'] = 'UNKNOWN_ROLE';
    expectForbidden(
        static fn() => Http::requireRole(['WAREHOUSE_MANAGER']),
        'Unlisted gateway role should be rejected'
    );
} finally {
    foreach ($originalEnvironment as $key => $value) {
        if ($value === false) {
            putenv($key);
        } else {
            putenv($key . '=' . $value);
        }
    }
    $_SERVER = $originalServer;
}

fwrite(STDOUT, "Authentication checks passed\n");
