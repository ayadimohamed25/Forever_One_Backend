<?php
namespace App\Services;

/// Next document number for a company: FAC-2026-0072 for sales, BC-2026-0012
/// for purchases (both restart each year) and PRD-019 for products.
///
/// Must be called inside the transaction that inserts the document: the
/// counter row stays locked (SELECT … FOR UPDATE) until the commit, so two
/// sales saved at the same moment never get the same number. A unique index
/// on (tenant_id, number) / (tenant_id, sku) is the last safety net.
class NumberService {
    private const KINDS = [
        'sale'     => ['table' => 'sales',     'column' => 'number', 'prefix' => 'FAC', 'yearly' => true,  'pad' => 4],
        'purchase' => ['table' => 'purchases', 'column' => 'number', 'prefix' => 'BC',  'yearly' => true,  'pad' => 4],
        'credit_note' => ['table' => 'sales',  'column' => 'credit_note_number', 'prefix' => 'AV', 'yearly' => true, 'pad' => 4],
        'product'  => ['table' => 'products',  'column' => 'sku',    'prefix' => 'PRD', 'yearly' => false, 'pad' => 3],
    ];

    public static function next(\PDO $pdo, string $tenantId, string $kind, ?int $year = null): string {
        $k = self::KINDS[$kind];
        $year = $k['yearly'] ? ($year ?? (int) date('Y')) : 0;
        $stem = $k['prefix'] . '-' . ($k['yearly'] ? $year . '-' : '');

        // Lock the counter (creating it the first time).
        $pdo->prepare(
            'INSERT IGNORE INTO document_counters (tenant_id, kind, year, last) VALUES (?, ?, ?, 0)'
        )->execute([$tenantId, $kind, $year]);
        $stmt = $pdo->prepare(
            'SELECT last FROM document_counters WHERE tenant_id = ? AND kind = ? AND year = ? FOR UPDATE'
        );
        $stmt->execute([$tenantId, $kind, $year]);
        $last = (int) $stmt->fetchColumn();

        // A number typed in by hand or imported must never be reused.
        $stmt = $pdo->prepare(
            "SELECT COALESCE(MAX(CAST(SUBSTRING({$k['column']}, ?) AS UNSIGNED)), 0)
             FROM {$k['table']}
             WHERE tenant_id = ? AND {$k['column']} REGEXP ?"
        );
        $stmt->execute([strlen($stem) + 1, $tenantId, '^' . $stem . '[0-9]+$']);
        $next = max($last, (int) $stmt->fetchColumn()) + 1;

        $pdo->prepare(
            'UPDATE document_counters SET last = ? WHERE tenant_id = ? AND kind = ? AND year = ?'
        )->execute([$next, $tenantId, $kind, $year]);

        return $stem . str_pad((string) $next, $k['pad'], '0', STR_PAD_LEFT);
    }
}
