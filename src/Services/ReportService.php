<?php
namespace App\Services;

use App\Repositories\RevenueComparison;
use Dompdf\Dompdf;
use Dompdf\Options;

/// Renders the director report as a PDF. Its text comes from the EN/FR table
/// below, chosen by the language currently selected in the app.
class ReportService {
    /// Long stock lists are cut here; the rest is summarised in one line.
    private const STOCK_ROWS = 10;

    private array $t = [];

    private const TRANSLATIONS = [
        'en' => [
            'title' => 'Director report',
            'generatedOn' => 'Generated on',
            'revenue' => 'Revenue excl. VAT · last 30 days',
            'vsPrevious' => 'vs previous 30 days',
            'noComparison' => 'no sales in the previous 30 days',
            'receivables' => 'Receivables',
            'payables' => 'Payables',
            'stockAlerts' => 'Stock alerts',
            'stockSection' => 'Stock and forecasts',
            'stockNote' => 'The 10 most critical products.',
            'andOthers' => 'and %d other products',
            'product' => 'Product',
            'stock' => 'Stock',
            'coverage' => 'Coverage',
            'toOrder' => 'To order',
            'status' => 'Status',
            'outOfStock' => 'Out of stock',
            'soon' => 'Low stock',
            'ok' => 'OK',
            'days' => 'days',
            'salesSection' => 'Recent sales',
            'date' => 'Date',
            'customer' => 'Customer',
            'amount' => 'Amount',
            'paid' => 'Paid',
            'partiallyPaid' => 'Partially paid',
            'unpaid' => 'Unpaid',
            'overdue' => 'Overdue',
            'followUpSection' => 'Customers to follow up',
            'balanceDue' => 'Balance due',
            'score' => 'Score',
            'reason' => 'Reason',
            'reasonOwes' => 'Owes %s',
            'reasonInactive' => 'No purchase for %d days',
            'reasonNever' => 'No purchase recorded',
            'reasonOverLimit' => 'Over credit limit',
            'reasonNone' => 'No action needed',
            'noFollowUp' => 'No customers to follow up.',
            'noData' => 'No data.',
            'footer' => 'Forever One · Automatically generated report',
        ],
        'fr' => [
            'title' => 'Rapport dirigeant',
            'generatedOn' => 'Généré le',
            'revenue' => 'CA HT · 30 derniers jours',
            'vsPrevious' => 'vs 30 jours précédents',
            'noComparison' => 'aucune vente les 30 jours précédents',
            'receivables' => 'Créances',
            'payables' => 'Dettes',
            'stockAlerts' => 'Alertes stock',
            'stockSection' => 'Stock et prévisions',
            'stockNote' => 'Les 10 produits les plus critiques.',
            'andOthers' => 'et %d autres produits',
            'product' => 'Produit',
            'stock' => 'Stock',
            'coverage' => 'Couverture',
            'toOrder' => 'À commander',
            'status' => 'Statut',
            'outOfStock' => 'Rupture',
            'soon' => 'Stock faible',
            'ok' => 'OK',
            'days' => 'jours',
            'salesSection' => 'Ventes récentes',
            'date' => 'Date',
            'customer' => 'Client',
            'amount' => 'Montant',
            'paid' => 'Payé',
            'partiallyPaid' => 'Partiellement payé',
            'unpaid' => 'Impayé',
            'overdue' => 'En retard',
            'followUpSection' => 'Clients à relancer',
            'balanceDue' => 'Solde dû',
            'score' => 'Score',
            'reason' => 'Motif',
            'reasonOwes' => 'Doit %s',
            'reasonInactive' => 'Aucun achat depuis %d jours',
            'reasonNever' => 'Aucun achat enregistré',
            'reasonOverLimit' => 'Plafond de crédit dépassé',
            'reasonNone' => 'Aucune action requise',
            'noFollowUp' => 'Aucun client à relancer.',
            'noData' => 'Aucune donnée.',
            'footer' => 'Forever One · Rapport généré automatiquement',
        ],
    ];

    /** The report's HTML, before dompdf turns it into a PDF. */
    public function html(array $data, string $locale = 'en'): string {
        $this->t = self::TRANSLATIONS[$locale] ?? self::TRANSLATIONS['en'];
        return $this->buildHtml($data);
    }

    public function generateDirectorReport(array $data, string $locale = 'en'): string {
        // Inter, the app's font, from resources/fonts (dompdf caches the
        // converted metrics in storage/fonts).
        $root = dirname(__DIR__, 2);
        $options = new Options();
        $options->set('isRemoteEnabled', false);
        $options->set('chroot', $root);
        $options->set('fontDir', $root . '/storage/fonts');
        $options->set('fontCache', $root . '/storage/fonts');
        $options->set('defaultFont', 'Inter');

        $dompdf = new Dompdf($options);
        $dompdf->loadHtml($this->html($data, $locale), 'UTF-8');
        $dompdf->setPaper('A4', 'portrait');
        $dompdf->render();

        return $dompdf->output();
    }

