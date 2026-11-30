<?php
declare(strict_types=1);

require_once __DIR__ . '/../src/Http.php';
require_once __DIR__ . '/../src/Config.php';
require_once __DIR__ . '/../src/Database.php';
require_once __DIR__ . '/../src/SupplierService.php';

use Supplier\ApiException;
use Supplier\Config;
use Supplier\Database;
use Supplier\SupplierService;

function checkSame(mixed $expected, mixed $actual, string $message): void
{
    if ($expected !== $actual) {
        throw new RuntimeException(
            "{$message}: expected " . var_export($expected, true) . ', got ' . var_export($actual, true)
        );
    }
}

function expectApiStatus(callable $operation, int $status, string $message): void
{
    try {
        $operation();
    } catch (ApiException $exception) {
        checkSame($status, $exception->status, $message);
        return;
    }
    throw new RuntimeException("{$message}: expected ApiException {$status}");
}

Config::load(__DIR__ . '/../.env');
$testDatabase = getenv('TEST_DB_NAME') ?: 'db_supplier_test';
if (preg_match('/^[A-Za-z0-9_]+_test$/i', $testDatabase) !== 1) {
    throw new RuntimeException('TEST_DB_NAME must end with _test');
}

$host = getenv('DB_HOST') ?: '127.0.0.1';
$port = getenv('DB_PORT') ?: '3306';
$charset = getenv('DB_CHARSET') ?: 'utf8mb4';
$user = getenv('DB_USER') ?: 'root';
$password = getenv('DB_PASSWORD') ?: '';
$server = new PDO(
    "mysql:host={$host};port={$port};charset={$charset}",
    $user,
    $password,
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
);
$server->exec(
    "CREATE DATABASE IF NOT EXISTS `{$testDatabase}`
     CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
);
putenv('DB_NAME=' . $testDatabase);
$db = Database::connection();

foreach (['outbox_events', 'processed_events', 'purchase_order_items', 'purchase_orders', 'supplier_products', 'suppliers'] as $table) {
    $db->exec("DROP TABLE IF EXISTS {$table}");
}
$schema = file_get_contents(__DIR__ . '/../database/schema.sql');
if ($schema === false) {
    throw new RuntimeException('Unable to read supplier schema');
}
$schema = preg_replace(
    '/\ACREATE DATABASE IF NOT EXISTS db_supplier\s+CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;\s*USE db_supplier;\s*/',
    '',
    $schema
);
if ($schema === null) {
    throw new RuntimeException('Unable to prepare supplier test schema');
}
foreach (array_filter(array_map('trim', explode(';', $schema))) as $statement) {
    $db->exec($statement);
}

$service = new SupplierService($db);
$supplierA = '11111111-1111-4111-8111-111111111111';
$supplierB = '22222222-2222-4222-8222-222222222222';
$warehouse = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';
$db->prepare(
    'INSERT INTO suppliers (id, code, name) VALUES (?, ?, ?), (?, ?, ?)'
)->execute([$supplierA, 'TEST-A', 'Supplier A', $supplierB, 'TEST-B', 'Supplier B']);
$db->prepare(
    'INSERT INTO supplier_products (id, supplier_id, commodity_id, price, lead_time_days)
     VALUES (?, ?, ?, ?, ?)'
)->execute(['bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb', $supplierA, 'SKU-1', '12.50', 3]);

$requestEvent = [
    'event_id' => 'supplier-test-event-1',
    'event_type' => 'po.requested',
    'payload' => [
        'purchase_request_id' => 'supplier-test-request-1',
        'supplier_id' => 'TEST-A',
        'items' => [['warehouse_id' => $warehouse, 'product_id' => 'SKU-1', 'quantity' => 2]],
    ],
];
$created = $service->consume($requestEvent);
checkSame(false, $created['duplicate'], 'First request event should create a PO');
$poId = $created['purchase_order']['id'];
$order = $service->getPurchaseOrder($poId, 'OWNER', null);
checkSame('25.00', (string) $order['total'], 'PO total should use the catalog price snapshot');
checkSame('12.50', (string) $order['items'][0]['unit_price'], 'PO line should snapshot unit price');
checkSame($warehouse, $order['items'][0]['warehouse_id'], 'PO line should retain warehouse scope');

