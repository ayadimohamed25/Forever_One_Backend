<?php
namespace App\Services;

use Dompdf\Dompdf;
use Dompdf\Options;

/// Renders the credit note (avoir) of a cancelled sale as a PDF, in the
/// director report's style: same band, font, tables and colours. It shows the
/// AV number, the original FAC number, the reason and the credited amounts.
class CreditNoteService {
    private const TRANSLATIONS = [
        'en' => [
            'title' => 'Credit note',
            'issuedOn' => 'Issued on',
            'cancels' => 'Cancels invoice',
            'invoiceDate' => 'Invoice date',
            'customer' => 'Customer',
            'taxId' => 'Tax ID:',
            'reason' => 'Reason',
            'cancelledBy' => 'Cancelled by',
            'lines' => 'Credited lines',
            'product' => 'Product',
            'qty' => 'Qty',
            'unitPrice' => 'Unit price excl. VAT',
            'vat' => 'VAT',
            'totalHt' => 'Total excl. VAT',
            'subtotal' => 'Subtotal excl. VAT',
            'vatTotal' => 'VAT',
            'credited' => 'Total credited incl. VAT',
            'stockNote' => 'The goods went back into stock. Invoice %s stays in the books, marked cancelled.',
            'footer' => 'Forever One · Credit note %s for invoice %s',
        ],
        'fr' => [
            'title' => 'Avoir',
            'issuedOn' => 'Émis le',
            'cancels' => 'Annule la facture',
            'invoiceDate' => 'Date de la facture',
            'customer' => 'Client',
            'taxId' => 'Matricule fiscal :',
            'reason' => 'Motif',
            'cancelledBy' => 'Annulée par',
            'lines' => 'Lignes créditées',
            'product' => 'Produit',
            'qty' => 'Qté',
            'unitPrice' => 'Prix unitaire HT',
            'vat' => 'TVA',
            'totalHt' => 'Total HT',
            'subtotal' => 'Sous-total HT',
            'vatTotal' => 'TVA',
            'credited' => 'Total crédité TTC',
            'stockNote' => 'Les articles sont revenus en stock. La facture %s reste dans les livres, marquée annulée.',
            'footer' => 'Forever One · Avoir %s sur la facture %s',
        ],
    ];

    public function render(array $sale, array $lines, string $locale = 'en'): string {
        $root = dirname(__DIR__, 2);
        $options = new Options();
        $options->set('isRemoteEnabled', false);
        $options->set('chroot', $root);
        $options->set('fontDir', $root . '/storage/fonts');
        $options->set('fontCache', $root . '/storage/fonts');
        $options->set('defaultFont', 'Inter');

        $dompdf = new Dompdf($options);
        $dompdf->loadHtml($this->html($sale, $lines, self::TRANSLATIONS[$locale] ?? self::TRANSLATIONS['en']), 'UTF-8');
        $dompdf->setPaper('A4', 'portrait');
        $dompdf->render();
        return $dompdf->output();
    }

