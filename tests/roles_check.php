<?php
/**
 * Role check: what each role may see through the API's data layer.
 *
 *   php tests/roles_check.php
 *
 * Builds its own database (forever_one_test: schema, migrate, demo seed) and
 * an API on it, and works only there: the demo database is never touched.
 * Exits 1 and lists every failed expectation.
 */
require __DIR__ . '/support/test_database.php';

use App\Core\Permissions;
use App\Repositories\AiContextRepository;
use App\Repositories\DashboardRepository;
use App\Services\LocalAnswerService;

// A fresh forever_one_test (never the demo database) with an API on it.
$api = TestDatabase::start();
$pdo = App\Config\Database::connect();
$tenant = $pdo->query("SELECT t.id FROM tenants t WHERE t.name = 'Épicerie El Baraka'")->fetchColumn();
if (!$tenant) { fwrite(STDERR, "Demo company not found: run php database/seed_demo.php\n"); exit(2); }

$failed = [];
function check(string $what, bool $ok): void {
    global $failed;
    echo ($ok ? '  ok   ' : '  FAIL ') . $what . "\n";
    if (!$ok) $failed[] = $what;
}

// ── The matrix itself ──
echo "Permissions\n";
check('stock manager cannot see sales, customers or payments',
    !Permissions::can('stock', 'view_sales') && !Permissions::can('stock', 'view_customers')
    && !Permissions::can('stock', 'manage_payments'));
check('stock manager manages stock, products and purchases',
    Permissions::can('stock', 'manage_stock') && Permissions::can('stock', 'manage_products')
    && Permissions::can('stock', 'manage_purchases'));
check('sales rep cannot see suppliers, purchases or move stock',
    !Permissions::can('commercial', 'view_suppliers') && !Permissions::can('commercial', 'view_purchases')
    && !Permissions::can('commercial', 'manage_stock'));
check('sales rep manages sales, customers and payments',
    Permissions::can('commercial', 'manage_sales') && Permissions::can('commercial', 'manage_customers')
    && Permissions::can('commercial', 'manage_payments'));

// ── Home figures ──
$summary = fn(string $role) => (new DashboardRepository())->getSummary($tenant, 30, $role);
echo "Dashboard\n";
$s = $summary('stock');
check('stock: no revenue, receivables or trend',
    !isset($s['kpis']['revenue_total']) && !isset($s['kpis']['receivables'])
    && !$s['sales_trend'] && !$s['top_products']);
check('stock: keeps stock value, low stock and payables',
    isset($s['kpis']['stock_value'], $s['kpis']['low_stock_count'], $s['kpis']['payables']));
check('stock: activity is purchases only', !array_filter($s['recent_activity'], fn($r) => $r['kind'] === 'sale'));
check('stock: alerts are stock alerts only',
    !array_filter($s['alerts'], fn($a) => $a['type'] !== 'low_stock'));
$c = $summary('commercial');
check('sales: no payables or stock value', !isset($c['kpis']['payables']) && !isset($c['kpis']['stock_value']));
check('sales: keeps revenue, receivables and the trend',
    isset($c['kpis']['revenue_total'], $c['kpis']['receivables']) && $c['sales_trend']);
check('sales: activity is sales only', !array_filter($c['recent_activity'], fn($r) => $r['kind'] === 'purchase'));
$a = $summary('admin');
check('admin: everything', isset($a['kpis']['revenue_total'], $a['kpis']['payables'], $a['kpis']['stock_value']));

// ── The Copilot's data ──
echo "Copilot context\n";
$ctx = fn(string $role) => (new AiContextRepository())->buildContext($tenant, 'en', $role);
$cs = $ctx('stock');
check('stock: no revenue, customers or sales in the context',
    !str_contains($cs, 'Revenue this month') && !str_contains($cs, 'CUSTOMERS (') && !str_contains($cs, 'RECENT SALES')
    && str_contains($cs, 'PRODUCTS:') && str_contains($cs, 'RESTRICTION'));
$cc = $ctx('commercial');
check('sales: no suppliers, purchases or stock value in the context',
    !str_contains($cc, 'SUPPLIERS:') && !str_contains($cc, 'RECENT PURCHASES') && !str_contains($cc, 'Stock value')
    && !str_contains($cc, 'Amount owed to suppliers') && str_contains($cc, 'Revenue this month'));
check('admin: the full context', str_contains($ctx('admin'), 'SUPPLIERS:') && str_contains($ctx('admin'), 'RECENT SALES'));
$cancelledNumber = $pdo->query("SELECT number FROM sales WHERE status = 'cancelled' LIMIT 1")->fetchColumn();
check('the Copilot says revenue is excluding VAT', str_contains($ctx('admin'), 'excluding VAT'));
check('...and does not list the cancelled sale', $cancelledNumber && !str_contains($ctx('admin'), $cancelledNumber));

