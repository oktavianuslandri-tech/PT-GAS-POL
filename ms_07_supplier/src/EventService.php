<?php
declare(strict_types=1);

namespace Supplier;

use PDO;
use PDOException;
use RuntimeException;

final class EventService
{
    public function __construct(
        private readonly PDO $db
    ) {
    }

    public function processPoRequested(array $event): bool
    {
        // 1. Validasi event.
        $eventId = $event['event_id'] ?? null;
        $eventType = $event['event_type'] ?? null;
        $payload = $event['payload'] ?? null;

        if (
            !is_string($eventId) ||
            $eventId === '' ||
            $eventType !== 'po.requested' ||
            !is_array($payload)
        ) {
            throw new ApiException(
                'Format event tidak valid.',
                400
            );
        }

        // 2. Ambil data permintaan pembelian.
        $supplierId = $payload['supplier_id'] ?? null;
        $purchaseRequestId = $payload['purchase_request_id'] ?? null;
        $items = $payload['items'] ?? null;

        if (
            !is_string($supplierId) ||
            !is_string($purchaseRequestId) ||
            !is_array($items) ||
            count($items) === 0
        ) {
            throw new ApiException(
                'Data permintaan pembelian tidak lengkap.',
                400
            );
        }

        // 3. Validasi seluruh item.
        $warehouseId = null;
        $productIds = [];

        foreach ($items as $item) {
            if (!is_array($item)) {
                throw new ApiException(
                    'Format item pembelian tidak valid.',
                    400
                );
            }

            $productId = $item['product_id'] ?? null;
            $quantity = $item['quantity'] ?? null;
            $itemWarehouseId = $item['warehouse_id'] ?? null;

            if (
                !is_string($productId) ||
                $productId === '' ||
                !is_string($itemWarehouseId) ||
                $itemWarehouseId === '' ||
                !is_int($quantity) ||
                $quantity <= 0
            ) {
                throw new ApiException(
                    'Item pembelian tidak valid.',
                    400
                );
            }

            if ($warehouseId === null) {
                $warehouseId = $itemWarehouseId;
            }

            if ($warehouseId !== $itemWarehouseId) {
                throw new ApiException(
                    'Item harus berasal dari warehouse yang sama.',
                    400
                );
            }

            $productIds[] = $productId;
        }

        // 4. Ambil semua harga produk dalam satu query.
        $productIds = array_values(array_unique($productIds));

        $placeholders = [];
        $params = [
            'supplier_id' => $supplierId
        ];

        foreach ($productIds as $index => $productId) {
            $key = 'commodity_' . $index;

            $placeholders[] = ':' . $key;
            $params[$key] = $productId;
        }

        $sql = '
            SELECT commodity_id, price
            FROM supplier_products
            WHERE supplier_id = :supplier_id
              AND commodity_id IN (' . implode(', ', $placeholders) . ')
        ';

        $priceQuery = $this->db->prepare($sql);
        $priceQuery->execute($params);

        $catalog = [];

        foreach ($priceQuery->fetchAll() as $product) {
            $catalog[$product['commodity_id']] =
                (float) $product['price'];
        }

        // 5. Hitung total harga dan siapkan item PO.
        $preparedItems = [];
        $total = 0;

        foreach ($items as $item) {
            $productId = $item['product_id'];
            $quantity = $item['quantity'];

            if (!array_key_exists($productId, $catalog)) {
                throw new ApiException(
                    'Produk tidak ditemukan dalam katalog supplier.',
                    422
                );
            }

            $unitPrice = $catalog[$productId];

            $preparedItems[] = [
                'commodity_id' => $productId,
                'quantity' => $quantity,
                'unit_price' => $unitPrice
            ];

            $total += $unitPrice * $quantity;
        }

        // 6. Mulai transaksi database.
        $this->db->beginTransaction();

        try {
            // Periksa apakah event sudah pernah diproses.
            $check = $this->db->prepare(
                'SELECT event_id
                 FROM processed_events
                 WHERE event_id = :event_id'
            );

            $check->execute([
                'event_id' => $eventId
            ]);

            if ($check->fetch()) {
                $this->db->rollBack();
                return false;
            }

            // Catat event yang sedang diproses.
            $processed = $this->db->prepare(
                'INSERT INTO processed_events
                (
                    id,
                    event_id,
                    event_type
                )
                VALUES
                (
                    :id,
                    :event_id,                        :event_type
                )'
            );

            $processed->execute([
                'id' => self::uuid(),
                'event_id' => $eventId,
                'event_type' => $eventType
            ]);

            // 7. Buat Purchase Order.
            $poId = self::uuid();

            $poNumber = 'PO-' . date('YmdHis') . '-' .
                strtoupper(bin2hex(random_bytes(3)));

            $order = $this->db->prepare(
                'INSERT INTO purchase_orders
                (
                    id,
                    po_number,
                    supplier_id,
                    warehouse_id,
                    purchase_request_id,
                    status,
                    total
                )
                VALUES
                (
                    :id,
                    :po_number,
                    :supplier_id,
                    :warehouse_id,
                    :purchase_request_id,
                    :status,
                    :total
                )'
            );

            $order->execute([
                'id' => $poId,
                'po_number' => $poNumber,
                'supplier_id' => $supplierId,
                'warehouse_id' => $warehouseId,
                'purchase_request_id' => $purchaseRequestId,
                'status' => 'CREATED',
                'total' => $total
            ]);

            // 8. Simpan item Purchase Order.
            $insertItem = $this->db->prepare(
                'INSERT INTO purchase_order_items
                (
                    id,
                    purchase_order_id,
                    commodity_id,
                    quantity,
                    unit_price
                )
                VALUES
                (
                    :id,
                    :purchase_order_id,
                    :commodity_id,
                    :quantity,
                    :unit_price
                )'
            );

            foreach ($preparedItems as $item) {
                $insertItem->execute([
                    'id' => self::uuid(),
                    'purchase_order_id' => $poId,
                    'commodity_id' => $item['commodity_id'],
                    'quantity' => $item['quantity'],
                    'unit_price' => $item['unit_price']
                ]);
            }

            // 9. Selesaikan transaksi.
            $this->db->commit();

            return true;

        } catch (PDOException $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }

            // Pastikan kesalahan duplikat memang karena event.
            if ($e->getCode() === '23000') {
                $duplicateCheck = $this->db->prepare(
                    'SELECT event_id
                     FROM processed_events
                     WHERE event_id = :event_id'
                );

                $duplicateCheck->execute([
                    'event_id' => $eventId
                ]);

                if ($duplicateCheck->fetch()) {
                    return false;
                }
            }

            throw new RuntimeException(
                'Gagal memproses event po.requested.',
                0,
                $e
            );

        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }

            throw $e;
        }
    }

    // Membuat UUID untuk data baru.
    private static function uuid(): string
    {
        $bytes = random_bytes(16);

        $bytes[6] = chr(
            (ord($bytes[6]) & 0x0f) | 0x40
        );

        $bytes[8] = chr(
            (ord($bytes[8]) & 0x3f) | 0x80
        );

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
