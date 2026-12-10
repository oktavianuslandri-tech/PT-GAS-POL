<?php
declare(strict_types=1);

namespace Supplier;

use PDO;
use PDOException;
use Throwable;

final class SupplierService
{
    public function __construct(private readonly PDO $db)
    {
    }

    public function listSuppliers(): array
    {
        return $this->db->query(
            'SELECT id, code, name, contact, address, is_active, created_at, updated_at
             FROM suppliers ORDER BY name, code'
        )->fetchAll();
    }

    public function getSupplier(string $id): array
    {
        $statement = $this->db->prepare(
            'SELECT id, code, name, contact, address, is_active, created_at, updated_at
             FROM suppliers WHERE id = ?'
        );
        $statement->execute([$id]);
        $supplier = $statement->fetch();
        if (!$supplier) {
            throw new ApiException(404, 'Supplier not found');
        }
        return $supplier;
    }

    public function createSupplier(array $input): array
    {
        $this->rejectUnknownFields($input, ['code', 'name', 'contact', 'address', 'is_active']);
        $code = $this->requiredString($input, 'code', 64);
        $name = $this->requiredString($input, 'name', 150);
        $contact = $this->nullableString($input, 'contact', 255);
        $address = $this->nullableString($input, 'address', 65535);
        $active = $this->boolean($input['is_active'] ?? true, 'is_active');
        $id = $this->uuid();

        try {
            $statement = $this->db->prepare(
                'INSERT INTO suppliers (id, code, name, contact, address, is_active)
                 VALUES (?, ?, ?, ?, ?, ?)'
            );
            $statement->execute([$id, $code, $name, $contact, $address, $active ? 1 : 0]);
        } catch (PDOException $exception) {
            if ($this->isDuplicateKey($exception)) {
                throw new ApiException(409, 'Supplier code already exists');
            }
            throw $exception;
        }

        return $this->getSupplier($id);
    }

    public function updateSupplier(string $id, array $input): array
    {
        $this->rejectUnknownFields($input, ['code', 'name', 'contact', 'address', 'is_active']);
        if ($input === []) {
            throw new ApiException(422, 'At least one supplier field is required');
        }
        $this->getSupplier($id);
        $fields = [];
        $values = [];
        foreach (['code', 'name', 'contact', 'address', 'is_active'] as $field) {
            if (!array_key_exists($field, $input)) {
                continue;
            }
            $value = match ($field) {
                'code' => $this->requiredString($input, $field, 64),
                'name' => $this->requiredString($input, $field, 150),
                'contact' => $this->nullableString($input, $field, 255),
                'address' => $this->nullableString($input, $field, 65535),
                'is_active' => $this->boolean($input[$field], $field) ? 1 : 0,
            };
            $fields[] = "{$field} = ?";
            $values[] = $value;
        }
        $values[] = $id;

        try {
            $statement = $this->db->prepare('UPDATE suppliers SET ' . implode(', ', $fields) . ' WHERE id = ?');
            $statement->execute($values);
        } catch (PDOException $exception) {
            if ($this->isDuplicateKey($exception)) {
                throw new ApiException(409, 'Supplier code already exists');
            }
            throw $exception;
        }
        return $this->getSupplier($id);
    }

    public function deleteSupplier(string $id): void
    {
        $statement = $this->db->prepare('DELETE FROM suppliers WHERE id = ?');
        try {
            $statement->execute([$id]);
        } catch (PDOException $exception) {
            if ($this->isForeignKeyViolation($exception)) {
                throw new ApiException(409, 'Supplier has purchase orders and cannot be deleted');
            }
            throw $exception;
        }
        if ($statement->rowCount() !== 1) {
            throw new ApiException(404, 'Supplier not found');
        }
    }