    private function buildHtml(array $d): string {
        $t = $this->t;
        $css = $this->css();
        $company = $this->e($d['company_name']);
        $today = date('d/m/Y');

        $receivables = (float) $d['receivables'];
        $alerts = (int) $d['low_stock_count'];

        // RevenueComparison::compute(): the figures Home and the Copilot show.
        $rev = $d['revenue'];
        $revenueText = $this->dt((float) $rev['revenue']);
        $growth = RevenueComparison::formatGrowth($rev['growth_percent']);
        $revenueSub = $growth === null
            ? $this->e($t['noComparison'])
            : '<span class="' . ($rev['growth_percent'] >= 0 ? 'up' : 'down') . "\">{$growth}</span> "
                . $this->e($t['vsPrevious']) . ' (' . $this->dt((float) $rev['previous_revenue']) . ')';
        $receivablesText = $this->dt($receivables);
        $payablesText = $this->dt((float) $d['payables']);
        $receivablesClass = $receivables > 0.009 ? 'kpi kpi-warning' : 'kpi';
        $alertsClass = $alerts > 0 ? 'kpi kpi-danger' : 'kpi';

        $html = <<<HTML
<!DOCTYPE html>
<html><head><meta charset="UTF-8"><style>{$css}</style></head><body>

<div class="band">
  <table><tr>
    <td style="width:50px"><div class="logo">&#8734;</div></td>
    <td>
      <div class="brand">Forever One</div>
      <div class="band-sub">{$t['title']}</div>
    </td>
    <td style="text-align:right">
      <div class="company">{$company}</div>
      <div class="band-sub">{$t['generatedOn']} {$today}</div>
    </td>
  </tr></table>
</div>

<div class="content">

<table class="kpis"><tr>
  <td class="kpi"><div class="kpi-label">{$t['revenue']}</div><div class="kpi-value">{$revenueText}</div><div class="kpi-sub">{$revenueSub}</div></td>
  <td class="{$receivablesClass}"><div class="kpi-label">{$t['receivables']}</div><div class="kpi-value">{$receivablesText}</div></td>
  <td class="kpi"><div class="kpi-label">{$t['payables']}</div><div class="kpi-value">{$payablesText}</div></td>
  <td class="{$alertsClass}"><div class="kpi-label">{$t['stockAlerts']}</div><div class="kpi-value">{$alerts}</div></td>
</tr></table>

HTML;

        // ── Stock: the most critical products first ──
        $forecast = $d['stock_forecast'];
        usort($forecast, fn($a, $b) => $this->criticality($a) <=> $this->criticality($b));
        $shown = array_slice($forecast, 0, self::STOCK_ROWS);
        $remaining = max(0, count($forecast) - count($shown));

        $html .= '<div class="section">';
        $html .= "<h2>{$t['stockSection']}</h2>";
        if ($remaining > 0) {
            $html .= "<p class=\"note\">{$t['stockNote']}</p>";
        }
        $html .= "<table class=\"data\"><thead><tr><th>{$t['product']}</th><th class=\"num\">{$t['stock']}</th>"
            . "<th class=\"num\">{$t['coverage']}</th><th class=\"num\">{$t['toOrder']}</th>"
            . "<th class=\"right\">{$t['status']}</th></tr></thead><tbody>";

        if (!$shown) {
            $html .= "<tr><td colspan=\"5\" class=\"muted\">{$t['noData']}</td></tr>";
        }
        foreach ($shown as $s) {
            [$label, $class] = $this->stockStatus($s);
            $coverage = $s['days_of_coverage'] !== null
                ? (int) $s['days_of_coverage'] . ' ' . $t['days']
                : '—';
            $order = (int) $s['suggested_order'] > 0 ? (int) $s['suggested_order'] : '—';

            $html .= '<tr>'
                . '<td>' . $this->e($s['name']) . '</td>'
                . '<td class="num">' . (int) $s['current_stock'] . '</td>'
                . '<td class="num">' . $coverage . '</td>'
                . '<td class="num">' . $order . '</td>'
                . '<td class="right"><span class="pill ' . $class . '">' . $label . '</span></td>'
                . '</tr>';
        }
        $html .= '</tbody></table>';

        if ($remaining > 0) {
            $html .= '<p class="note">' . sprintf($t['andOthers'], $remaining) . '</p>';
        }
        $html .= '</div>';

        // ── Recent sales ──
        $html .= '<div class="section">';
        $html .= "<h2>{$t['salesSection']}</h2>";
        $html .= "<table class=\"data\"><thead><tr><th>{$t['date']}</th><th>{$t['customer']}</th>"
            . "<th class=\"num\">{$t['amount']}</th><th class=\"right\">{$t['status']}</th></tr></thead><tbody>";

        if (empty($d['recent_sales'])) {
            $html .= "<tr><td colspan=\"4\" class=\"muted\">{$t['noData']}</td></tr>";
        }
        foreach ($d['recent_sales'] as $s) {
            [$label, $class] = $this->paymentStatus((float) $s['total'], (float) $s['paid'], $s['due_date'] ?? null);
            $html .= '<tr>'
                . '<td class="nowrap">' . $this->day($s['created_at']) . '</td>'
                . '<td>' . $this->e($s['customer_name']) . '</td>'
                . '<td class="num">' . $this->dt((float) $s['total']) . '</td>'
                . '<td class="right"><span class="pill ' . $class . '">' . $label . '</span></td>'
                . '</tr>';
        }
        $html .= '</tbody></table></div>';

        // ── Customers to follow up ──
        $html .= '<div class="section">';
        $html .= "<h2>{$t['followUpSection']}</h2>";
        $html .= "<table class=\"data\"><thead><tr><th>{$t['customer']}</th><th class=\"num\">{$t['balanceDue']}</th>"
            . "<th class=\"num\">{$t['score']}</th><th>{$t['reason']}</th></tr></thead><tbody>";

        $anyToChase = false;
        foreach ($d['customer_scores'] as $c) {
            if ((int) $c['score'] <= 0) continue;
            $anyToChase = true;

            $balance = (float) $c['balance'];
            $balanceClass = $balance > 0.009 ? 'num text-strong' : 'num';

            $html .= '<tr>'
                . '<td>' . $this->e($c['name']) . '</td>'
                . '<td class="' . $balanceClass . '">' . $this->dt($balance) . '</td>'
                . '<td class="num">' . (int) $c['score'] . '</td>'
                . '<td>' . $this->e($this->followUpReason($c)) . '</td>'
                . '</tr>';
        }
        if (!$anyToChase) {
            $html .= "<tr><td colspan=\"4\" class=\"muted\">{$t['noFollowUp']}</td></tr>";
        }
        $html .= '</tbody></table></div>';

        $html .= "<div class=\"footer\">{$t['footer']}</div></div></body></html>";

        return $html;
    }

