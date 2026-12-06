<?php
declare(strict_types=1);

namespace Supplier;

use PDO;

final class PurchaseOrderService
{
    public function __construct(
        private readonly PDO $db
    ) {
    }

    public function getAll(?string $supplierId = null): array
    {
        $sql = '
            SELECT
                id,
                po_number,
                supplier_id,
                warehouse_id,
                purchase_request_id,
                status,
                total,
                created_at
            FROM purchase_orders
        ';

        if ($supplierId !== null) {
            $sql .= ' WHERE supplier_id = :supplier_id';
        }

        $sql .= ' ORDER BY created_at DESC';

        $stmt = $this->db->prepare($sql);

        $stmt->execute(
            $supplierId !== null
            ? ['supplier_id' => $supplierId]
            : []
        );

        return $stmt->fetchAll();
    }

    public function getById(string $id): ?array
    {
        $stmt = $this->db->prepare(
            'SELECT
                id,
                po_number,
                supplier_id,
                warehouse_id,
                purchase_request_id,
                status,
                total,
                created_at
             FROM purchase_orders
             WHERE id = :id'
        );

        $stmt->execute(['id' => $id]);

        $order = $stmt->fetch();

        if (!$order) {
            return null;
        }

        $items = $this->db->prepare(
            'SELECT
                id,
                commodity_id,
                quantity,
                unit_price
             FROM purchase_order_items
             WHERE purchase_order_id = :purchase_order_id'
        );

        $items->execute([
            'purchase_order_id' => $id
        ]);

        $order['items'] = $items->fetchAll();

        return $order;
    }

    public function confirm(string $id): void
    {
        $this->changeStatus(
            $id,
            'CREATED',
            'CONFIRMED',
            'po.confirmed'
        );
    }

    public function ship(string $id): void
    {
        $this->changeStatus(
            $id,
            'CONFIRMED',
            'SHIPPED',
            'po.shipped'
        );
    }

    public function deliver(string $id): void
    {
        $this->changeStatus(
            $id,
            'SHIPPED',
            'DELIVERED',
            'po.delivered'
        );
    }

    public function cancel(string $id): void
    {
        $this->changeStatus(
            $id,
            'CREATED',
            'CANCELLED',
            'po.cancelled'
        );
    }

    private function changeStatus(
        string $id,
        string $expectedStatus,
        string $newStatus,
        string $eventType
    ): void {
        $this->db->beginTransaction();

        try {
            $stmt = $this->db->prepare(
                'SELECT
                    id,
                    po_number,
                    supplier_id,
                    purchase_request_id,
                    status
                FROM purchase_orders
                WHERE id = :id
                FOR UPDATE'
            );

            $stmt->execute(['id' => $id]);
            $order = $stmt->fetch();

            if (!$order) {
                throw new ApiException('Purchase Order tidak ditemukan.', 404);
            }

            if ($order['status'] !== $expectedStatus) {
                throw new ApiException('Perubahan status PO tidak diizinkan.', 409);
            }

            $update = $this->db->prepare(
                'UPDATE purchase_orders
                 SET status = :status
                 WHERE id = :id'
            );

            $update->execute([
                'status' => $newStatus,
                'id' => $id
            ]);

            $payload = json_encode([
                'po_id' => $order['id'],
                'po_number' => $order['po_number'],
                'supplier_id' => $order['supplier_id'],
                'purchase_request_id' => $order['purchase_request_id'],
                'status' => $newStatus
            ], JSON_THROW_ON_ERROR);

            $outbox = $this->db->prepare(
                'INSERT INTO outbox_events
                 (id, aggregate_type, aggregate_id, event_type, payload)
                 VALUES
                 (:id, :aggregate_type, :aggregate_id, :event_type, :payload)'
            );

            $outbox->execute([
                'id' => self::uuid(),
                'aggregate_type' => 'purchase_order',
                'aggregate_id' => $id,
                'event_type' => $eventType,
                'payload' => $payload
            ]);

            $this->db->commit();
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }

            throw $e;
        }
    }

    private static function uuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);

        $hex = bin2hex($bytes);

        return sprintf(
            '%s-%s-%s-%s-%s',
            substr($hex, 0, 8),
            substr($hex, 8, 4),
            substr($hex, 12, 4),
            substr($hex, 16, 4),
            substr($hex, 20, 12)
        );
    }
}