$duplicate = $service->consume($requestEvent);
checkSame(true, $duplicate['duplicate'], 'Duplicate event ID should be acknowledged');
$differentEvent = $requestEvent;
$differentEvent['event_id'] = 'supplier-test-event-duplicate-request';
expectApiStatus(
    static fn() => $service->consume($differentEvent),
    409,
    'A second event for the same purchase request must conflict'
);
$db->prepare(
    'INSERT INTO suppliers (id, code, name) VALUES (?, ?, ?)'
)->execute(['cccccccc-cccc-4ccc-8ccc-cccccccccccc', 'TEST-C', 'Supplier C']);
expectApiStatus(
    static fn() => $service->getPurchaseOrder($poId, 'SUPPLIER_ADMIN', 'TEST-C'),
    404,
    'Supplier admin must not read another supplier PO'
);
expectApiStatus(
    static fn() => $service->transitionPurchaseOrder($poId, 'SHIPPED', 'SUPPLIER_ADMIN', 'TEST-A'),
    409,
    'Illegal CREATED to SHIPPED transition must fail'
);

$service->transitionPurchaseOrder($poId, 'CONFIRMED', 'SUPPLIER_ADMIN', 'TEST-A');
$service->transitionPurchaseOrder($poId, 'SHIPPED', 'SUPPLIER_ADMIN', 'TEST-A');
$delivered = $service->transitionPurchaseOrder($poId, 'DELIVERED', 'SUPPLIER_ADMIN', 'TEST-A');
checkSame('DELIVERED', $delivered['status'], 'Legal PO lifecycle should reach DELIVERED');

$cancelEvent = [
    'event_id' => 'supplier-test-event-cancel',
    'event_type' => 'po.requested',
    'payload' => [
        'purchase_request_id' => 'supplier-test-request-cancel',
        'supplier_id' => 'TEST-A',
        'items' => [['warehouse_id' => $warehouse, 'product_id' => 'SKU-1', 'quantity' => 1]],
    ],
];
$cancelledPo = $service->consume($cancelEvent)['purchase_order']['id'];
$cancelled = $service->transitionPurchaseOrder(
    $cancelledPo,
    'CANCELLED',
    'SUPPLIER_ADMIN',
    'TEST-A'
);
checkSame('CANCELLED', $cancelled['status'], 'CREATED PO should be cancellable');
expectApiStatus(
    static fn() => $service->transitionPurchaseOrder($cancelledPo, 'CONFIRMED', 'SUPPLIER_ADMIN', 'TEST-A'),
    409,
    'Cancelled PO must not transition to CONFIRMED'
);
$confirmedRequest = $service->consume([
    'event_id' => 'supplier-test-event-confirmed',
    'event_type' => 'po.requested',
    'payload' => [
        'purchase_request_id' => 'supplier-test-request-confirmed',
        'supplier_id' => 'TEST-A',
        'items' => [['warehouse_id' => $warehouse, 'product_id' => 'SKU-1', 'quantity' => 1]],
    ],
]);
$confirmedPo = $confirmedRequest['purchase_order']['id'];
$service->transitionPurchaseOrder($confirmedPo, 'CONFIRMED', 'SUPPLIER_ADMIN', 'TEST-A');
expectApiStatus(
    static fn() => $service->transitionPurchaseOrder($confirmedPo, 'CANCELLED', 'SUPPLIER_ADMIN', 'TEST-A'),
    409,
    'A confirmed PO must not be cancellable'
);
$cancelOutbox = $db->prepare(
    "SELECT payload FROM outbox_events WHERE event_type = 'po.cancelled'"
);
$cancelOutbox->execute();
$cancelPayload = json_decode((string) $cancelOutbox->fetchColumn(), true, 512, JSON_THROW_ON_ERROR);
checkSame($cancelledPo, $cancelPayload['po_id'], 'Cancellation event should identify its PO');
checkSame(
    'supplier-test-request-cancel',
    $cancelPayload['purchase_request_id'],
    'Cancellation event should identify its warehouse request'
);

$db->exec('DELETE FROM purchase_order_items');
$db->exec('DELETE FROM purchase_orders');
$db->exec('DELETE FROM supplier_products');
$db->exec('DELETE FROM suppliers');
$db->exec('DELETE FROM processed_events');
$db->exec('DELETE FROM outbox_events');

fwrite(STDOUT, "Supplier integration checks passed\n");
