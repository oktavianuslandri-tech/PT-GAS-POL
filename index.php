<?php
declare(strict_types=1);

require_once __DIR__ . '/src/Http.php';
require_once __DIR__ . '/src/Config.php';
require_once __DIR__ . '/src/Database.php';
require_once __DIR__ . '/src/SupplierService.php';

use Supplier\ApiException;
use Supplier\Config;
use Supplier\Database;
use Supplier\Http;
use Supplier\SupplierService;

try {
    Config::load(__DIR__ . '/.env');
    $method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
    $path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
    $scriptDirectory = str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? ''));
    $basePath = rtrim($scriptDirectory, '/.');
    if ($basePath !== '' && str_starts_with($path, $basePath . '/')) {
        $path = substr($path, strlen($basePath));
    }
    $path = preg_replace('#^/api/supplier(?=/|$)#', '', $path) ?: '/';
    $path = preg_replace('#^/api(?=/|$)#', '', $path) ?: '/';
    $path = preg_replace('#/index\.php(?=/|$)#', '', $path) ?: '/';
    $path = rtrim($path, '/') ?: '/';
    $body = in_array($method, ['POST', 'PUT', 'PATCH'], true) ? Http::jsonBody() : [];

    $db = Database::connection();
    $service = new SupplierService($db);

    if ($method === 'GET' && $path === '/health') {
        $db->query('SELECT 1');
        Http::json(['status' => 'ok']);
    }

    if ($method === 'POST' && $path === '/events') {
        Http::requireInternalToken();
        $result = $service->consume($body);
        Http::json($result, $result['duplicate'] ? 200 : 202);
    }

    if ($path === '/suppliers') {
        Http::requireRole(['OWNER']);
        if ($method === 'GET') {
            Http::json($service->listSuppliers());
        }
        if ($method === 'POST') {
            Http::json($service->createSupplier($body), 201);
        }
    }

    if (preg_match('#^/suppliers/([^/]+)$#', $path, $matches)) {
        Http::requireRole(['OWNER']);
        $id = rawurldecode($matches[1]);
        if ($method === 'GET') {
            Http::json($service->getSupplier($id));
        }
        if ($method === 'PUT' || $method === 'PATCH') {
            Http::json($service->updateSupplier($id, $body));
        }
        if ($method === 'DELETE') {
            $service->deleteSupplier($id);
            Http::json(['deleted' => true]);
        }
    }

    if ($path === '/supplier-products') {
        if ($method === 'GET') {
            $context = Http::requireRole(['OWNER', 'SUPPLIER_ADMIN', 'WAREHOUSE_MANAGER']);
            Http::json($service->listSupplierProducts(
                $_GET,
                $context['role'],
                $context['supplier_id']
            ));
        }
        if ($method === 'POST') {
            $context = Http::requireRole(['OWNER', 'SUPPLIER_ADMIN']);
            Http::json($service->createSupplierProduct(
                $body,
                $context['role'],
                $context['supplier_id']
            ), 201);
        }
    }

    if (preg_match('#^/supplier-products/([^/]+)$#', $path, $matches)) {
        $context = Http::requireRole(['OWNER', 'SUPPLIER_ADMIN']);
        $id = rawurldecode($matches[1]);
        if ($method === 'GET') {
            Http::json($service->getSupplierProduct($id, $context['role'], $context['supplier_id']));
        }
        if ($method === 'PUT' || $method === 'PATCH') {
            Http::json($service->updateSupplierProduct(
                $id,
                $body,
                $context['role'],
                $context['supplier_id']
            ));
        }
        if ($method === 'DELETE') {
            $service->deleteSupplierProduct($id, $context['role'], $context['supplier_id']);
            Http::json(['deleted' => true]);
        }
    }

    if ($method === 'GET' && $path === '/purchase-orders') {
        $context = Http::requireRole(['SUPPLIER_ADMIN', 'WAREHOUSE_MANAGER', 'OWNER']);
        Http::json($service->listPurchaseOrders($_GET, $context['role'], $context['supplier_id']));
    }

    if (preg_match('#^/purchase-orders/([^/]+)$#', $path, $matches) && $method === 'GET') {
        $context = Http::requireRole(['SUPPLIER_ADMIN', 'WAREHOUSE_MANAGER', 'OWNER']);
        Http::json($service->getPurchaseOrder(
            rawurldecode($matches[1]),
            $context['role'],
            $context['supplier_id']
        ));
    }

    if (preg_match('#^/purchase-orders/([^/]+)/(confirm|ship|deliver|cancel)$#', $path, $matches)) {
        $action = $matches[2];
        $allowedRoles = $action === 'cancel'
            ? ['SUPPLIER_ADMIN', 'WAREHOUSE_MANAGER']
            : ['SUPPLIER_ADMIN'];
        $context = Http::requireRole($allowedRoles);
        $requiredMethod = $action === 'ship' || $action === 'deliver' ? 'PATCH' : 'POST';
        if ($method === $requiredMethod) {
            $status = [
                'confirm' => 'CONFIRMED',
                'ship' => 'SHIPPED',
                'deliver' => 'DELIVERED',
                'cancel' => 'CANCELLED',
            ][$action];
            Http::json($service->transitionPurchaseOrder(
                rawurldecode($matches[1]),
                $status,
                $context['role'],
                $context['supplier_id']
            ));
        }
    }

    Http::json(['error' => 'Not found'], 404);
} catch (ApiException $exception) {
    Http::json(['error' => $exception->getMessage()], $exception->status);
} catch (Throwable $exception) {
    error_log((string) $exception);
    Http::json(['error' => 'Internal server error'], 500);
}
