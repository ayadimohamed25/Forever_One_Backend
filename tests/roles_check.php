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
    if (!empty($made['id'])) {
        check('...and finds it as an invoice', $call('GET', '/sales/show?id=' . $made['id'], $rep)[0] === 200);
        check('...and can delete it again (stock restored)', $call('POST', '/sales/delete', $rep, ['id' => $made['id']])[0] === 200);
    }
    check('stock manager cannot make a sale', $call('POST', '/sales', $stock, $sale)[0] === 403);
    check('stock manager cannot list sales or customers',
        $call('GET', '/sales', $stock)[0] === 403 && $call('GET', '/customers', $stock)[0] === 403);
}

echo $failed ? "\n" . count($failed) . " failed\n" : "\nAll good\n";
exit($failed ? 1 : 0);
