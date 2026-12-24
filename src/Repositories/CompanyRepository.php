<?php
namespace App\Repositories;
use App\Config\Database;

/// The company (tenant) itself: the seller printed on invoices and credit
/// notes.
class CompanyRepository {
    public const FIELDS = ['name', 'address', 'phone', 'tax_id', 'trade_register'];

    public function find(string $tenantId): array {
        $stmt = Database::connect()->prepare(
            'SELECT id, name, address, phone, tax_id, trade_register FROM tenants WHERE id = ?'
        );
        $stmt->execute([$tenantId]);
        return $stmt->fetch(\PDO::FETCH_ASSOC) ?: [];
    }

    public function update(string $tenantId, array $data): void {
        $values = [];
        foreach (self::FIELDS as $f) {
            $v = trim((string) ($data[$f] ?? ''));
            $values[] = $v === '' ? null : $v;
        }
        $values[] = $tenantId;
        Database::connect()->prepare(
            'UPDATE tenants SET name = ?, address = ?, phone = ?, tax_id = ?, trade_register = ? WHERE id = ?'
        )->execute($values);
    }
}