    public function listSupplierProducts(array $filters, string $role, ?string $supplierId): array
    {
        $commodityId = $filters['commodity_id'] ?? null;
        if ($commodityId !== null && (!is_string($commodityId) || trim($commodityId) === '')) {
            throw new ApiException(422, 'commodity_id must be a non-empty string');
        }
        if ($role === 'WAREHOUSE_MANAGER' && $commodityId === null) {
            throw new ApiException(422, 'commodity_id is required');
        }

        $sql = 'SELECT sp.id, sp.supplier_id, s.code AS supplier_code, s.name AS supplier_name,
                       sp.commodity_id, sp.price, sp.lead_time_days, sp.created_at, sp.updated_at
                FROM supplier_products sp
                JOIN suppliers s ON s.id = sp.supplier_id
                WHERE 1 = 1';
        $values = [];
        if ($role === 'SUPPLIER_ADMIN') {
            $sql .= ' AND sp.supplier_id = ?';
            $values[] = $this->ownedSupplierId($supplierId);
        } elseif (isset($filters['supplier_id'])) {
            if (!is_string($filters['supplier_id']) || trim($filters['supplier_id']) === '') {
                throw new ApiException(422, 'supplier_id must be a non-empty string');
            }
            $sql .= ' AND sp.supplier_id = ?';
            $values[] = $this->supplierByReference(trim($filters['supplier_id']))['id'];
        }
        if ($role === 'WAREHOUSE_MANAGER') {
            $sql .= ' AND s.is_active = 1';
        }
        if ($commodityId !== null) {
            $sql .= ' AND sp.commodity_id = ?';
            $values[] = trim($commodityId);
        }
        $sql .= ' ORDER BY sp.commodity_id, sp.price, s.name';
        $statement = $this->db->prepare($sql);
        $statement->execute($values);
        return $statement->fetchAll();
    }

    public function createSupplierProduct(array $input, string $role, ?string $supplierId): array
    {
        $this->rejectUnknownFields($input, ['supplier_id', 'commodity_id', 'price', 'lead_time_days']);
        $supplierRef = $input['supplier_id'] ?? $supplierId;
        if (!is_string($supplierRef) || trim($supplierRef) === '') {
            throw new ApiException(422, 'supplier_id is required');
        }
        $supplier = $this->supplierByReference(trim($supplierRef), true);
        $this->assertSupplierOwnership($role, $supplierId, $supplier['id']);
        $commodityId = $this->requiredString($input, 'commodity_id', 128);
        $price = $this->price($input['price'] ?? null);
        $leadTime = $this->nonNegativeInteger($input['lead_time_days'] ?? null, 'lead_time_days');
        $id = $this->uuid();

        try {
            $statement = $this->db->prepare(
                'INSERT INTO supplier_products (id, supplier_id, commodity_id, price, lead_time_days)
                 VALUES (?, ?, ?, ?, ?)'
            );
            $statement->execute([$id, $supplier['id'], $commodityId, $price, $leadTime]);
        } catch (PDOException $exception) {
            if ($this->isDuplicateKey($exception)) {
                throw new ApiException(409, 'This commodity already exists in the supplier catalog');
            }
            throw $exception;
        }
        return $this->getSupplierProduct($id, $role, $supplierId);
    }

    public function getSupplierProduct(string $id, string $role, ?string $supplierId): array
    {
        $statement = $this->db->prepare(
            'SELECT sp.id, sp.supplier_id, s.code AS supplier_code, s.name AS supplier_name,
                    sp.commodity_id, sp.price, sp.lead_time_days, sp.created_at, sp.updated_at
             FROM supplier_products sp JOIN suppliers s ON s.id = sp.supplier_id
             WHERE sp.id = ?'
        );
        $statement->execute([$id]);
        $product = $statement->fetch();
        if (!$product) {
            throw new ApiException(404, 'Supplier product not found');
        }
        $this->assertSupplierOwnership($role, $supplierId, $product['supplier_id']);
        return $product;
    }

    public function updateSupplierProduct(string $id, array $input, string $role, ?string $supplierId): array
    {
        $this->rejectUnknownFields($input, ['commodity_id', 'price', 'lead_time_days']);
        if ($input === []) {
            throw new ApiException(422, 'At least one supplier product field is required');
        }
        $this->getSupplierProduct($id, $role, $supplierId);
        $fields = [];
        $values = [];
        if (array_key_exists('commodity_id', $input)) {
            $fields[] = 'commodity_id = ?';
            $values[] = $this->requiredString($input, 'commodity_id', 128);
        }
        if (array_key_exists('price', $input)) {
            $fields[] = 'price = ?';
            $values[] = $this->price($input['price']);
        }
        if (array_key_exists('lead_time_days', $input)) {
            $fields[] = 'lead_time_days = ?';
            $values[] = $this->nonNegativeInteger($input['lead_time_days'], 'lead_time_days');
        }
        $values[] = $id;

        try {
            $statement = $this->db->prepare(
                'UPDATE supplier_products SET ' . implode(', ', $fields) . ' WHERE id = ?'
            );
            $statement->execute($values);
        } catch (PDOException $exception) {
            if ($this->isDuplicateKey($exception)) {
                throw new ApiException(409, 'This commodity already exists in the supplier catalog');
            }
            throw $exception;
        }
        return $this->getSupplierProduct($id, $role, $supplierId);
    }

