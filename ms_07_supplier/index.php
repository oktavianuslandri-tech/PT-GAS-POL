<?php
declare(strict_types=1);

use Supplier\Config;
use Supplier\Database;
use Supplier\Http;

require_once __DIR__ . '/src/Config.php';
require_once __DIR__ . '/src/Database.php';
require_once __DIR__ . '/src/Http.php';

require_once __DIR__ . '/src/SupplierService.php';
require_once __DIR__ . '/src/SupplierProductService.php';
require_once __DIR__ . '/src/PurchaseOrderService.php';
require_once __DIR__ . '/src/EventService.php';

Config::load();

try {
    $db = Database::connect();

    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    $path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);

    if ($method === 'GET' && $path === '/health') {
        Http::json([
            'service' => 'MS-07 Supplier',
            'status' => 'ok',
            'database' => 'connected'
        ]);

        exit;
    }

    if ($method === 'GET' && $path === '/suppliers') {
        $supplierService = new \Supplier\SupplierService($db);

        Http::json([
            'data' => $supplierService->getAll()
        ]);

        exit;

    }

    if ($method === 'POST' && $path === '/suppliers') {
        $data = Http::readJson();

        $supplierService = new \Supplier\SupplierService($db);

        $id = $supplierService->create($data);

        Http::json([
            'message' => 'Supplier berhasil ditambahkan.',
            'id' => $id
        ], 201);

        exit;
    }

    if ($method === 'GET' && preg_match('#^/suppliers/([a-f0-9-]+)$#', $path, $matches)) {
        $supplierService = new \Supplier\SupplierService($db);

        $supplier = $supplierService->getById($matches[1]);

        if ($supplier === null) {
            Http::json([
                'error' => 'Supplier tidak ditemukan.'
            ], 404);

            exit;
        }

        Http::json([
            'data' => $supplier
        ]);

        exit;
    }


    if ($method === 'PUT' && preg_match('#^/suppliers/([a-f0-9-]+)$#', $path, $matches)) {
        $data = Http::readJson();

        $supplierService = new \Supplier\SupplierService($db);

        $updated = $supplierService->update($matches[1], $data);

        if (!$updated) {
            Http::json([
                'error' => 'Supplier tidak ditemukan atau tidak ada perubahan.'
            ], 404);

            exit;
        }

        Http::json([
            'message' => 'Supplier berhasil diperbarui.'
        ]);

        exit;
    }

    if ($method === 'DELETE' && preg_match('#^/suppliers/([a-f0-9-]+)$#', $path, $matches)) {
        $supplierService = new \Supplier\SupplierService($db);

        $deleted = $supplierService->delete($matches[1]);

        if (!$deleted) {
            Http::json([
                'error' => 'Supplier tidak ditemukan.'
            ], 404);

            exit;
        }

        Http::json([
            'message' => 'Supplier berhasil dihapus.'
        ]);

        exit;
    }

    if ($method === 'GET' && $path === '/supplier-products') {
        $supplierProductService = new \Supplier\SupplierProductService($db);

        $commodityId = $_GET['commodity_id'] ?? null;

        Http::json([
            'data' => $supplierProductService->getAll($commodityId)
        ]);

        exit;
    }

    if ($method === 'POST' && $path === '/supplier-products') {
        $data = Http::readJson();

        $supplierProductService = new \Supplier\SupplierProductService($db);

        $id = $supplierProductService->create($data);

        Http::json([
            'message' => 'Supplier product berhasil ditambahkan.',
            'id' => $id
        ], 201);

        exit;
    }

    if ($method === 'PUT' && preg_match('#^/supplier-products/([a-f0-9-]+)$#', $path, $matches)) {
        $data = Http::readJson();

        $supplierProductService = new \Supplier\SupplierProductService($db);

        $updated = $supplierProductService->update($matches[1], $data);

        if (!$updated) {
            Http::json([
                'error' => 'Supplier product tidak ditemukan atau tidak ada perubahan.'
            ], 404);
            exit;
        }

        Http::json([
            'message' => 'Supplier product berhasil diperbarui.'
        ]);

        exit;
    }

    if ($method === 'DELETE' && preg_match('#^/supplier-products/([a-f0-9-]+)$#', $path, $matches)) {
        $supplierProductService = new \Supplier\SupplierProductService($db);

        $deleted = $supplierProductService->delete($matches[1]);

        if (!$deleted) {
            Http::json([
                'error' => 'Supplier product tidak ditemukan.'
            ], 404);
            exit;
        }

        Http::json([
            'message' => 'Supplier product berhasil dihapus.'
        ]);

        exit;
    }

    if ($method === 'GET' && $path === '/purchase-orders') {
        $purchaseOrderService = new \Supplier\PurchaseOrderService($db);

        Http::json([
            'data' => $purchaseOrderService->getAll()
        ]);

        exit;
    }

    if ($method === 'GET' && preg_match('#^/purchase-orders/([a-f0-9-]+)$#', $path, $matches)) {
        $purchaseOrderService = new \Supplier\PurchaseOrderService($db);

        $purchaseOrder = $purchaseOrderService->getById($matches[1]);

        if ($purchaseOrder === null) {
            Http::json([
                'error' => 'Purchase Order tidak ditemukan.'
            ], 404);

            exit;
        }

        Http::json([
            'data' => $purchaseOrder
        ]);

        exit;
    }

    if ($method === 'POST' && preg_match('#^/purchase-orders/([a-f0-9-]+)/confirm$#', $path, $matches)) {
        $purchaseOrderService = new \Supplier\PurchaseOrderService($db);

        $purchaseOrderService->confirm($matches[1]);

        Http::json([
            'message' => 'Purchase Order berhasil dikonfirmasi.'
        ]);

        exit;
    }

    if ($method === 'PATCH' && preg_match('#^/purchase-orders/([a-f0-9-]+)/ship$#', $path, $matches)) {
        $purchaseOrderService = new \Supplier\PurchaseOrderService($db);

        $purchaseOrderService->ship($matches[1]);

        Http::json([
            'message' => 'Purchase Order berhasil dikirim.'
        ]);

        exit;
    }

    if ($method === 'PATCH' && preg_match('#^/purchase-orders/([a-f0-9-]+)/deliver$#', $path, $matches)) {
        $purchaseOrderService = new \Supplier\PurchaseOrderService($db);

        $purchaseOrderService->deliver($matches[1]);

        Http::json([
            'message' => 'Purchase Order berhasil diselesaikan.'
        ]);

        exit;
    }


    // Menerima event dari Warehouse.
    if ($method === 'POST' && $path === '/events') {
        Http::requireInternalToken();
        $eventService = new \Supplier\EventService($db);

        $event = Http::readJson();

        $processed = $eventService->processPoRequested($event);

        Http::json([
            'message' => $processed
                ? 'Event po.requested berhasil diproses.'
                : 'Event sudah pernah diproses.',
            'duplicate' => !$processed
        ], $processed ? 202 : 200);

        exit;
    }

    Http::json([
        'error' => 'Endpoint tidak ditemukan.'
    ], 404);

} catch (\Supplier\ApiException $e) {
    Http::json([
        'error' => $e->getMessage()
    ], $e->status);
} catch (Throwable $e) {
    error_log($e->getMessage());

    Http::json([
        'error' => 'Terjadi kesalahan pada layanan Supplier.'
    ], 500);
}
