<?php
declare(strict_types=1);

namespace Supplier;

use PDO;

final class SupplierService
{
    public function __construct(
        private readonly PDO $db
    ) {
    }

    public function getAll(): array
    {
        $stmt = $this->db->query(
            'SELECT id, code, name, contact, address, is_active
             FROM suppliers
             ORDER BY name ASC'
        );

        return $stmt->fetchAll();
    }

    public function getById(string $id): ?array
    {
        $stmt = $this->db->prepare(
            'SELECT id, code, name, contact, address, is_active
             FROM suppliers
             WHERE id = :id'
        );

        $stmt->execute(['id' => $id]);

        $supplier = $stmt->fetch();

        return $supplier ?: null;
    }

    public function create(array $data): string
    {
        $id = self::uuid();

        $stmt = $this->db->prepare(
            'INSERT INTO suppliers
             (id, code, name, contact, address, is_active)
             VALUES
             (:id, :code, :name, :contact, :address, :is_active)'
        );

        $stmt->execute([
            'id' => $id,
            'code' => $data['code'],
            'name' => $data['name'],
            'contact' => $data['contact'] ?? null,
            'address' => $data['address'] ?? null,
            'is_active' => $data['is_active'] ?? true,
        ]);

        return $id;
    }

    public function update(string $id, array $data): bool
    {
        $stmt = $this->db->prepare(
            'UPDATE suppliers
             SET code = :code,
                 name = :name,
                 contact = :contact,
                 address = :address,
                 is_active = :is_active
             WHERE id = :id'
        );

        $stmt->execute([
            'id' => $id,
            'code' => $data['code'],
            'name' => $data['name'],
            'contact' => $data['contact'] ?? null,
            'address' => $data['address'] ?? null,
            'is_active' => $data['is_active'] ?? true,
        ]);

        return $stmt->rowCount() > 0;
    }

    public function delete(string $id): bool
    {
        $stmt = $this->db->prepare(
            'DELETE FROM suppliers WHERE id = :id'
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
