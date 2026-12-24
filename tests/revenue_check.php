<?php
/**
 * Revenue comparison: Home, the Copilot and the director report agree.
 *
 *   php tests/revenue_check.php
 *
 * All three compare the last 30 days with the 30 days before (rolling, never
 * a calendar month). Seeds forever_one_test as if today were the 3rd of a
 * month and checks, at that moment, that Home's 30-day chart, the dashboard
 * KPIs, the Copilot context, the Copilot's own answer and the report give
 * the same revenue and the same % change, labelled "last 30 days". Then the
 * same through the real API, today. The demo database is never touched.
 */
require __DIR__ . '/support/test_database.php';

use App\Controllers\ReportController;
use App\Core\Clock;
use App\Repositories\AiContextRepository;
use App\Repositories\DashboardRepository;
use App\Repositories\RevenueComparison;
use App\Services\LocalAnswerService;
use App\Services\ReportService;

$failed = [];
function check(string $what, bool $ok): void {
    global $failed;
    echo ($ok ? '  ok   ' : '  FAIL ') . $what . "\n";
    if (!$ok) $failed[] = $what;
}
function dt(float $v): string { return number_format($v, 2, '.', "\u{00A0}") . "\u{00A0}DT"; }
/** What Home shows: the sum of the 30-day chart, and its change against the dashed line. */
function home(array $summary): array {
    $cur = array_sum(array_column($summary['sales_trend'], 'revenue'));
    $prev = array_sum(array_column($summary['sales_trend_previous'], 'revenue'));
    return [round($cur, 2), round($prev, 2), $prev > 0 ? ($cur - $prev) / $prev * 100 : null];
}

$api = TestDatabase::start();
$moment = '2027-03-03 15:00';
TestDatabase::run([PHP_BINARY, TestDatabase::root() . '/database/seed_demo.php'], ['SEED_NOW' => $moment]);
Clock::set(strtotime($moment));
$pdo = App\Config\Database::connect();
$tenant = $pdo->query("SELECT tenant_id FROM users WHERE email = 'admin@elbaraka.tn'")->fetchColumn();

echo "As if today were $moment\n";
$rev = RevenueComparison::compute($pdo, $tenant);
check('the windows are 2 Feb to 3 Mar, against 3 Jan to 1 Feb (30 days each)',
    [$rev['from'], $rev['to'], $rev['previous_from'], $rev['previous_to']] === ['2027-02-02', '2027-03-03', '2027-01-03', '2027-02-01']);
printf("         last 30 days %s (%d sales), previous %s (%d sales), %s\n",
    dt($rev['revenue']), $rev['count'], dt($rev['previous_revenue']), $rev['previous_count'],
    RevenueComparison::formatGrowth($rev['growth_percent']));

// What a calendar month would have said on the 3rd: three days against a whole month.
$mtd = (float) $pdo->query("SELECT COALESCE(SUM(subtotal_ht),0) FROM sales WHERE tenant_id = " . $pdo->quote($tenant)
    . " AND status <> 'cancelled' AND created_at >= '2027-03-01' AND created_at < '2027-03-04'")->fetchColumn();
$feb = (float) $pdo->query("SELECT COALESCE(SUM(subtotal_ht),0) FROM sales WHERE tenant_id = " . $pdo->quote($tenant)
    . " AND status <> 'cancelled' AND created_at >= '2027-02-01' AND created_at < '2027-03-01'")->fetchColumn();
printf("         (a calendar month would say %s against %s: %+.0f%%)\n", dt($mtd), dt($feb), ($mtd - $feb) / max($feb, 0.01) * 100);
check('a calendar month on the 3rd would look absurd (worse than -70%)', $feb > 0 && ($mtd - $feb) / $feb < -0.7);
check('the rolling change reads normally (between -25% and +40%)',
    $rev['growth_percent'] !== null && $rev['growth_percent'] > -25 && $rev['growth_percent'] < 40);
$growth = RevenueComparison::formatGrowth($rev['growth_percent']);

// Home
$summary = (new DashboardRepository())->getSummary($tenant, 30);
[$hCur, $hPrev, $hGrowth] = home($summary);
check('Home 30-day chart ends today, 3 Mar', end($summary['sales_trend'])['day'] === '2027-03-03');
check('Home: same revenue and previous revenue', abs($hCur - $rev['revenue']) < 0.005 && abs($hPrev - $rev['previous_revenue']) < 0.005);
check('Home: same % change', RevenueComparison::formatGrowth($hGrowth) === $growth);
$k = $summary['kpis'];
check('dashboard KPIs: same figures (revenue_last_30_days, revenue_previous_30_days, revenue_growth_percent)',
    $k['revenue_last_30_days'] === $rev['revenue'] && $k['revenue_previous_30_days'] === $rev['previous_revenue']
    && $k['revenue_growth_percent'] === round($rev['growth_percent'], 1) && $k['sales_count_last_30_days'] === $rev['count']);
