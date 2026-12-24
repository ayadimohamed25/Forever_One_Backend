<?php
/**
 * The demo seed gives the same data on every run.
 *
 *   php tests/seed_check.php
 *
 * Seeds forever_one_test three times: twice now, and once as if it were
 * another day at another time (SEED_NOW). Every sale, line, payment,
 * purchase and stock movement is compared, its date counted in days before
 * the seed's "today", so the data matches whatever the day or the hour.
 * The demo database is never touched. Exits 1 and lists every failure.
 */
require __DIR__ . '/support/test_database.php';

$failed = [];
function check(string $what, bool $ok): void {
    global $failed;
    echo ($ok ? '  ok   ' : '  FAIL ') . $what . "\n";
    if (!$ok) $failed[] = $what;
}
/** Same rows? On a difference, shows the first one. */
function same(array $a, array $b): bool {
    if ($a === $b) return true;
    foreach ($a as $i => $row) {
        if (($b[$i] ?? null) !== $row) {
            echo '         first difference: ' . json_encode($row, JSON_UNESCAPED_UNICODE)
                . ' vs ' . json_encode($b[$i] ?? null, JSON_UNESCAPED_UNICODE) . "\n";
            break;
        }
    }
    if (count($b) > count($a)) {
        echo '         ' . (count($b) - count($a)) . ' more rows, first: '
            . json_encode($b[count($a)], JSON_UNESCAPED_UNICODE) . "\n";
    }
    return false;
}

/** Everything the demo shows, dates as "days before $today". */
function fingerprint(PDO $pdo, string $today): array {
    $d = fn(string $col) => "DATEDIFF(" . $pdo->quote($today) . ", $col)";
    $rows = fn(string $sql) => $pdo->query($sql)->fetchAll(PDO::FETCH_NUM);
    return [
        'sales' => $rows("SELECT {$d('s.created_at')}, s.number, c.name, s.status, s.subtotal_ht, s.total_vat,
                                 s.stamp_duty, s.total, {$d('s.due_date')}, s.credit_note_number
                          FROM sales s LEFT JOIN customers c ON c.id = s.customer_id
                          ORDER BY s.number"),
        'sale lines' => $rows("SELECT s.number, p.sku, l.quantity, l.unit_price FROM sale_lines l
                               JOIN sales s ON s.id = l.sale_id JOIN products p ON p.id = l.product_id
                               ORDER BY s.number, p.sku, l.quantity"),
        'purchases' => $rows("SELECT {$d('pu.created_at')}, pu.number, su.name, pu.status, pu.total,
                                     {$d('pu.expected_date')}, {$d('pu.received_date')}
                              FROM purchases pu JOIN suppliers su ON su.id = pu.supplier_id ORDER BY pu.number"),
        'payments' => $rows("SELECT {$d('p.created_at')}, s.number, pu.number, p.amount, p.method FROM payments p
                             LEFT JOIN sales s ON s.id = p.sale_id LEFT JOIN purchases pu ON pu.id = p.purchase_id
                             ORDER BY 2, 3, 1, 4"),
        // Movements note the sale's or purchase's id ("Sale <uuid>"), new
        // each run: compare its number instead.
        'stock movements' => $rows("SELECT {$d('m.created_at')}, p.sku, m.type, m.quantity,
                                           COALESCE(s.number, pu.number, m.note) AS note
                                    FROM stock_movements m JOIN products p ON p.id = m.product_id
                                    LEFT JOIN sales s ON m.note = CONCAT('Sale ', s.id)
                                    LEFT JOIN purchases pu ON m.note = CONCAT('Purchase ', pu.id)
                                    ORDER BY 1 DESC, 2, 3, 4, 5"),
    ];
}

/** Units of each product sold in the 30 days before $today (Insights' "/day" × 30). */
function sold30(PDO $pdo, string $today): array {
    $out = [];
    foreach ($pdo->query("SELECT p.name, COALESCE(SUM(l.quantity), 0) FROM products p
            LEFT JOIN sale_lines l ON l.product_id = p.id
            LEFT JOIN sales s ON s.id = l.sale_id AND s.status <> 'cancelled'
                 AND DATEDIFF(" . $pdo->quote($today) . ", s.created_at) BETWEEN 0 AND 29
            WHERE s.id IS NOT NULL OR l.id IS NULL GROUP BY p.id ORDER BY p.name")->fetchAll(PDO::FETCH_NUM) as [$n, $q]) {
        $out[$n] = (int) $q;
    }
    return $out;
}

TestDatabase::start();                                      // seed run 1, now
$pdo = new PDO('mysql:host=' . $_ENV['DB_HOST'] . ';dbname=' . TestDatabase::NAME . ';charset=utf8mb4',
    $_ENV['DB_USER'], $_ENV['DB_PASS'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$seed = fn(array $env = []) => TestDatabase::run([PHP_BINARY, TestDatabase::root() . '/database/seed_demo.php'], $env);

$today = date('Y-m-d');
$first = fingerprint($pdo, $today);
$firstSold = sold30($pdo, $today);
$seed();                                                    // run 2, now
$second = fingerprint($pdo, $today);
// Run 3: another day of the week, early morning, start of a month.
$other = '2027-03-01 07:10';
$seed(['SEED_NOW' => $other]);
$third = fingerprint($pdo, substr($other, 0, 10));
$thirdSold = sold30($pdo, substr($other, 0, 10));

echo "Two runs, same day\n";
foreach ($first as $what => $rows) {
    check(sprintf('%s identical (%d rows)', $what, count($rows)), same($rows, $second[$what]));
}
echo "Another day and hour ($other)\n";
foreach ($first as $what => $rows) {
    // Invoice numbers carry the year; compare without it.
    $strip = fn(array $r) => json_decode(preg_replace('/-20\d\d-/', '-YYYY-', json_encode($r)), true);
    check(sprintf('%s identical, dates shifted', $what), same($strip($rows), $strip($third[$what])));
}
check('units sold in the last 30 days identical for every product', same($firstSold, $thirdSold));
printf("  (Semoule fine 5 kg: %.2f/day)\n", ($firstSold['Semoule fine 5 kg'] ?? 0) / 30);

echo "The story\n";
$latest = max(array_column($first['sales'], 0) ?: [99]);
check('the oldest sale is about 60 days ago', $latest >= 58 && $latest <= 61);
check('today has sales', in_array(0, array_map('intval', array_column($first['sales'], 0)), true));
$late = array_filter($first['purchases'], fn($p) => $p[3] === 'draft' && (int) $p[5] > 0);
check('one order is not received and is late', count($late) === 1);

echo count($failed) ? "\n" . count($failed) . " failed.\n" : "\nAll good.\n";
exit(count($failed) ? 1 : 0);