    /// Sort key: out of stock first, then the shortest coverage, then the rest.
    private function criticality(array $s): int {
        if ((int) $s['current_stock'] <= 0) return -1_000_000;
        if (($s['urgency'] ?? 'ok') !== 'ok') {
            // Fewer days of cover ranks higher; no sales data ranks last of the flagged.
            return $s['days_of_coverage'] !== null ? (int) $s['days_of_coverage'] : 9_000;
        }
        return 1_000_000;
    }

    private function stockStatus(array $s): array {
        if ((int) $s['current_stock'] <= 0) return [$this->t['outOfStock'], 'danger'];
        if (($s['urgency'] ?? 'ok') !== 'ok') return [$this->t['soon'], 'warning'];
        return [$this->t['ok'], 'success'];
    }

    /// Same rule and colours as the app's status pills: Paid green,
    /// Overdue red, Partially paid blue, Unpaid amber.
    private function paymentStatus(float $total, float $paid, ?string $dueDate = null): array {
        if ($total - $paid <= 0.009) return [$this->t['paid'], 'success'];
        if ($dueDate && substr($dueDate, 0, 10) < date('Y-m-d')) return [$this->t['overdue'], 'danger'];
        if ($paid > 0.009) return [$this->t['partiallyPaid'], 'info'];
        return [$this->t['unpaid'], 'warning'];
    }

    private function followUpReason(array $c): string {
        $t = $this->t;
        $parts = [];

        $balance = (float) $c['balance'];
        if ($balance > 0.009) {
            $parts[] = sprintf($t['reasonOwes'], $this->dt($balance));
        }
        if (!empty($c['never_purchased'])) {
            $parts[] = $t['reasonNever'];
        } elseif ((int) ($c['days_since_purchase'] ?? 0) > 30) {
            $parts[] = sprintf($t['reasonInactive'], (int) $c['days_since_purchase']);
        }
        if (!empty($c['over_credit_limit'])) {
            $parts[] = $t['reasonOverLimit'];
        }

        return $parts ? implode(' · ', $parts) : $t['reasonNone'];
    }

    private function dt(float $value): string {
        // Same format as the app: 4 005.00 DT (non-breaking spaces).
        return number_format($value, 2, '.', " ") . " DT";
    }

    private function day(?string $value): string {
        return $value ? date('d/m/Y', strtotime($value)) : '—';
    }

    private function e(?string $value): string {
        return htmlspecialchars($value ?? '', ENT_QUOTES, 'UTF-8');
    }

