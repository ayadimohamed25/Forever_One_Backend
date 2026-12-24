<?php
namespace App\Services;

/// Renders the credit note (avoir) of a cancelled sale as a PDF, with the
/// same seller header as the invoice. It shows the AV number, the original
/// FAC number, the reason and the credited amounts, timbre fiscal included.
class CreditNoteService extends DocumentPdf {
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
            'stamp' => 'Timbre fiscal (stamp duty)',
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
            'stamp' => 'Timbre fiscal',
            'credited' => 'Total crédité TTC',
            'stockNote' => 'Les articles sont revenus en stock. La facture %s reste dans les livres, marquée annulée.',
            'footer' => 'Forever One · Avoir %s sur la facture %s',
        ],
    ];

    /// $sale from SaleRepository::documentData (sale, customer, company).
    public function render(array $sale, array $lines, string $locale = 'en'): string {
        return $this->pdf($this->html($sale, $lines, $locale));
    }

    public function html(array $s, array $lines, string $locale = 'en'): string {
        $this->locale = isset(self::TRANSLATIONS[$locale]) ? $locale : 'en';
        $t = self::TRANSLATIONS[$this->locale];
        $css = $this->css();

        $av = $this->e($s['credit_note_number'] ?? '');
        $fac = $this->e($s['number'] ?? '');
        $issued = $this->day($s['cancelled_at'] ?? null);
        $band = $this->sellerBand(self::company($s), $t['title'], $s['credit_note_number'] ?? '', "{$t['issuedOn']} {$issued}");
        $invoiceDate = $this->day($s['created_at'] ?? null);
        $reason = nl2br($this->e($s['cancel_reason'] ?? ''));
        $by = $this->e($s['cancelled_by_name'] ?? '');

        $rows = '';
        foreach ($lines as $l) {
            $rows .= '<tr><td class="text-strong">' . $this->e($l['product_name']) . '</td>'
                . '<td class="num">' . (int) $l['quantity'] . '</td>'
                . '<td class="num">' . $this->dt((float) $l['unit_price']) . '</td>'
                . '<td class="num">' . $this->rate((float) $l['vat_rate']) . '</td>'
                . '<td class="num">' . $this->dt((float) $l['line_total']) . '</td></tr>';
        }

        $customerBlock = $this->customerBlock($s, $t['taxId']);
        $byLine = $by !== '' ? "<div class=\"muted small\">{$t['cancelledBy']} {$by} · {$issued}</div>" : '';
        $stockNote = sprintf($t['stockNote'], $fac);
        $footer = sprintf($t['footer'], $av, $fac);
        $subtotal = $this->dt((float) $s['subtotal_ht']);
        $vat = $this->dt((float) $s['total_vat']);
        $stampDuty = (float) ($s['stamp_duty'] ?? 0);
        $stampRow = $stampDuty > 0.0005
            ? "<tr><td>{$t['stamp']}</td><td class=\"num\">{$this->dt($stampDuty)}</td></tr>" : '';
        $total = $this->dt((float) $s['total']);

        return <<<HTML
<!DOCTYPE html>
<html><head><meta charset="UTF-8"><style>{$css}</style></head><body>
{$band}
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
  {$stampRow}
  <tr class="grand"><td>{$t['credited']}</td><td class="num">{$total}</td></tr>
</table>

<p class="note" style="margin-top:18px">{$stockNote}</p>

<div class="footer">{$footer}</div>
</div>
</body></html>
HTML;
    }
}
