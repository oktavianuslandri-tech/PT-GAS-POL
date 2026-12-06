<?php
declare(strict_types=1);

namespace Supplier;

use PDO;

final class SupplierProductService
{
    public function __construct(
        private readonly PDO $db
    ) {
    }

    public function getAll(?string $commodityId = null): array
    {
        $sql = '
            SELECT
                id,
                supplier_id,
                commodity_id,
                price,
                lead_time_days
            FROM supplier_products
        ';

        if ($commodityId !== null && $commodityId !== '') {
            $sql .= ' WHERE commodity_id = :commodity_id';
        }

        $sql .= ' ORDER BY commodity_id ASC';

        $stmt = $this->db->prepare($sql);

        if ($commodityId !== null && $commodityId !== '') {
            $stmt->execute([
                'commodity_id' => $commodityId
            ]);
        } else {
            $stmt->execute();
        }

        return $stmt->fetchAll();
    }

    public function create(array $data): string
    {
        $id = self::uuid();

        $stmt = $this->db->prepare(
            'INSERT INTO supplier_products
             (id, supplier_id, commodity_id, price, lead_time_days)
             VALUES
             (:id, :supplier_id, :commodity_id, :price, :lead_time_days)'
        );

        $stmt->execute([
            'id' => $id,
            'supplier_id' => $data['supplier_id'],
            'commodity_id' => $data['commodity_id'],
            'price' => $data['price'],
            'lead_time_days' => $data['lead_time_days'],
        ]);

        return $id;
    }

    public function update(string $id, array $data): bool
    {
        $stmt = $this->db->prepare(
            'UPDATE supplier_products
             SET supplier_id = :supplier_id,
                 commodity_id = :commodity_id,
                 price = :price,
                 lead_time_days = :lead_time_days
             WHERE id = :id'
        );

        $stmt->execute([
            'id' => $id,
            'supplier_id' => $data['supplier_id'],
            'commodity_id' => $data['commodity_id'],
            'price' => $data['price'],
            'lead_time_days' => $data['lead_time_days'],
        ]);

        return $stmt->rowCount() > 0;
    }

    public function delete(string $id): bool
    {
        $stmt = $this->db->prepare(
            'DELETE FROM supplier_products WHERE id = :id'
        );

        $stmt->execute(['id' => $id]);

        return $stmt->rowCount() > 0;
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