    public function deleteSupplierProduct(string $id, string $role, ?string $supplierId): void
    {
        $this->getSupplierProduct($id, $role, $supplierId);
        $this->db->prepare('DELETE FROM supplier_products WHERE id = ?')->execute([$id]);
    }

    public function listPurchaseOrders(array $filters, string $role, ?string $supplierId): array
    {
        $sql = 'SELECT id, po_number, supplier_id, warehouse_id, purchase_request_id, status, total,
                       created_at, updated_at FROM purchase_orders WHERE 1 = 1';
        $values = [];
        if ($role === 'SUPPLIER_ADMIN') {
            $sql .= ' AND supplier_id = ?';
            $values[] = $this->ownedSupplierId($supplierId);
        } elseif (isset($filters['supplier_id'])) {
            if (!is_string($filters['supplier_id']) || trim($filters['supplier_id']) === '') {
                throw new ApiException(422, 'supplier_id must be a non-empty string');
            }
            $sql .= ' AND supplier_id = ?';
            $values[] = $this->supplierByReference(trim($filters['supplier_id']))['id'];
        }
        if (isset($filters['status'])) {
            $status = strtoupper((string) $filters['status']);
            if (!in_array($status, ['CREATED', 'CONFIRMED', 'SHIPPED', 'DELIVERED', 'CANCELLED'], true)) {
                throw new ApiException(422, 'Invalid purchase order status filter');
            }
            $sql .= ' AND status = ?';
            $values[] = $status;
        }
        if (isset($filters['purchase_request_id'])) {
            if (!is_string($filters['purchase_request_id']) || trim($filters['purchase_request_id']) === '') {
                throw new ApiException(422, 'purchase_request_id must be a non-empty string');
            }
            $sql .= ' AND purchase_request_id = ?';
            $values[] = trim($filters['purchase_request_id']);
        }
        $sql .= ' ORDER BY created_at DESC, id DESC LIMIT 100';
        $statement = $this->db->prepare($sql);
        $statement->execute($values);
        return $statement->fetchAll();
    }

    public function getPurchaseOrder(string $id, string $role, ?string $supplierId): array
    {
        $order = $this->findPurchaseOrder($id);
        if ($role === 'SUPPLIER_ADMIN') {
            $this->assertSupplierOwnership($role, $supplierId, $order['supplier_id']);
        }
        $items = $this->db->prepare(
            'SELECT id, commodity_id, warehouse_id, quantity, unit_price
             FROM purchase_order_items WHERE purchase_order_id = ? ORDER BY commodity_id, id'
        );
        $items->execute([$id]);
        $order['items'] = $items->fetchAll();
        return $order;
    }