    public function html(array $s, array $lines, array $t): string {
        $css = ReportService::css() . self::EXTRA_CSS;
        $e = fn(?string $v) => htmlspecialchars($v ?? '', ENT_QUOTES, 'UTF-8');
        $dt = fn(float $v) => number_format($v, 2, '.', "\u{00A0}") . "\u{00A0}DT";
        $day = fn(?string $v) => $v ? date('d/m/Y', strtotime($v)) : '—';

        $av = $e($s['credit_note_number'] ?? '');
        $fac = $e($s['number'] ?? '');
        $company = $e($s['company_name'] ?? 'Forever One');
        $issued = $day($s['cancelled_at'] ?? null);
        $invoiceDate = $day($s['created_at'] ?? null);
        $customer = $e($s['customer_name'] ?? '');
        $address = $e($s['customer_address'] ?? '');
        $taxId = trim((string) ($s['customer_tax_id'] ?? ''));
        $reason = nl2br($e($s['cancel_reason'] ?? ''));
        $by = $e($s['cancelled_by_name'] ?? '');

        $rows = '';
        foreach ($lines as $l) {
            $rows .= '<tr><td class="text-strong">' . $e($l['product_name']) . '</td>'
                . '<td class="num">' . (int) $l['quantity'] . '</td>'
                . '<td class="num">' . $dt((float) $l['unit_price']) . '</td>'
                . '<td class="num">' . rtrim(rtrim(number_format((float) $l['vat_rate'], 2, '.', ''), '0'), '.') . '&nbsp;%</td>'
                . '<td class="num">' . $dt((float) $l['line_total']) . '</td></tr>';
        }

        $customerBlock = "<div class=\"party\">{$customer}</div>"
            . ($address !== '' ? "<div class=\"muted\">{$address}</div>" : '')
            . ($taxId !== '' ? "<div class=\"muted\">{$t['taxId']} " . $e($taxId) . '</div>' : '');
        $byLine = $by !== '' ? "<div class=\"muted small\">{$t['cancelledBy']} {$by} · {$issued}</div>" : '';
        $stockNote = sprintf($t['stockNote'], $fac);
        $footer = sprintf($t['footer'], $av, $fac);
        $subtotal = $dt((float) $s['subtotal_ht']);
        $vat = $dt((float) $s['total_vat']);
        $total = $dt((float) $s['total']);

        return <<<HTML
<!DOCTYPE html>
<html><head><meta charset="UTF-8"><style>{$css}</style></head><body>

<div class="band">
  <table><tr>
    <td style="width:50px"><div class="logo">&#8734;</div></td>
    <td>
      <div class="brand">{$company}</div>
      <div class="band-sub">Forever One</div>
    </td>
    <td style="text-align:right">
      <div class="doc-title">{$t['title']}</div>
      <div class="doc-number">{$av}</div>
      <div class="band-sub">{$t['issuedOn']} {$issued}</div>
    </td>
  </tr></table>
</div>

<div class="content">

<table class="kpis"><tr>
  <td class="kpi kpi-danger" style="width:34%"><div class="kpi-label">{$t['cancels']}</div><div class="kpi-value">{$fac}</div></td>
  <td class="kpi" style="width:30%"><div class="kpi-label">{$t['invoiceDate']}</div><div class="kpi-value">{$invoiceDate}</div></td>
  <td class="kpi" style="width:36%"><div class="kpi-label">{$t['credited']}</div><div class="kpi-value">{$total}</div></td>
</tr></table>

<table class="cols"><tr>
  <td class="box" style="width:50%">
    <div class="kpi-label">{$t['customer']}</div>
    {$customerBlock}
  </td>
  <td class="box" style="width:50%">
    <div class="kpi-label">{$t['reason']}</div>
    <div class="reason">{$reason}</div>
    {$byLine}
  </td>
</tr></table>

<h2>{$t['lines']}</h2>
<table class="data"><thead><tr>
  <th>{$t['product']}</th><th class="num">{$t['qty']}</th><th class="num">{$t['unitPrice']}</th>
  <th class="num">{$t['vat']}</th><th class="num">{$t['totalHt']}</th>
</tr></thead><tbody>{$rows}</tbody></table>

<table class="totals">
  <tr><td>{$t['subtotal']}</td><td class="num">{$subtotal}</td></tr>
  <tr><td>{$t['vatTotal']}</td><td class="num">{$vat}</td></tr>
  <tr class="grand"><td>{$t['credited']}</td><td class="num">{$total}</td></tr>
</table>

<p class="note" style="margin-top:18px">{$stockNote}</p>

<div class="footer">{$footer}</div>
</div>
</body></html>
HTML;
    }

    private const EXTRA_CSS = <<<'CSS'

.doc-title { font-size: 10px; font-weight: 600; color: #64748B; text-transform: uppercase; letter-spacing: 0.6px; }
.doc-number { font-size: 17px; font-weight: bold; color: #0F172A; margin-top: 2px; }
.cols { width: 100%; border-collapse: separate; border-spacing: 8px 0; margin: 14px -8px 0 -8px; }
.box { border: 1px solid #E2E8F0; border-radius: 8px; padding: 11px 13px; vertical-align: top; }
.party { font-size: 13px; font-weight: 600; margin-top: 6px; }
.reason { font-size: 12px; margin-top: 6px; }
.small { font-size: 9.5px; margin-top: 6px; }
.totals { width: 46%; margin: 12px 0 0 54%; border-collapse: collapse; }
.totals td { padding: 6px 10px; font-size: 11px; border-bottom: 1px solid #E2E8F0; }
.totals tr.grand td { font-size: 13px; font-weight: bold; background: #F8FAFC; border-bottom: none; }
CSS;
}