    public static function css(): string {
        // The app's design (Stitch "Forever One Mobile"): Inter, navy
        // #0F294A brand, slate text, white cards with 1px #E2E8F0 borders on
        // a #F8FAFC canvas, status pills with dark text on a soft tint and a
        // 1px border (the colours of AppStatusPill).
        $font = dirname(__DIR__, 2) . '/resources/fonts';
        $css = <<<'CSS'
@font-face { font-family: 'Inter'; font-weight: normal; src: url('__FONT__/Inter-Regular.ttf') format('truetype'); }
@font-face { font-family: 'Inter'; font-weight: 600; src: url('__FONT__/Inter-SemiBold.ttf') format('truetype'); }
@font-face { font-family: 'Inter'; font-weight: bold; src: url('__FONT__/Inter-Bold.ttf') format('truetype'); }

@page { margin: 28px 0 30px 0; }
body { font-family: 'Inter', sans-serif; font-size: 11px; color: #0F172A; margin: 0; background: #FFFFFF; }

.band { padding: 2px 40px 18px 40px; border-bottom: 1px solid #E2E8F0; }
.band table { width: 100%; border-collapse: collapse; }
.band td { vertical-align: middle; padding: 0; }
.logo { width: 38px; height: 38px; line-height: 30px; background: #0F294A; border-radius: 9px;
        color: #FFFFFF; text-align: center; font-size: 26px; font-weight: bold; }
.brand { font-size: 17px; font-weight: bold; color: #0F172A; }
.company { font-size: 14px; font-weight: 600; color: #0F172A; }
.band-sub { font-size: 10px; color: #64748B; margin-top: 2px; }

.content { padding: 22px 40px 34px 40px; }

.kpis { width: 100%; border-collapse: separate; border-spacing: 8px 0; margin: 0 -8px; }
.kpi { width: 25%; background: #F8FAFC; border: 1px solid #E2E8F0; border-radius: 8px;
       padding: 11px 13px; vertical-align: top; }
.kpi-label { font-size: 8.5px; font-weight: 600; color: #64748B; text-transform: uppercase; letter-spacing: 0.6px; }
.kpi-value { font-size: 15px; font-weight: bold; margin-top: 6px; color: #0F172A; white-space: nowrap; }
.kpi-sub { font-size: 8px; color: #64748B; margin-top: 4px; }
.kpi-sub .up { color: #047857; font-weight: bold; }
.kpi-sub .down { color: #B91C1C; font-weight: bold; }
.kpi-warning { background: #FFFBEB; border-color: #FDE68A; }
.kpi-warning .kpi-label, .kpi-warning .kpi-value { color: #92400E; }
.kpi-danger { background: #FEF2F2; border-color: #FECACA; }
.kpi-danger .kpi-label, .kpi-danger .kpi-value { color: #991B1B; }

/* Content flows and only breaks when the page is full. A heading stays
   with the start of its table, rows never split, and a table that continues
   on the next page repeats its header row. */
h2 { font-size: 13px; font-weight: bold; color: #0F172A; margin: 24px 0 8px 0; page-break-after: avoid; }
thead { display: table-header-group; }
.note { font-size: 10px; color: #64748B; margin: 0 0 8px 0; }

table.data { width: 100%; border-collapse: collapse; border: 1px solid #E2E8F0; }
table.data th { background: #F8FAFC; color: #64748B; text-align: left; font-weight: 600;
                padding: 7px 10px; font-size: 8.5px; text-transform: uppercase; letter-spacing: 0.5px;
                border-bottom: 1px solid #E2E8F0; }
table.data td { padding: 8px 10px; border-bottom: 1px solid #E2E8F0;
                vertical-align: middle; font-size: 11px; }
table.data tr { page-break-inside: avoid; }
.num { text-align: right; white-space: nowrap; }
.right { text-align: right; }
table.data th.num, table.data th.right { text-align: right; }
.nowrap { white-space: nowrap; }

.pill { padding: 2px 7px; border-radius: 4px; font-size: 9px; font-weight: 600; white-space: nowrap; border: 1px solid; }
.success { color: #065F46; background: #ECFDF5; border-color: #A7F3D0; }
.warning { color: #92400E; background: #FFFBEB; border-color: #FDE68A; }
.info { color: #1E40AF; background: #EFF6FF; border-color: #BFDBFE; }
.danger { color: #991B1B; background: #FEF2F2; border-color: #FECACA; }

.text-strong { font-weight: 600; }
.muted { color: #64748B; }
.footer { margin-top: 28px; padding-top: 12px; border-top: 1px solid #E2E8F0;
          font-size: 9px; color: #64748B; text-align: center; }
CSS;
        return str_replace('__FONT__', $font, $css);
    }
}