    public function transitionPurchaseOrder(
        string $id,
        string $nextStatus,
        string $role,
        ?string $supplierId
    ): array {
        $transitions = [
            'CONFIRMED' => ['CREATED'],
            'SHIPPED' => ['CONFIRMED'],
            'DELIVERED' => ['SHIPPED'],
            'CANCELLED' => ['CREATED'],
        ];
        $this->db->beginTransaction();
        try {
            $statement = $this->db->prepare(
                'SELECT id, po_number, supplier_id, warehouse_id, purchase_request_id, status, total,
                        created_at, updated_at
                 FROM purchase_orders WHERE id = ? FOR UPDATE'
            );
            $statement->execute([$id]);
            $order = $statement->fetch();
            if (!$order) {
                throw new ApiException(404, 'Purchase order not found');
            }
            if ($role === 'SUPPLIER_ADMIN') {
                $this->assertSupplierOwnership($role, $supplierId, $order['supplier_id']);
            }
            if (!in_array($order['status'], $transitions[$nextStatus] ?? [], true)) {
                throw new ApiException(
                    409,
                    "Invalid purchase order transition {$order['status']} -> {$nextStatus}"
                );
            }

            $update = $this->db->prepare(
                'UPDATE purchase_orders SET status = ? WHERE id = ? AND status = ?'
            );
            $update->execute([$nextStatus, $id, $order['status']]);
            if ($update->rowCount() !== 1) {
                throw new ApiException(409, 'Purchase order status changed concurrently');
            }
            $order['status'] = $nextStatus;
            $this->addOutbox('po.' . strtolower($nextStatus), $this->eventPayload($order));
            $this->db->commit();
        } catch (Throwable $exception) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $exception;
        }
        return $this->getPurchaseOrder($id, $role, $supplierId);
    }

    public function consume(array $event): array
    {
        $eventId = $event['event_id'] ?? null;
        $eventType = $event['event_type'] ?? null;
        $payload = $event['payload'] ?? null;
        if (!is_string($eventId) || trim($eventId) === '' || strlen($eventId) > 128
            || $eventType !== 'po.requested' || !is_array($payload) || array_is_list($payload)) {
            throw new ApiException(422, 'A valid po.requested event_id and object payload are required');
        }

        $this->db->beginTransaction();
        try {
            try {
                $processed = $this->db->prepare(
                    'INSERT INTO processed_events (event_id, event_type) VALUES (?, ?)'
                );
                $processed->execute([trim($eventId), $eventType]);
            } catch (PDOException $exception) {
                if ($this->isDuplicateKey($exception)) {
                    $this->db->rollBack();
                    return ['duplicate' => true, 'event_id' => trim($eventId)];
                }
                throw $exception;
            }

            $orderId = $this->createPurchaseOrderFromRequest($payload);
            $this->db->commit();
            return ['duplicate' => false, 'event_id' => trim($eventId), 'purchase_order' => $this->findPurchaseOrder($orderId)];
        } catch (Throwable $exception) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            if ($exception instanceof PDOException && $this->isDuplicateKey($exception)) {
                throw new ApiException(409, 'Purchase request already has a purchase order');
            }
            throw $exception;
        }
    }

    private function createPurchaseOrderFromRequest(array $payload): string
    {
        if (!$this->db->inTransaction()) {
            throw new ApiException(409, 'Purchase order creation requires an active transaction');
        }
        $requestId = $this->requiredString($payload, 'purchase_request_id', 128);
        $supplierRef = $this->requiredString($payload, 'supplier_id', 64);
        $supplier = $this->supplierByReference($supplierRef, true);
        if (!isset($payload['items']) || !is_array($payload['items']) || !array_is_list($payload['items'])
            || $payload['items'] === []) {
            throw new ApiException(422, 'Event items must be a non-empty array');
        }
        $defaultWarehouse = $payload['warehouse_id'] ?? null;
        if ($defaultWarehouse !== null) {
            $defaultWarehouse = $this->warehouseId($defaultWarehouse);
        }

        $items = [];
        $seen = [];
        foreach ($payload['items'] as $item) {
            if (!is_array($item) || array_is_list($item)) {
                throw new ApiException(422, 'Each event item must be an object');
            }
            $commodityId = $item['commodity_id'] ?? $item['product_id'] ?? null;
            if (!is_string($commodityId) || trim($commodityId) === '' || strlen(trim($commodityId)) > 128) {
                throw new ApiException(422, 'Each event item needs a commodity_id or product_id');
            }
            $quantity = $item['quantity'] ?? null;
            if (!is_int($quantity) || $quantity < 1 || $quantity > 2147483647) {
                throw new ApiException(422, 'Each event item needs a positive integer quantity');
            }
            $warehouseId = $item['warehouse_id'] ?? $defaultWarehouse;
            if ($warehouseId !== null) {
                $warehouseId = $this->warehouseId($warehouseId);
            }
            $commodityId = trim($commodityId);
            $key = $commodityId . "\0" . ($warehouseId ?? '');
            if (isset($seen[$key])) {
                throw new ApiException(422, 'Duplicate commodity and warehouse items are not allowed');
            }
            $seen[$key] = true;
            $items[] = [
                'commodity_id' => $commodityId,
                'warehouse_id' => $warehouseId,
                'quantity' => $quantity,
            ];
        }
        usort($items, static fn(array $left, array $right): int =>
            [$left['commodity_id'], $left['warehouse_id'] ?? ''] <=> [$right['commodity_id'], $right['warehouse_id'] ?? '']
        );

        $warehouseIds = array_values(array_unique(array_map(
            static fn(array $item): string => $item['warehouse_id'] ?? '',
            $items
        )));
        $headerWarehouseId = count($warehouseIds) === 1 && $warehouseIds[0] !== '' ? $warehouseIds[0] : null;

        $orderId = $this->uuid();
        $poNumber = 'PO-' . gmdate('Ymd') . '-' . strtoupper(substr(str_replace('-', '', $orderId), 0, 8));
        $insertOrder = $this->db->prepare(
            'INSERT INTO purchase_orders
             (id, po_number, supplier_id, warehouse_id, purchase_request_id, status, total)
             VALUES (?, ?, ?, ?, ?, ?, 0)'
        );
        $insertOrder->execute([$orderId, $poNumber, $supplier['id'], $headerWarehouseId, $requestId, 'CREATED']);

        $commodityIds = array_values(array_unique(array_column($items, 'commodity_id')));
        $placeholders = implode(', ', array_fill(0, count($commodityIds), '?'));
        $offersStatement = $this->db->prepare(
            "SELECT commodity_id, price FROM supplier_products
             WHERE supplier_id = ? AND commodity_id IN ({$placeholders})"
        );
        $offersStatement->execute(array_merge([$supplier['id']], $commodityIds));
        $offers = [];
        foreach ($offersStatement->fetchAll() as $offer) {
            $offers[$offer['commodity_id']] = $offer['price'];
        }

        $itemPlaceholders = [];
        $itemParameters = [];
        foreach ($items as $item) {
            if (!isset($offers[$item['commodity_id']])) {
                throw new ApiException(422, 'Supplier has no catalog price for commodity ' . $item['commodity_id']);
            }
            $itemPlaceholders[] = '(?, ?, ?, ?, ?, ?)';
            array_push(
                $itemParameters,
                $this->uuid(),
                $orderId,
                $item['commodity_id'],
                $item['warehouse_id'],
                $item['quantity'],
                $offers[$item['commodity_id']]
            );
        }
        $insertItems = $this->db->prepare(
            'INSERT INTO purchase_order_items
             (id, purchase_order_id, commodity_id, warehouse_id, quantity, unit_price)
             VALUES ' . implode(', ', $itemPlaceholders)
        );
        $insertItems->execute($itemParameters);

        $totalQuery = $this->db->prepare(
            'SELECT COALESCE(SUM(quantity * unit_price), 0)
             FROM purchase_order_items WHERE purchase_order_id = ?'
        );
        $totalQuery->execute([$orderId]);
        $total = (string) $totalQuery->fetchColumn();
        $totalDigits = preg_replace('/\D/', '', $total);
        $maximumTotal = '99999999999999';
        if ($totalDigits === null || strlen($totalDigits) > strlen($maximumTotal)
            || (strlen($totalDigits) === strlen($maximumTotal) && strcmp($totalDigits, $maximumTotal) > 0)) {
            throw new ApiException(422, 'Purchase order total exceeds the supported maximum');
        }
        $this->db->prepare('UPDATE purchase_orders SET total = ? WHERE id = ?')
            ->execute([$total, $orderId]);
        return $orderId;
    }

    private function eventPayload(array $order): array
    {
        $items = $this->db->prepare(
            'SELECT commodity_id, warehouse_id, quantity, unit_price
             FROM purchase_order_items WHERE purchase_order_id = ? ORDER BY commodity_id, id'
        );
        $items->execute([$order['id']]);
        return [
            'po_id' => $order['id'],
            'po_number' => $order['po_number'],
            'purchase_request_id' => $order['purchase_request_id'],
            'supplier_id' => $order['supplier_id'],
            'warehouse_id' => $order['warehouse_id'],
            'status' => $order['status'],
            'items' => $items->fetchAll(),
        ];
    }

    private function findPurchaseOrder(string $id): array
    {
        $statement = $this->db->prepare(
            'SELECT id, po_number, supplier_id, warehouse_id, purchase_request_id, status, total,
                    created_at, updated_at
             FROM purchase_orders WHERE id = ?'
        );
        $statement->execute([$id]);
        $order = $statement->fetch();
        if (!$order) {
            throw new ApiException(404, 'Purchase order not found');
        }
        return $order;
    }

    private function supplierByReference(string $reference, bool $requireActive = false): array
    {
        $statement = $this->db->prepare(
            'SELECT id, code, is_active FROM suppliers WHERE id = ? LIMIT 1'
        );
        $statement->execute([$reference]);
        $supplier = $statement->fetch();
        if (!$supplier) {
            $statement = $this->db->prepare(
                'SELECT id, code, is_active FROM suppliers WHERE code = ? LIMIT 1'
            );
            $statement->execute([$reference]);
            $supplier = $statement->fetch();
        }
        if (!$supplier) {
            throw new ApiException(404, 'Supplier not found');
        }
        if ($requireActive && !(bool) $supplier['is_active']) {
            throw new ApiException(409, 'Supplier is inactive');
        }
        return $supplier;
    }

    private function ownedSupplierId(?string $supplierId): string
    {
        if ($supplierId === null || $supplierId === '') {
            throw new ApiException(403, 'Supplier scope is required');
        }
        return $this->supplierByReference($supplierId)['id'];
    }

    private function assertSupplierOwnership(string $role, ?string $supplierId, string $recordSupplierId): void
    {
        if ($role !== 'SUPPLIER_ADMIN') {
            return;
        }
        if ($supplierId === null || $supplierId === '') {
            throw new ApiException(403, 'Supplier scope is required');
        }
        $owned = $this->supplierByReference($supplierId)['id'];
        if (!hash_equals($owned, $recordSupplierId)) {
            throw new ApiException(404, 'Resource not found');
        }
    }

    private function addOutbox(string $type, array $payload): void
    {
        $statement = $this->db->prepare(
            'INSERT INTO outbox_events (id, event_type, payload) VALUES (?, ?, ?)'
        );
        $statement->execute([
            $this->uuid(),
            $type,
            json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
        ]);
    }

    private function requiredString(array $input, string $key, int $maxLength): string
    {
        $value = $input[$key] ?? null;
        if (!is_string($value) || trim($value) === '' || strlen(trim($value)) > $maxLength) {
            throw new ApiException(422, "{$key} must be a non-empty string of at most {$maxLength} characters");
        }
        return trim($value);
    }

    private function nullableString(array $input, string $key, int $maxLength): ?string
    {
        $value = $input[$key] ?? null;
        if ($value === null) {
            return null;
        }
        if (!is_string($value) || strlen($value) > $maxLength) {
            throw new ApiException(422, "{$key} must be a string of at most {$maxLength} characters or null");
        }
        return trim($value);
    }

    private function boolean(mixed $value, string $field): bool
    {
        if (!is_bool($value) && !in_array($value, [0, 1, '0', '1'], true)) {
            throw new ApiException(422, "{$field} must be a boolean");
        }
        return filter_var($value, FILTER_VALIDATE_BOOLEAN);
    }

    private function price(mixed $value): string
    {
        if (!is_string($value) && !is_int($value) && !is_float($value)) {
            throw new ApiException(422, 'price must be a non-negative decimal with at most two places');
        }
        $price = (string) $value;
        if (preg_match('/^(?:0|[1-9]\d{0,11})(?:\.\d{1,2})?$/', $price) !== 1) {
            throw new ApiException(422, 'price must be a non-negative decimal with at most two places');
        }
        [$whole, $fraction] = array_pad(explode('.', $price, 2), 2, '');
        return $whole . '.' . str_pad($fraction, 2, '0');
    }

    private function warehouseId(mixed $value): string
    {
        if (!is_string($value) || trim($value) === '' || strlen(trim($value)) > 36) {
            throw new ApiException(422, 'warehouse_id must be a non-empty string of at most 36 characters');
        }
        return trim($value);
    }

    private function nonNegativeInteger(mixed $value, string $field): int
    {
        if ((!is_int($value) && !(is_string($value) && preg_match('/^\d+$/', $value) === 1))
            || (int) $value < 0 || (int) $value > 2147483647) {
            throw new ApiException(422, "{$field} must be a non-negative integer");
        }
        return (int) $value;
    }

    private function rejectUnknownFields(array $input, array $allowed): void
    {
        $unknown = array_diff(array_keys($input), $allowed);
        if ($unknown !== []) {
            throw new ApiException(422, 'Unknown field: ' . (string) reset($unknown));
        }
    }

    private function isDuplicateKey(PDOException $exception): bool
    {
        return ($exception->errorInfo[0] ?? null) === '23000'
            && (int) ($exception->errorInfo[1] ?? 0) === 1062;
    }

    private function isForeignKeyViolation(PDOException $exception): bool
    {
        return ($exception->errorInfo[0] ?? null) === '23000'
            && (int) ($exception->errorInfo[1] ?? 0) === 1451;
    }

    private function uuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr(ord($bytes[6]) & 0x0f | 0x40);
        $bytes[8] = chr(ord($bytes[8]) & 0x3f | 0x80);
        $hex = bin2hex($bytes);
        return substr($hex, 0, 8) . '-' . substr($hex, 8, 4) . '-' . substr($hex, 12, 4) . '-'
            . substr($hex, 16, 4) . '-' . substr($hex, 20);
    }
}
