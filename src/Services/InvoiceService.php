<?php
namespace App\Services;

/// Renders an invoice (facture, FAC-YYYY-NNNN) as a PDF, in the credit note's
/// style: seller (name, address, phone, matricule fiscal, registre de
/// commerce), customer, dates, lines, VAT per rate, timbre fiscal, total
/// incl. VAT, then what was paid and the balance.
class InvoiceService extends DocumentPdf {
    private const TRANSLATIONS = [
        'en' => [
            'title' => 'Invoice',
            'invoiceDate' => 'Invoice date',
            'dueDate' => 'Due date',
            'balance' => 'Balance due',
            'billTo' => 'Bill to',
            'taxId' => 'Tax ID:',
            'payment' => 'Payment',
            'paidInFull' => 'Paid in full',
            'partlyPaid' => 'Partly paid',
            'unpaid' => 'Not paid yet',
            'reference' => 'Reference:',
            'lines' => 'Lines',
            'product' => 'Product',
            'qty' => 'Qty',
            'unitPrice' => 'Unit price excl. VAT',
            'vat' => 'VAT',
            'amountHt' => 'Amount excl. VAT',
            'totalHt' => 'Total excl. VAT',
            'vatAt' => 'VAT %s on %s',
            'stamp' => 'Timbre fiscal (stamp duty)',
            'totalTtc' => 'Total incl. VAT',
            'paid' => 'Amount paid',
            'cancelled' => 'Cancelled on %s by credit note %s. Nothing is due on this invoice.',
            'notes' => 'Notes',
            'footer' => 'Forever One · Invoice %s',
        ],
        'fr' => [
            'title' => 'Facture',
            'invoiceDate' => 'Date de facture',
            'dueDate' => "Date d'échéance",
            'balance' => 'Reste à payer',
            'billTo' => 'Facturé à',
            'taxId' => 'Matricule fiscal :',
            'payment' => 'Paiement',
            'paidInFull' => 'Payée en totalité',
            'partlyPaid' => 'Payée en partie',
            'unpaid' => 'Pas encore payée',
            'reference' => 'Référence :',
            'lines' => 'Lignes',
            'product' => 'Produit',
            'qty' => 'Qté',
            'unitPrice' => 'Prix unitaire HT',
            'vat' => 'TVA',
            'amountHt' => 'Montant HT',
            'totalHt' => 'Total HT',
            'vatAt' => 'TVA %s sur %s',
            'stamp' => 'Timbre fiscal',
            'totalTtc' => 'Total TTC',
            'paid' => 'Montant payé',
            'cancelled' => "Annulée le %s par l'avoir %s. Rien n'est dû sur cette facture.",
            'notes' => 'Notes',
            'footer' => 'Forever One · Facture %s',
        ],
    ];

    /// $sale from SaleRepository::documentData; $lines from lines().
    public function render(array $sale, array $lines, string $locale = 'en'): string {
        return $this->pdf($this->html($sale, $lines, $locale));
    }

    /// VAT grouped by rate: [rate => [base excl. VAT, VAT]], lowest rate first.
    public static function vatByRate(array $lines): array {
        $out = [];
        foreach ($lines as $l) {
            $key = number_format((float) $l['vat_rate'], 2, '.', '');
            $out[$key][0] = ($out[$key][0] ?? 0) + (float) $l['line_total'];
            $out[$key][1] = ($out[$key][1] ?? 0) + (float) $l['vat_amount'];
        }
        ksort($out, SORT_NUMERIC);
        return $out;
    }

