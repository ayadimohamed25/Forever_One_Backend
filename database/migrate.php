<?php
/**
 * Brings an existing database up to date. Safe to run any number of times:
 *   php database/migrate.php
 *
 * 2026-12-03  Document numbers
 *   - sales.number (FAC-YYYY-NNNN) and purchases.number (BC-YYYY-NNNN), unique
 *     per company; the free "reference" field stays separate.
 *   - document_counters, locked while a sale / purchase / product is saved.
 *   - Old rows: a FAC-/BC- number kept in "reference" moves to "number";
 *     every other row gets the next number of its year, oldest first.
 *   - products: unique code per company.
 */
require __DIR__ . '/../vendor/autoload.php';
Dotenv\Dotenv::createImmutable(__DIR__ . '/..')->safeLoad();

use App\Config\Database;
use App\Services\NumberService;

$pdo = Database::connect();
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

function hasColumn(PDO $pdo, string $table, string $column): bool {
    $s = $pdo->prepare('SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?');
    $s->execute([$table, $column]);
    return (int) $s->fetchColumn() > 0;
}
function hasIndex(PDO $pdo, string $table, string $index): bool {
    $s = $pdo->prepare('SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ?');
    $s->execute([$table, $index]);
    return (int) $s->fetchColumn() > 0;
}

$pdo->exec('CREATE TABLE IF NOT EXISTS document_counters (
    tenant_id CHAR(36) NOT NULL,
    kind VARCHAR(20) NOT NULL,
    year SMALLINT NOT NULL,
    last INT NOT NULL DEFAULT 0,
    PRIMARY KEY (tenant_id, kind, year)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');

foreach (['sales' => ['FAC', 'sale'], 'purchases' => ['BC', 'purchase']] as $table => [$prefix, $kind]) {
    if (!hasColumn($pdo, $table, 'number')) {
        $pdo->exec("ALTER TABLE $table ADD COLUMN number VARCHAR(30) NULL AFTER warehouse_id");
        echo "$table.number added\n";
    }

    // Numbers that were typed into "reference" become the real number.
    $moved = $pdo->exec("UPDATE $table SET number = reference, reference = NULL
                         WHERE number IS NULL AND reference REGEXP '^$prefix-[0-9]{4}-[0-9]+$'
                           AND NOT EXISTS (SELECT 1 FROM (SELECT tenant_id, number FROM $table) t
                                           WHERE t.tenant_id = $table.tenant_id AND t.number = $table.reference)");
    if ($moved) echo "$table: $moved numbers moved from reference\n";

    // Everything else: the next number of its own year, oldest first.
    $rows = $pdo->query("SELECT id, tenant_id, YEAR(created_at) AS y FROM $table WHERE number IS NULL ORDER BY created_at, id")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as $r) {
        $pdo->beginTransaction();
        $n = NumberService::next($pdo, $r['tenant_id'], $kind, (int) $r['y']);
        $pdo->prepare("UPDATE $table SET number = ? WHERE id = ?")->execute([$n, $r['id']]);
        $pdo->commit();
    }
    if ($rows) echo "$table: " . count($rows) . " numbered\n";

    if (!hasIndex($pdo, $table, 'uniq_number')) {
        $pdo->exec("ALTER TABLE $table ADD UNIQUE KEY uniq_number (tenant_id, number)");
        echo "$table: unique number index added\n";
    }
}

if (!hasIndex($pdo, 'products', 'uniq_sku')) {
    $pdo->exec("UPDATE products SET sku = NULL WHERE TRIM(sku) = ''");
    $pdo->exec('ALTER TABLE products ADD UNIQUE KEY uniq_sku (tenant_id, sku)');
    echo "products: unique code index added\n";
}

echo "Database up to date\n";