check('dashboard KPIs: no calendar-month keys left', !array_key_exists('revenue_this_month', $k) && !array_key_exists('revenue_prev_month', $k));

// Copilot: the context the AI model receives, and the built-in answer.
foreach (['en' => ['Revenue excluding VAT, last 30 days: ', 'previous 30 days: ', 'this month'],
          'fr' => ["Chiffre d'affaires HT des 30 derniers jours (hors TVA) : ", '30 jours précédents : ', 'du mois']] as $lang => [$label, $prevLabel, $old]) {
    $ctx = (new AiContextRepository())->buildContext($tenant, $lang);
    check("Copilot context ($lang): \"$label" . dt($rev['revenue']) . '"', str_contains($ctx, $label . dt($rev['revenue'])));
    check("Copilot context ($lang): previous 30 days and $growth", str_contains($ctx, $prevLabel . dt($rev['previous_revenue'])) && str_contains($ctx, $growth));
    check("Copilot context ($lang): no calendar month", !str_contains($ctx, $old));
}
$ask = fn(string $q, string $lang) => (new LocalAnswerService())->answer($tenant, $q, $lang);
$en = $ask('How are sales this month?', 'en');
check('Copilot answer (en): "Last 30 days: ' . dt($rev['revenue']) . '" and ' . $growth,
    str_contains($en, 'Last 30 days: **' . dt($rev['revenue'])) && str_contains($en, 'Previous 30 days: **' . dt($rev['previous_revenue']))
    && str_contains($en, "**$growth**") && !str_contains($en, 'Last month'));
$fr = $ask('Comment vont les ventes ce mois-ci ?', 'fr');
check('Copilot answer (fr): "30 derniers jours" and ' . $growth,
    str_contains($fr, '30 derniers jours : **' . dt($rev['revenue'])) && str_contains($fr, "**$growth**") && !str_contains($fr, 'Mois dernier'));

// Director report
$data = ReportController::reportData($tenant);
$pdt = fn(float $v) => number_format($v, 2, '.', "\u{00A0}") . "\u{00A0}DT";   // the report's own format
foreach (['en' => ['Revenue excl. VAT · last 30 days', 'vs previous 30 days'], 'fr' => ['CA HT · 30 derniers jours', 'vs 30 jours précédents']] as $lang => [$label, $vs]) {
    $html = (new ReportService())->html($data, $lang);
    check("report ($lang): \"$label\" " . $pdt($rev['revenue']), str_contains($html, $label) && str_contains($html, $pdt($rev['revenue'])));
    check("report ($lang): $growth $vs (" . $pdt($rev['previous_revenue']) . ')',
        str_contains($html, "$growth</span> $vs (" . $pdt($rev['previous_revenue']) . ')'));
}
$pdf = (new ReportService())->generateDirectorReport($data, 'en');
check('the report still renders as a PDF', str_starts_with($pdf, '%PDF'));
Clock::set(null);

echo "Through the API, today\n";
TestDatabase::run([PHP_BINARY, TestDatabase::root() . '/database/seed_demo.php']);
$admin = TestDatabase::login($api, 'admin@elbaraka.tn');
[, $s] = TestDatabase::http($api, 'GET', '/dashboard?trend_days=30', $admin);
[$aCur, $aPrev, $aGrowth] = home($s);
$now = RevenueComparison::compute($pdo, $tenant);
check('Home (API) = shared comparison', abs($aCur - $now['revenue']) < 0.005 && abs($aPrev - $now['previous_revenue']) < 0.005);
check('KPIs (API) = Home', abs($s['kpis']['revenue_last_30_days'] - $aCur) < 0.005
    && RevenueComparison::formatGrowth($s['kpis']['revenue_growth_percent']) === RevenueComparison::formatGrowth($aGrowth));
$ctx = stream_context_create(['http' => ['header' => "Authorization: Bearer $admin\r\n", 'ignore_errors' => true]]);
$raw = @file_get_contents($api . '/reports/director?lang=en', false, $ctx);
check('report (API) downloads as a PDF', is_string($raw) && str_starts_with($raw, '%PDF'));
$stock = TestDatabase::login($api, 'stock@elbaraka.tn');
[, $ss] = TestDatabase::http($api, 'GET', '/dashboard?trend_days=30', $stock);
check('the stock manager gets no revenue KPIs', !isset($ss['kpis']['revenue_last_30_days']) && !isset($ss['kpis']['revenue_growth_percent']));

echo count($failed) ? "\n" . count($failed) . " failed.\n" : "\nAll good.\n";
exit(count($failed) ? 1 : 0);
