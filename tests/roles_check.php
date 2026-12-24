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
    !str_contains($cs, 'Revenue excluding VAT, last 30 days') && !str_contains($cs, 'CUSTOMERS (') && !str_contains($cs, 'RECENT SALES')
    && str_contains($cs, 'PRODUCTS:') && str_contains($cs, 'RESTRICTION'));
$cc = $ctx('commercial');
check('sales: no suppliers, purchases or stock value in the context',
    !str_contains($cc, 'SUPPLIERS:') && !str_contains($cc, 'RECENT PURCHASES') && !str_contains($cc, 'Stock value')
    && !str_contains($cc, 'Amount owed to suppliers') && str_contains($cc, 'Revenue excluding VAT, last 30 days'));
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

    $allCustomers = $call('GET', '/customers', $rep)[1];
    $companies = array_values(array_filter($allCustomers, fn($c) => ($c['customer_type'] ?? 'company') === 'company'));
    $individuals = array_values(array_filter($allCustomers, fn($c) => ($c['customer_type'] ?? '') === 'individual'));
    // A company: its sales carry the timbre fiscal by default.
    $customer = $companies[0]['id'] ?? null;
    $product = null;
    foreach ($call('GET', '/products', $rep)[1] as $p) if ((int) $p['current_stock'] > 5 && (int) $p['is_active']) { $product = $p; break; }
    $sale = ['customer_id' => $customer, 'warehouse_id' => $whs[0]['id'], 'reference' => 'ROLES-CHECK',
        'lines' => [['product_id' => $product['id'], 'quantity' => 1, 'unit_price' => (float) $product['price'], 'vat_rate' => (float) $product['vat_rate']]]];
    $numbers = $pdo->query("SELECT CAST(SUBSTRING(number, 10) AS UNSIGNED) FROM sales WHERE number LIKE 'FAC-" . date('Y') . "-%' ORDER BY 1")->fetchAll(PDO::FETCH_COLUMN);
    check('seeded invoice numbers run 1..N with no gap', $numbers === range(1, count($numbers)));
    check('the seed puts no timbre fiscal on sales to individuals, and 1.000 on sales to companies',
        (int) $pdo->query("SELECT COUNT(*) FROM sales s JOIN customers c ON c.id = s.customer_id
                           WHERE c.customer_type = 'individual' AND s.stamp_duty <> 0")->fetchColumn() === 0
        && (int) $pdo->query("SELECT COUNT(*) FROM sales s JOIN customers c ON c.id = s.customer_id
                              WHERE c.customer_type = 'individual'")->fetchColumn() > 0
        && (int) $pdo->query("SELECT COUNT(*) FROM sales s JOIN customers c ON c.id = s.customer_id
                              WHERE c.customer_type = 'company' AND s.stamp_duty <> 1")->fetchColumn() === 0);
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
        abs(($kAfterSale['revenue_last_30_days'] - $kBefore['revenue_last_30_days']) - (float) $s2['subtotal_ht']) < 0.011
        && $s2['total'] > $s2['subtotal_ht']);
    check('receivables count it with VAT',
        abs(($kAfterSale['receivables'] - $kBefore['receivables']) - (float) $s2['total']) < 0.011);
    check('a new sale carries the timbre fiscal (1.000 DT) inside its total',
        abs((float) $s2['stamp_duty'] - 1.0) < 0.0005
        && abs((float) $s2['total'] - ((float) $s2['subtotal_ht'] + (float) $s2['total_vat'] + 1.0)) < 0.011);
    check('...so receivables include it and revenue excl. VAT does not',
        abs(($kAfterSale['receivables'] - $kBefore['receivables']) - ((float) $s2['subtotal_ht'] + (float) $s2['total_vat'] + 1.0)) < 0.011
        && abs(($kAfterSale['revenue_last_30_days'] - $kBefore['revenue_last_30_days']) - (float) $s2['subtotal_ht']) < 0.011);
    check('...and the sale balance includes it',
        abs((float) ($call('GET', '/payments/sale-balance?sale_id=' . $s2id, $adminTok)[1]['balance'] ?? -1) - (float) $s2['total']) < 0.011);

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
        abs($kAfterCancel['revenue_last_30_days'] - $kBefore['revenue_last_30_days']) < 0.011
        && abs($kAfterCancel['receivables'] - $kBefore['receivables']) < 0.011
        && $kAfterCancel['sales_count_last_30_days'] === $kBefore['sales_count_last_30_days']);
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

    // ── Timbre fiscal per sale: on for companies, off for individuals, the user decides ──
    echo "Timbre fiscal per sale\n";
    $walkIn = $individuals[0]['id'] ?? null;
    check('there is an individual customer to test with', (bool) $walkIn);
    $plain = fn(array $s) => abs((float) $s['total'] - ((float) $s['subtotal_ht'] + (float) $s['total_vat'])) < 0.011;
    [$code, $ind] = $call('POST', '/sales', $rep, ['customer_id' => $walkIn] + $sale);
    check('a sale to an individual has no timbre by default (stamp_duty 0, total = excl. VAT + VAT)',
        $code === 201 && abs((float) $ind['stamp_duty']) < 0.0005 && $plain($ind)
        && abs((float) $pdo->query("SELECT stamp_duty FROM sales WHERE id = " . $pdo->quote($ind['id']))->fetchColumn()) < 0.0005);
    check('...its balance has no timbre either',
        abs((float) ($call('GET', '/payments/sale-balance?sale_id=' . $ind['id'], $adminTok)[1]['balance'] ?? -1) - (float) $ind['total']) < 0.011);
    [, $indOn] = $call('POST', '/sales', $rep, ['customer_id' => $walkIn, 'stamp_duty' => true] + $sale);
    check('the user can switch it on for an individual (1.000 inside the total)',
        abs((float) $indOn['stamp_duty'] - 1.0) < 0.0005 && abs((float) $indOn['total'] - (float) $ind['total'] - 1.0) < 0.011);
    [, $coOff] = $call('POST', '/sales', $rep, ['stamp_duty' => false] + $sale);
    check('...and off for a company (stamp_duty 0)', abs((float) $coOff['stamp_duty']) < 0.0005 && $plain($coOff));
    [, $coZero] = $call('POST', '/sales', $rep, ['stamp_duty' => 0] + $sale);
    check('...also sent as 0', abs((float) $coZero['stamp_duty']) < 0.0005);
    $srT = new App\Repositories\SaleRepository();
    $noStampHtml = (new App\Services\InvoiceService())->html($srT->documentData($tenant, $ind['id']), $srT->lines($ind['id']), 'fr');
    $stampHtml = (new App\Services\InvoiceService())->html($srT->documentData($tenant, $indOn['id']), $srT->lines($indOn['id']), 'fr');
    check('the invoice PDF prints the timbre line only when the sale carries it',
        !str_contains($noStampHtml, 'Timbre fiscal') && str_contains($stampHtml, 'Timbre fiscal')
        && str_contains($noStampHtml, number_format((float) $ind['total'], 2, '.', "\u{00A0}")));

    // ── A confirmed sale is locked; Correct = cancel + a new invoice ──
    echo "Locked sales and Correct\n";
    $raw = function (string $path, ?string $token) use ($base): array {
        $ctx = stream_context_create(['http' => ['method' => 'GET', 'ignore_errors' => true, 'timeout' => 30,
            'header' => $token ? "Authorization: Bearer $token\r\n" : '']]);
        $body = @file_get_contents($base . $path, false, $ctx);
        preg_match('#HTTP/\S+ (\d+)#', $http_response_header[0] ?? '', $c);
        $type = '';
        foreach ($http_response_header ?? [] as $h) if (stripos($h, 'Content-Type:') === 0) $type = trim(substr($h, 13));
        return [(int) ($c[1] ?? 0), (string) $body, $type];
    };
    $moves = fn($sid) => $pdo->query("SELECT product_id, quantity, type FROM stock_movements WHERE note = " . $pdo->quote("Sale $sid") . " ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
    $stockStart = $stockOf($product['id']);
    [, $s4] = $call('POST', '/sales', $rep, $sale);
    $s4id = $s4['id'];
    $movesBefore = $moves($s4id);
    $linesBefore = $pdo->query("SELECT product_id, quantity, unit_price FROM sale_lines WHERE sale_id = " . $pdo->quote($s4id))->fetchAll(PDO::FETCH_ASSOC);
    $changed = $sale;
    $changed['lines'][0]['quantity'] = 3;
    $changed['lines'][0]['unit_price'] = 0.1;
    [$code, $res] = $call('POST', '/sales/update', $rep, $changed + ['id' => $s4id]);
    check('sales rep cannot edit a confirmed sale (quantity or price)', $code === 409 && ($res['error'] ?? '') === 'SALE_LOCKED');
    check('...nor can the admin', $call('POST', '/sales/update', $adminTok, $changed + ['id' => $s4id])[1]['error'] === 'SALE_LOCKED');
    $otherCustomer = $call('GET', '/customers', $rep)[1][1]['id'] ?? $customer;
    check('...nor change its customer', $call('POST', '/sales/update', $rep, ['customer_id' => $otherCustomer] + $sale + ['id' => $s4id])[0] === 409);
    $linesAfter = $pdo->query("SELECT product_id, quantity, unit_price FROM sale_lines WHERE sale_id = " . $pdo->quote($s4id))->fetchAll(PDO::FETCH_ASSOC);
    $row4 = $call('GET', '/sales/show?id=' . $s4id, $rep)[1]['sale'];
    check('...the lines, total, customer and stock movements are unchanged',
        $linesAfter == $linesBefore && $moves($s4id) == $movesBefore
        && abs((float) $row4['total'] - (float) $s4['total']) < 0.011 && $row4['customer_id'] === $customer
        && $stockOf($product['id']) === $stockStart - 1);
    [$code] = $call('POST', '/sales/notes', $rep, ['id' => $s4id, 'notes' => 'Livrer le matin']);
    $row4 = $call('GET', '/sales/show?id=' . $s4id, $rep)[1]['sale'];
    check('the notes stay editable (sales rep)', $code === 200 && $row4['notes'] === 'Livrer le matin' && $moves($s4id) == $movesBefore);
    check('stock manager cannot touch sale notes', $call('POST', '/sales/notes', $stock, ['id' => $s4id, 'notes' => 'x'])[0] === 403);
    check('the notes of a cancelled sale are closed', $call('POST', '/sales/notes', $adminTok, ['id' => $s2id, 'notes' => 'x'])[0] === 409);

    check('sales rep cannot Correct (it starts with a cancel)', $call('POST', '/sales/cancel', $rep, ['id' => $s4id, 'reason' => 'Mauvaise quantité'])[0] === 403);
    $facBefore = (int) $pdo->query("SELECT COUNT(*) FROM sales WHERE number LIKE 'FAC-$year-%'")->fetchColumn();
    [$code, $corr] = $call('POST', '/sales/cancel', $adminTok, ['id' => $s4id, 'reason' => 'Mauvaise quantité']);
    check('admin can Correct: the sale is cancelled with a credit note', $code === 200 && ($corr['credit_note_number'] ?? '') === sprintf('AV-%s-0003', $year));
    check('...the stock is back', $stockOf($product['id']) === $stockStart);
    $fixed = $sale;
    $fixed['lines'][0]['quantity'] = 2;
    $fixed['notes'] = 'Corrige ' . $s4['number'];
    [$code, $s5] = $call('POST', '/sales', $adminTok, $fixed);
    check('...and the corrected sale takes the next FAC number', $code === 201 && $s5['number'] === sprintf('FAC-%s-%04d', $year, $facBefore + 1));
    check('...with the corrected quantity out of stock', $stockOf($product['id']) === $stockStart - 2);
    $numbers = $pdo->query("SELECT CAST(SUBSTRING(number, 10) AS UNSIGNED) FROM sales WHERE number LIKE 'FAC-$year-%' ORDER BY 1")->fetchAll(PDO::FETCH_COLUMN);
    $credits = $pdo->query("SELECT CAST(SUBSTRING(credit_note_number, 9) AS UNSIGNED) FROM sales WHERE credit_note_number IS NOT NULL ORDER BY 1")->fetchAll(PDO::FETCH_COLUMN);
    check('invoice and credit note numbers stay gap-free after a Correct',
        $numbers === range(1, count($numbers)) && $credits === range(1, count($credits)));
    $finTok = $fin;
    [$code] = $call('POST', '/sales/cancel', $finTok, ['id' => $s5['id'], 'reason' => 'Test finance']);
    check('finance can Correct too', $code === 200);

    echo "Credit note PDF\n";
    [$code, $body, $type] = $raw('/sales/credit-note?id=' . $s4id . '&lang=fr', $rep);
    check('the cancelled sale has a credit note PDF', $code === 200 && str_starts_with($body, '%PDF') && str_contains($type, 'application/pdf'));
    $html = (new App\Services\CreditNoteService())->html(
        (new App\Repositories\SaleRepository())->documentData($tenant, $s4id),
        (new App\Repositories\SaleRepository())->lines($s4id), 'fr');
    check('...showing the AV number, the original FAC number, the reason and the amounts',
        str_contains($html, $corr['credit_note_number']) && str_contains($html, $s4['number'])
        && str_contains($html, 'Mauvaise quantité') && str_contains($html, number_format((float) $s4['total'], 2, '.', "\u{00A0}")));
    check('...crediting the timbre fiscal too, under the seller header',
        str_contains($html, 'Timbre fiscal') && str_contains($html, 'Matricule fiscal')
        && abs((float) (new App\Repositories\SaleRepository())->documentData($tenant, $s4id)['stamp_duty'] - 1.0) < 0.0005);
    check('a confirmed sale has no credit note', $raw('/sales/credit-note?id=' . $s3['id'], $adminTok)[0] === 409);
    check('stock manager cannot download a credit note', $raw('/sales/credit-note?id=' . $s4id, $stock)[0] === 403);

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

    echo "Locked purchases\n";
    [, $pr] = $call('POST', '/purchases', $stock, $purchase);   // received
    $inMoves = fn($pid) => (int) $pdo->query("SELECT COALESCE(SUM(quantity), 0) FROM stock_movements WHERE type = 'in' AND note = " . $pdo->quote("Purchase $pid"))->fetchColumn();
    $more = $purchase;
    $more['lines'][0]['quantity'] = 50;
    [$code, $res] = $call('POST', '/purchases/update', $stock, $more + ['id' => $pr['id']]);
    check('a received purchase cannot be edited', $code === 409 && ($res['error'] ?? '') === 'PURCHASE_LOCKED' && $inMoves($pr['id']) === 10);
    check('...its notes can', $call('POST', '/purchases/notes', $stock, ['id' => $pr['id'], 'notes' => 'Livré par Ali'])[0] === 200
        && ($call('GET', '/purchases/show?id=' . $pr['id'], $stock)[1]['purchase']['notes'] ?? '') === 'Livré par Ali');
    [, $draft] = $call('POST', '/purchases', $stock, $purchase + ['status' => 'draft']);
    check('a draft purchase (no stock moved yet) can still be edited',
        $call('POST', '/purchases/update', $stock, $more + ['id' => $draft['id']])[0] === 200 && $inMoves($draft['id']) === 0);

    // v1.4.5: found on the Pixel 9 as the sales rep. manage_payments let him read
    // and pay a supplier's purchase through the API, though the app hides it.
    echo "Purchase payments (v1.4.5)\n";
    $payCount = fn() => (int) $pdo->query('SELECT COUNT(*) FROM payments WHERE purchase_id = ' . $pdo->quote($draft['id']))->fetchColumn();
    $paysBefore = $payCount();
    check('sales rep cannot see what a purchase still owes',
        $call('GET', '/payments/purchase-balance?purchase_id=' . $draft['id'], $rep)[0] === 403);
    check('...nor pay a supplier',
        $call('POST', '/payments', $rep, ['purchase_id' => $draft['id'], 'amount' => 1, 'method' => 'cash'])[0] === 403
        && $payCount() === $paysBefore);
    check('stock manager cannot pay a supplier either',
        $call('POST', '/payments', $stock, ['purchase_id' => $draft['id'], 'amount' => 1, 'method' => 'cash'])[0] === 403
        && $call('GET', '/payments/purchase-balance?purchase_id=' . $draft['id'], $stock)[0] === 403);
    [$code, $bal] = $call('GET', '/payments/purchase-balance?purchase_id=' . $draft['id'], $fin);
    check('finance still reads the purchase balance', $code === 200 && isset($bal['balance']));
    check('sales rep still reads a sale balance', $call('GET', '/payments/sale-balance?sale_id=' . $s2id, $rep)[0] === 200);
    check('Correct a purchase: finance cancels it, a new one takes the next BC number',
        $call('POST', '/purchases/cancel', $fin, ['id' => $pr['id'], 'reason' => 'Mauvaise quantité'])[0] === 200
        && ($call('POST', '/purchases', $fin, $more)[1]['number'] ?? '') === sprintf('BC-%s-%04d', $year,
            (int) $pdo->query("SELECT COUNT(*) FROM purchases WHERE number LIKE 'BC-$year-%'")->fetchColumn()));
    check('...and it is out of the payables', $payablesCancelled <= $kBefore['payables'] + 0.011);

    // ── v1.4: the company (seller) and the invoice PDF ──
    echo "Company settings\n";
    check('only the admin reads the company details',
        $call('GET', '/company', $adminTok)[0] === 200 && $call('GET', '/company', $rep)[0] === 403
        && $call('GET', '/company', $stock)[0] === 403 && $call('GET', '/company', $fin)[0] === 403);
    [, $co] = $call('GET', '/company', $adminTok);
    check('the demo company has its address, phone, matricule fiscal and RC',
        !empty($co['address']) && !empty($co['phone']) && !empty($co['tax_id']) && !empty($co['trade_register']));
    check('only the admin changes them',
        $call('POST', '/company', $rep, $co)[0] === 403 && $call('POST', '/company', $fin, $co)[0] === 403);
    check('a company name is required', $call('POST', '/company', $adminTok, ['name' => ' '] + $co)[0] === 422);
    [$code, $co2] = $call('POST', '/company', $adminTok, ['address' => '1 Rue du Test, Sfax'] + $co);
    check('admin updates the address', $code === 200 && ($co2['address'] ?? '') === '1 Rue du Test, Sfax' && $co2['tax_id'] === $co['tax_id']);

    echo "Invoice PDF\n";
    [, $inv] = $call('POST', '/sales', $rep, $sale);
    $call('POST', '/payments', $adminTok, ['sale_id' => $inv['id'], 'amount' => 1.5, 'method' => 'cash']);
    [$code, $body, $type] = $raw('/sales/invoice?id=' . $inv['id'] . '&lang=fr', $rep);
    check('sales rep downloads the invoice PDF', $code === 200 && str_starts_with($body, '%PDF') && str_contains($type, 'application/pdf'));
    check('stock manager cannot', $raw('/sales/invoice?id=' . $inv['id'], $stock)[0] === 403);
    check('an unknown sale is 404', $raw('/sales/invoice?id=nope', $rep)[0] === 404);
    $sr = new App\Repositories\SaleRepository();
    $doc = $sr->documentData($tenant, $inv['id']);
    $fr = (new App\Services\InvoiceService())->html($doc, $sr->lines($inv['id']), 'fr');
    $en = (new App\Services\InvoiceService())->html($doc, $sr->lines($inv['id']), 'en');
    $fmt = fn(float $v) => number_format($v, 2, '.', "\u{00A0}");
    check('it shows the seller: name, new address, phone, matricule fiscal and RC',
        str_contains($fr, 'Épicerie El Baraka') && str_contains($fr, '1 Rue du Test, Sfax') && str_contains($fr, $co['phone'])
        && str_contains($fr, $co['tax_id']) && str_contains($fr, $co['trade_register']));
    check('...the FAC number, the customer, the invoice and due dates',
        str_contains($fr, $inv['number']) && str_contains($fr, htmlspecialchars($doc['customer_name']))
        && str_contains($fr, date('d/m/Y', strtotime($doc['created_at']))) && str_contains($fr, "Date d'échéance"));
    check('...the totals: excl. VAT, VAT per rate, timbre 1.00, incl. VAT, paid 1.50 and the balance',
        str_contains($fr, $fmt((float) $inv['subtotal_ht'])) && str_contains($fr, 'TVA ' . rtrim(rtrim(number_format((float) $sale['lines'][0]['vat_rate'], 2, '.', ''), '0'), '.'))
        && str_contains($fr, 'Timbre fiscal') && str_contains($fr, $fmt(1.0)) && str_contains($fr, $fmt((float) $inv['total']))
        && str_contains($fr, $fmt(1.5)) && str_contains($fr, $fmt(round((float) $inv['total'] - 1.5, 2))));
    check('...in French or English', str_contains($fr, 'Facture') && str_contains($fr, 'Reste à payer')
        && str_contains($en, 'Invoice') && str_contains($en, 'Balance due') && str_contains($en, 'Tax ID:'));
    $byRate = App\Services\InvoiceService::vatByRate([
        ['vat_rate' => 19, 'line_total' => 10, 'vat_amount' => 1.9], ['vat_rate' => 7, 'line_total' => 20, 'vat_amount' => 1.4],
        ['vat_rate' => 19, 'line_total' => 5, 'vat_amount' => 0.95]]);
    check('VAT is grouped per rate', array_keys($byRate) === ['7.00', '19.00'] && abs($byRate['19.00'][0] - 15) < 0.001 && abs($byRate['19.00'][1] - 2.85) < 0.001);
    $type = $doc['customer_type'];
    $withId = (new App\Services\InvoiceService())->html(['customer_type' => 'company', 'customer_tax_id' => '999/X'] + $doc, [], 'en');
    $noId = (new App\Services\InvoiceService())->html(['customer_type' => 'individual', 'customer_tax_id' => '999/X'] + $doc, [], 'en');
    check("the customer's matricule fiscal shows only for a company", str_contains($withId, '999/X') && !str_contains($noId, '999/X'));
    $cancelledHtml = (new App\Services\InvoiceService())->html($sr->documentData($tenant, $s4id), $sr->lines($s4id), 'en');
    check('a cancelled invoice still prints, marked with its credit note',
        $raw('/sales/invoice?id=' . $s4id, $adminTok)[0] === 200 && str_contains($cancelledHtml, $corr['credit_note_number'])
        && str_contains($cancelledHtml, 'Nothing is due'));
    // Last, so the credit note numbers checked above are not shifted.
    [$code, $cn] = $call('POST', '/sales/cancel', $fin, ['id' => $coOff['id'], 'reason' => 'Test sans timbre']);
    $cnHtml = (new App\Services\CreditNoteService())->html($srT->documentData($tenant, $coOff['id']), $srT->lines($coOff['id']), 'fr');
    check('cancelling a sale without timbre credits its total with no timbre line',
        $code === 200 && !str_contains($cnHtml, 'Timbre fiscal')
        && str_contains($cnHtml, number_format((float) $coOff['total'], 2, '.', "\u{00A0}")));
}

echo $failed ? "\n" . count($failed) . " failed\n" : "\nAll good\n";
exit($failed ? 1 : 0);