echo "Copilot offline answers\n";
$local = fn(string $role, string $q) => (new LocalAnswerService())->answer($tenant, $q, 'en', $role);
check('stock asking who owes money is refused', str_contains($local('stock', 'who owes me money'), 'does not have access'));
check('stock asking for a summary gets stock only',
    !str_contains($local('stock', 'summary of my business'), 'sales') && !str_contains($local('stock', 'summary of my business'), 'Receivables'));
check('sales summary has no payables or stock value',
    !str_contains($local('commercial', 'summary of my business'), 'Payables')
    && !str_contains($local('commercial', 'summary of my business'), 'Stock value'));

echo "Notifications\n";
$types = fn(string $role) => App\Controllers\NotificationController::typesFor($role);
check('stock: stock and delivery alerts only', $types('stock') == ['out_of_stock', 'low_stock', 'pending_delivery']);
check('sales: stock, payment and credit alerts, no deliveries',
    $types('commercial') == ['out_of_stock', 'low_stock', 'overdue_payment', 'credit_exceeded']);

// ── Over HTTP: the sale flow, as each role ──
// On the API started above, which reads forever_one_test.
echo "Sale flow over HTTP\n";
$base = $api;
$call = function (string $method, string $path, ?string $token, ?array $body = null) use ($base): array {
    $ctx = stream_context_create(['http' => [
        'method' => $method, 'ignore_errors' => true, 'timeout' => 20,
        'header' => "Content-Type: application/json\r\n" . ($token ? "Authorization: Bearer $token\r\n" : ''),
        'content' => $body ? json_encode($body) : '',
    ]]);
    $raw = @file_get_contents($base . $path, false, $ctx);
    if ($raw === false) return [0, null];
    preg_match('#HTTP/\S+ (\d+)#', $http_response_header[0] ?? '', $c);
    return [(int) ($c[1] ?? 0), json_decode($raw, true)];
};
$m = [1 => TestDatabase::demoPassword()];
$login = fn(string $email) => $call('POST', '/auth/login', null, ['email' => $email, 'password' => $m[1]])[1]['token'] ?? null;
$rep = $login('ventes@elbaraka.tn');
$stock = $login('stock@elbaraka.tn');
check('both demo accounts sign in on the test API', (bool) ($rep && $stock));
if ($rep && $stock) {
    [$code, $whs] = $call('GET', '/warehouses', $rep);
    check('sales rep can list warehouses', $code === 200 && is_array($whs) && count($whs) > 0);
    check('...but only id, name and active (no stock, no value)',
        $whs && !array_diff(array_keys($whs[0]), ['id', 'name', 'is_active']));
    check('sales rep cannot create, edit or delete a warehouse',
        $call('POST', '/warehouses', $rep, ['name' => 'x'])[0] === 403
        && $call('POST', '/warehouses/update', $rep, ['id' => $whs[0]['id'], 'name' => 'x'])[0] === 403
        && $call('POST', '/warehouses/delete', $rep, ['id' => $whs[0]['id']])[0] === 403);
    [, $adminWhs] = $call('GET', '/warehouses', $login('admin@elbaraka.tn'));
    check('admin still sees stock value per warehouse', isset($adminWhs[0]['stock_value']));
    check('stock manager still sees stock and value', isset($call('GET', '/warehouses', $stock)[1][0]['stock_value']));

    $customer = $call('GET', '/customers', $rep)[1][0]['id'] ?? null;
    $product = null;
    foreach ($call('GET', '/products', $rep)[1] as $p) if ((int) $p['current_stock'] > 5 && (int) $p['is_active']) { $product = $p; break; }
    $sale = ['customer_id' => $customer, 'warehouse_id' => $whs[0]['id'], 'reference' => 'ROLES-CHECK',
        'lines' => [['product_id' => $product['id'], 'quantity' => 1, 'unit_price' => (float) $product['price'], 'vat_rate' => (float) $product['vat_rate']]]];
    $numbers = $pdo->query("SELECT CAST(SUBSTRING(number, 10) AS UNSIGNED) FROM sales WHERE number LIKE 'FAC-" . date('Y') . "-%' ORDER BY 1")->fetchAll(PDO::FETCH_COLUMN);
    check('seeded invoice numbers run 1..N with no gap', $numbers === range(1, count($numbers)));
    [$code, $made] = $call('POST', '/sales', $rep, $sale);
    check('...and it takes the next number', ($made['number'] ?? '') === sprintf('FAC-%s-%04d', date('Y'), count($numbers) + 1));
    check('sales rep completes a sale', $code === 201 && !empty($made['id']));
    $id = $made['id'] ?? null;
    if ($id) check('...and finds it as an invoice', $call('GET', '/sales/show?id=' . $id, $rep)[0] === 200);
    check('stock manager cannot make a sale', $call('POST', '/sales', $stock, $sale)[0] === 403);
    check('stock manager cannot list sales or customers',
        $call('GET', '/sales', $stock)[0] === 403 && $call('GET', '/customers', $stock)[0] === 403);

    // ── Cancelling (there is no delete) ──
    echo "Cancelling a sale\n";
    $adminTok = $login('admin@elbaraka.tn');
    $finPw = 'Fin-' . bin2hex(random_bytes(6));
    $call('POST', '/users', $adminTok, ['name' => 'Finance Test', 'first_name' => 'Finance', 'last_name' => 'Test',
        'email' => 'finance@test.local', 'password' => $finPw, 'role' => 'finance']);
    $fin = $call('POST', '/auth/login', null, ['email' => 'finance@test.local', 'password' => $finPw])[1]['token'] ?? null;
    check('a finance user exists on the test API', (bool) $fin);

    $stockOf = fn($pid) => (int) array_values(array_filter($call('GET', '/products', $adminTok)[1], fn($p) => $p['id'] === $pid))[0]['current_stock'];
    $kpi = fn() => $call('GET', '/dashboard', $adminTok)[1]['kpis'];
    $year = date('Y');

    $kBefore = $kpi();
    $stockBefore = $stockOf($product['id']);
    [, $s2] = $call('POST', '/sales', $rep, $sale);
    $s2id = $s2['id'];
    $kAfterSale = $kpi();
    check('revenue counts the sale WITHOUT VAT (excl. VAT)',
        abs(($kAfterSale['revenue_this_month'] - $kBefore['revenue_this_month']) - (float) $s2['subtotal_ht']) < 0.011
        && $s2['total'] > $s2['subtotal_ht']);
    check('receivables count it with VAT',
        abs(($kAfterSale['receivables'] - $kBefore['receivables']) - (float) $s2['total']) < 0.011);

    check('sales rep cannot cancel a sale', $call('POST', '/sales/cancel', $rep, ['id' => $s2id, 'reason' => 'test'])[0] === 403);
    check('stock manager cannot cancel a sale', $call('POST', '/sales/cancel', $stock, ['id' => $s2id, 'reason' => 'test'])[0] === 403);
    check('a reason is required', $call('POST', '/sales/cancel', $fin, ['id' => $s2id])[0] === 422
        && $call('POST', '/sales/cancel', $fin, ['id' => $s2id, 'reason' => '  '])[0] === 422);
    check('deleting a sale is gone from the API', (function () use ($call, $adminTok, $s2id) {
        $r = $call('POST', '/sales/delete', $adminTok, ['id' => $s2id]);
        return ($r[1]['status'] ?? '') !== 'deleted' && $call('GET', '/sales/show?id=' . $s2id, $adminTok)[0] === 200;
    })());

    [$code, $done] = $call('POST', '/sales/cancel', $fin, ['id' => $s2id, 'reason' => 'Client a annulé']);
    check('finance can cancel, with a reason', $code === 200 && ($done['status'] ?? '') === 'cancelled');
    $expectedNote = sprintf('AV-%s-0002', $year); // the demo seed already holds AV-0001
    check('...and gets the next credit note number (AV-YYYY-NNNN)', ($done['credit_note_number'] ?? '') === $expectedNote);
    [, $shown] = $call('GET', '/sales/show?id=' . $s2id, $adminTok);
    $sh = $shown['sale'] ?? $shown;
    check('the sale keeps its FAC number and shows as cancelled',
        ($sh['number'] ?? '') === $s2['number'] && ($sh['status'] ?? '') === 'cancelled'
        && ($sh['credit_note_number'] ?? '') === $expectedNote && ($sh['cancel_reason'] ?? '') === 'Client a annulé');
    check('the stock came back', $stockOf($product['id']) === $stockBefore);
    $outs = (int) $pdo->query("SELECT COUNT(*) FROM stock_movements WHERE type = 'out' AND note = " . $pdo->quote("Sale $s2id"))->fetchColumn();
    $rets = (int) $pdo->query("SELECT COUNT(*) FROM stock_movements WHERE type = 'return' AND note LIKE " . $pdo->quote('Return · ' . $s2['number'] . ' %'))->fetchColumn();
    check('...through a visible return movement; the original out movement is still there', $outs === 1 && $rets === 1);
    $kAfterCancel = $kpi();
    check('a cancelled sale leaves revenue, receivables and the sales count',
        abs($kAfterCancel['revenue_this_month'] - $kBefore['revenue_this_month']) < 0.011
        && abs($kAfterCancel['receivables'] - $kBefore['receivables']) < 0.011
        && $kAfterCancel['sales_count_this_month'] === $kBefore['sales_count_this_month']);
    $audit = $pdo->query("SELECT details FROM audit_logs WHERE action = 'cancel_sale' AND entity_id = " . $pdo->quote($s2id))->fetchColumn();
    check('the reason is in the audit log', $audit && str_contains($audit, 'Client a annulé') && str_contains($audit, $expectedNote));
    check('cancelling twice is refused', $call('POST', '/sales/cancel', $fin, ['id' => $s2id, 'reason' => 'again'])[0] === 409);
    check('a cancelled sale cannot be edited', $call('POST', '/sales/update', $adminTok, $sale + ['id' => $s2id])[0] === 409);
    check('...or paid', $call('POST', '/payments', $adminTok, ['sale_id' => $s2id, 'amount' => 1, 'method' => 'cash'])[0] === 409);
    $over = $pdo->query("SELECT COUNT(*) FROM sales WHERE status = 'cancelled' AND id = " . $pdo->quote($s2id))->fetchColumn();
    check('the cancelled sale is still in the database', (int) $over === 1);

    [, $s3] = $call('POST', '/sales', $rep, $sale);
    $numbers = $pdo->query("SELECT CAST(SUBSTRING(number, 10) AS UNSIGNED) FROM sales WHERE number LIKE 'FAC-$year-%' ORDER BY 1")->fetchAll(PDO::FETCH_COLUMN);
    check('invoice numbers stay gap-free after a cancel (the next sale follows)', $numbers === range(1, count($numbers)) && $s3['number'] === sprintf('FAC-%s-%04d', $year, count($numbers)));
    $credits = $pdo->query("SELECT CAST(SUBSTRING(credit_note_number, 9) AS UNSIGNED) FROM sales WHERE credit_note_number IS NOT NULL ORDER BY 1")->fetchAll(PDO::FETCH_COLUMN);
    check('credit note numbers are gap-free too', $credits === range(1, count($credits)));
    $call('POST', '/payments', $rep, ['sale_id' => $s3['id'], 'amount' => 0.5, 'method' => 'cash']);
    check('a sale with a payment cannot be cancelled', $call('POST', '/sales/cancel', $fin, ['id' => $s3['id'], 'reason' => 'oups'])[1]['error'] === 'SALE_HAS_PAYMENTS');

    // ── Purchases: the same, without a credit note ──
    echo "Cancelling a purchase\n";
    $supplier = $call('GET', '/suppliers', $adminTok)[1][0]['id'];
    $purchase = ['supplier_id' => $supplier, 'warehouse_id' => $whs[0]['id'],
        'lines' => [['product_id' => $product['id'], 'quantity' => 10, 'unit_cost' => 1.0, 'vat_rate' => 19]]];
    $stockPre = $stockOf($product['id']);
    [, $pu] = $call('POST', '/purchases', $stock, $purchase);   // received on creation
    check('a received purchase brings the stock in', $stockOf($product['id']) === $stockPre + 10);
    check('stock manager cannot cancel a purchase', $call('POST', '/purchases/cancel', $stock, ['id' => $pu['id'], 'reason' => 'x y z'])[0] === 403);
    check('...a reason is required', $call('POST', '/purchases/cancel', $fin, ['id' => $pu['id']])[0] === 422);
    $call('POST', '/purchases/delete', $adminTok, ['id' => $pu['id']]);
    check('deleting a purchase is gone from the API', $call('GET', '/purchases/show?id=' . $pu['id'], $adminTok)[0] === 200);
    $stockMid = $stockOf($product['id']);
    check('finance can cancel a purchase', $call('POST', '/purchases/cancel', $fin, ['id' => $pu['id'], 'reason' => 'Mauvaise commande'])[0] === 200);
    check('...the stock goes back out through a visible movement', $stockOf($product['id']) === $stockMid - 10
        && (int) $pdo->query("SELECT COUNT(*) FROM stock_movements WHERE type = 'in' AND note = " . $pdo->quote('Purchase ' . $pu['id']))->fetchColumn() === 1);
    $pShown = $call('GET', '/purchases/show?id=' . $pu['id'], $adminTok)[1];
    $pRow = $pShown['purchase'] ?? $pShown;
    check('...it keeps its BC number, as cancelled', ($pRow['status'] ?? '') === 'cancelled' && ($pRow['number'] ?? '') === $pu['number']);
    check('a cancelled purchase cannot be received or cancelled again',
        $call('POST', '/purchases/receive', $stock, ['id' => $pu['id']])[0] === 409
        && $call('POST', '/purchases/cancel', $fin, ['id' => $pu['id'], 'reason' => 'again'])[0] === 409);
    $payablesCancelled = $kpi()['payables'];
    check('...and it is out of the payables', $payablesCancelled <= $kBefore['payables'] + 0.011);
}

echo $failed ? "\n" . count($failed) . " failed\n" : "\nAll good\n";
exit($failed ? 1 : 0);