    public function html(array $s, array $lines, string $locale = 'en'): string {
        $this->locale = isset(self::TRANSLATIONS[$locale]) ? $locale : 'en';
        $t = self::TRANSLATIONS[$this->locale];
        $css = $this->css();

        $number = $s['number'] ?? '';
        $invoiceDate = $this->day($s['created_at'] ?? null);
        $dueDate = $this->day($s['due_date'] ?? null);
        $band = $this->sellerBand(self::company($s), $t['title'], $number, "{$t['invoiceDate']} {$invoiceDate}");
        $cancelled = ($s['status'] ?? '') === 'cancelled';

        $total = (float) $s['total'];
        $paid = (float) ($s['paid'] ?? 0);
        $balance = $cancelled ? 0.0 : max(0.0, round($total - $paid, 2));
        $paymentState = $balance <= 0.009 ? $t['paidInFull'] : ($paid > 0.009 ? $t['partlyPaid'] : $t['unpaid']);
        $balanceClass = !$cancelled && $balance > 0.009 ? 'kpi kpi-warning' : 'kpi';

        $rows = '';
        foreach ($lines as $l) {
            $rows .= '<tr><td class="text-strong">' . $this->e($l['product_name']) . '</td>'
                . '<td class="num">' . (int) $l['quantity'] . '</td>'
                . '<td class="num">' . $this->dt((float) $l['unit_price']) . '</td>'
                . '<td class="num">' . $this->rate((float) $l['vat_rate']) . '</td>'
                . '<td class="num">' . $this->dt((float) $l['line_total']) . '</td></tr>';
        }

        $vatRows = '';
        foreach (self::vatByRate($lines) as $rate => [$base, $vat]) {
            $label = sprintf($t['vatAt'], $this->rate((float) $rate), $this->dt($base));
            $vatRows .= "<tr class=\"sub\"><td>{$label}</td><td class=\"num\">{$this->dt($vat)}</td></tr>";
        }
        $stampDuty = (float) ($s['stamp_duty'] ?? 0);
        $stampRow = $stampDuty > 0.0005
            ? "<tr><td>{$t['stamp']}</td><td class=\"num\">{$this->dt($stampDuty)}</td></tr>" : '';
        $paidRow = $cancelled ? '' : "<tr><td>{$t['paid']}</td><td class=\"num\">{$this->dt($paid)}</td></tr>"
            . "<tr class=\"balance\"><td>{$t['balance']}</td><td class=\"num\">{$this->dt($balance)}</td></tr>";

        $cancelBanner = $cancelled
            ? '<div class="stamp">' . sprintf($t['cancelled'], $this->day($s['cancelled_at'] ?? null), $this->e($s['credit_note_number'] ?? '')) . '</div>'
            : '';
        $reference = trim((string) ($s['reference'] ?? '')) !== ''
            ? "<div class=\"muted small\">{$t['reference']} " . $this->e($s['reference']) . '</div>' : '';
        $notes = trim((string) ($s['notes'] ?? ''));
        $notesBlock = $notes !== ''
            ? "<h2>{$t['notes']}</h2><p class=\"note\">" . nl2br($this->e($notes)) . '</p>' : '';
        $customerBlock = $this->customerBlock($s, $t['taxId']);
        $footer = sprintf($t['footer'], $this->e($number));
        $totalHt = $this->dt((float) $s['subtotal_ht']);
        $totalTtc = $this->dt($total);
        $balanceText = $this->dt($balance);

        return <<<HTML
<!DOCTYPE html>
<html><head><meta charset="UTF-8"><style>{$css}</style></head><body>
{$band}
<div class="content">
{$cancelBanner}
<table class="kpis"><tr>
  <td class="kpi" style="width:30%"><div class="kpi-label">{$t['invoiceDate']}</div><div class="kpi-value">{$invoiceDate}</div></td>
  <td class="kpi" style="width:30%"><div class="kpi-label">{$t['dueDate']}</div><div class="kpi-value">{$dueDate}</div></td>
  <td class="{$balanceClass}" style="width:40%"><div class="kpi-label">{$t['balance']}</div><div class="kpi-value">{$balanceText}</div></td>
</tr></table>

<table class="cols"><tr>
  <td class="box" style="width:60%">
    <div class="kpi-label">{$t['billTo']}</div>
    {$customerBlock}
  </td>
  <td class="box" style="width:40%">
    <div class="kpi-label">{$t['payment']}</div>
    <div class="reason">{$paymentState}</div>
    {$reference}
  </td>
</tr></table>

<h2>{$t['lines']}</h2>
<table class="data"><thead><tr>
  <th>{$t['product']}</th><th class="num">{$t['qty']}</th><th class="num">{$t['unitPrice']}</th>
  <th class="num">{$t['vat']}</th><th class="num">{$t['amountHt']}</th>
</tr></thead><tbody>{$rows}</tbody></table>

<table class="totals">
  <tr><td>{$t['totalHt']}</td><td class="num">{$totalHt}</td></tr>
  {$vatRows}
  {$stampRow}
  <tr class="grand"><td>{$t['totalTtc']}</td><td class="num">{$totalTtc}</td></tr>
  {$paidRow}
</table>

{$notesBlock}

<div class="footer">{$footer}</div>
</div>
</body></html>
HTML;
    }
}
