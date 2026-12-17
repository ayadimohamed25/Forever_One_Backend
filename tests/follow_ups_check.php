<?php
/**
 * Follow-up score check (Insights → Follow-ups).
 *
 *   php tests/follow_ups_check.php
 *
 * Builds its own database (forever_one_test) and an API on it; the demo
 * database is never touched. Exits 1 and lists every failed expectation.
 */
require __DIR__ . '/support/test_database.php';

use App\Repositories\PredictionRepository;

$failed = [];
function check(string $what, bool $ok): void {
    global $failed;
    echo ($ok ? '  ok   ' : '  FAIL ') . $what . "\n";
    if (!$ok) $failed[] = $what;
}

echo "The formula\n";
$score = fn(...$a) => PredictionRepository::score(...$a);
//            balance, limit, overdue, daysLate, daysSincePurchase
check('a fresh invoice of 1.87 DT, no credit limit: 0', $score(1.87, 0, 0, 0, 0) === 0);
check('a fresh invoice, with a credit limit: very low', $score(100, 1000, 0, 0, 0) <= 3);
check('626.75 DT overdue by 40 days outranks any fresh invoice', $score(626.75, 9000, 626.75, 40, 5) > $score(5000, 0, 0, 0, 0) + 40);
check('more overdue money ranks higher', $score(900, 0, 900, 20, 3) > $score(300, 0, 300, 20, 3));
check('more days late ranks higher', $score(300, 0, 300, 80, 3) > $score(300, 0, 300, 5, 3));
check('over the credit limit adds to the score', $score(1500, 1000, 0, 0, 3) > $score(900, 1000, 0, 0, 3));
check('the score never goes past 100', $score(99999, 100, 99999, 999, null) === 100);

echo "Through the API\n";
$api = TestDatabase::start();
$admin = TestDatabase::login($api, 'admin@elbaraka.tn');
check('admin signs in on the test API', (bool) $admin);
$call = fn(...$a) => TestDatabase::http($api, ...$a);

[, $whs] = $call('GET', '/warehouses', $admin);
$product = null;
foreach ($call('GET', '/products', $admin)[1] as $p) if ((int) $p['current_stock'] > 5 && (int) $p['is_active']) { $product = $p; break; }
$sale = fn($customerId, $qty, $due = null) => $call('POST', '/sales', $admin, array_filter([
    'customer_id' => $customerId, 'warehouse_id' => $whs[0]['id'], 'due_date' => $due,
    'lines' => [['product_id' => $product['id'], 'quantity' => $qty, 'unit_price' => (float) $product['price'], 'vat_rate' => (float) $product['vat_rate']]],
]));

// A brand-new customer (no payment history, no credit limit) with one invoice issued today.
[, $fresh] = $call('POST', '/customers', $admin, ['name' => 'Client tout neuf']);
[$code] = $sale($fresh['id'], 1);
check('the new customer gets an invoice today', $code === 201);
// The same, but late: due 45 days ago, 3 units.
[, $late] = $call('POST', '/customers', $admin, ['name' => 'Client en retard']);
$sale($late['id'], max(1, (int) ceil(300 / max(0.5, (float) $product['price']))), date('Y-m-d', strtotime('-45 days')));

[, $rows] = $call('GET', '/predictions/customers', $admin);
$by = [];
foreach ($rows as $r) $by[$r['name']] = $r;
$f = $by['Client tout neuf'] ?? null;
$l = $by['Client en retard'] ?? null;
check('the new customer is listed with a balance', $f && $f['balance'] > 0);
check('...but nothing is overdue and the score is at the floor (2 or less)', $f && $f['overdue_amount'] == 0 && $f['score'] <= 2);
check('the late customer is listed with overdue money and days late', $l && $l['overdue_amount'] > 0 && $l['days_late'] >= 45);
check('...and scores well above the new one', $l && $f && $l['score'] > $f['score'] + 30);
$position = array_search('Client tout neuf', array_column($rows, 'name'));
check('the new customer is not near the top of the list', $position !== false && $position > count($rows) / 2);

$overdue = array_filter($rows, fn($r) => $r['overdue_amount'] > 40);
$allAbove = $f && count($overdue) > 0;
foreach ($overdue as $r) if ($r['score'] <= $f['score']) $allAbove = false;
check('every demo customer with more than 40 DT overdue ranks above the new one', $allAbove);

echo "Cancelled sales are out of the follow-ups\n";
$alerts = fn() => array_column(array_filter($call('GET', '/dashboard', $admin)[1]['alerts'], fn($x) => $x['type'] === 'overdue_payment'), 'title');
$notes = fn() => array_column($call('GET', '/notifications', $admin)[1]['items'] ?? [], 'title');
check('before: the late customer is in the overdue alerts and notifications',
    in_array('Client en retard', $alerts(), true) && in_array('Client en retard', $notes(), true));
$lateSale = $call('GET', '/sales?search=' . urlencode('Client en retard'), $admin)[1][0]['id'];
check('admin cancels the late invoice', $call('POST', '/sales/cancel', $admin, ['id' => $lateSale, 'reason' => 'Facture erronée'])[0] === 200);
[, $rows] = $call('GET', '/predictions/customers', $admin);
$l = null; foreach ($rows as $r) if ($r['name'] === 'Client en retard') $l = $r;
check('after: nothing owed, nothing overdue, score back to the floor', $l && $l['balance'] == 0 && $l['overdue_amount'] == 0 && $l['score'] <= 10);
check('...and out of the overdue alerts and notifications', !in_array('Client en retard', $alerts(), true) && !in_array('Client en retard', $notes(), true));

echo $failed ? "\n" . count($failed) . " failed\n" : "\nAll good\n";
exit($failed ? 1 : 0);
