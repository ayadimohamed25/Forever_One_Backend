<?php
namespace App\Services;

use Dompdf\Dompdf;
use Dompdf\Options;

/// What the invoice and the credit note PDFs share: the seller header, the
/// director report's look (Inter, navy, slate, light borders), the amount and
/// date formats, and the rendering.
abstract class DocumentPdf {
    /// Seller labels, by language.
    private const SELLER = [
        'en' => ['taxId' => 'Tax ID:', 'rc' => 'Trade register:', 'phone' => 'Tel.'],
        'fr' => ['taxId' => 'Matricule fiscal :', 'rc' => 'RC :', 'phone' => 'Tél.'],
    ];

    protected string $locale = 'en';

    protected function pdf(string $html): string {
        $root = dirname(__DIR__, 2);
        $options = new Options();
        $options->set('isRemoteEnabled', false);
        $options->set('chroot', $root);
        $options->set('fontDir', $root . '/storage/fonts');
        $options->set('fontCache', $root . '/storage/fonts');
        $options->set('defaultFont', 'Inter');

        $dompdf = new Dompdf($options);
        $dompdf->loadHtml($html, 'UTF-8');
        $dompdf->setPaper('A4', 'portrait');
        $dompdf->render();
        return $dompdf->output();
    }

    protected function e(?string $v): string {
        return htmlspecialchars($v ?? '', ENT_QUOTES, 'UTF-8');
    }

    /// Same format as the app: 1 234.50 DT (no-break spaces).
    protected function dt(float $v): string {
        return number_format($v, 2, '.', "\u{00A0}") . "\u{00A0}DT";
    }

    protected function day(?string $v): string {
        return $v ? date('d/m/Y', strtotime($v)) : '—';
    }

    protected function rate(float $v): string {
        return rtrim(rtrim(number_format($v, 2, '.', ''), '0'), '.') . '&nbsp;%';
    }

    /// The top band: the seller (name, address, phone, matricule fiscal,
    /// registre de commerce) on the left, the document on the right.
    /// $company: name, address, phone, tax_id, trade_register.
    protected function sellerBand(array $company, string $title, string $number, string $dateLine): string {
        $l = self::SELLER[$this->locale] ?? self::SELLER['en'];
        $name = $this->e($company['name'] ?? 'Forever One');
        $lines = [];
        if (trim((string) ($company['address'] ?? '')) !== '') {
            $lines[] = $this->e($company['address']);
        }
        if (trim((string) ($company['phone'] ?? '')) !== '') {
            $lines[] = $l['phone'] . ' ' . $this->e($company['phone']);
        }
        $ids = [];
        if (trim((string) ($company['tax_id'] ?? '')) !== '') {
            $ids[] = $l['taxId'] . ' ' . $this->e($company['tax_id']);
        }
        if (trim((string) ($company['trade_register'] ?? '')) !== '') {
            $ids[] = $l['rc'] . ' ' . $this->e($company['trade_register']);
        }
        if ($ids) $lines[] = implode(' · ', $ids);
        $details = $lines ? '<div class="seller">' . implode('<br>', $lines) . '</div>' : '';

        return <<<HTML
<div class="band">
  <table><tr>
    <td style="width:50px; vertical-align:top"><div class="logo">&#8734;</div></td>
    <td style="vertical-align:top">
      <div class="brand">{$name}</div>
      {$details}
    </td>
    <td style="text-align:right; vertical-align:top; width:34%">
      <div class="doc-title">{$this->e($title)}</div>
      <div class="doc-number">{$this->e($number)}</div>
      <div class="band-sub">{$dateLine}</div>
    </td>
  </tr></table>
</div>
HTML;
    }

    /// The seller columns of a row from SaleRepository::documentData.
    protected static function company(array $s): array {
        return [
            'name' => $s['company_name'] ?? null,
            'address' => $s['company_address'] ?? null,
            'phone' => $s['company_phone'] ?? null,
            'tax_id' => $s['company_tax_id'] ?? null,
            'trade_register' => $s['company_trade_register'] ?? null,
        ];
    }

    /// Customer name, address, and the matricule fiscal when it is a company.
    protected function customerBlock(array $s, string $taxIdLabel): string {
        $out = '<div class="party">' . $this->e($s['customer_name'] ?? '') . '</div>';
        if (trim((string) ($s['customer_address'] ?? '')) !== '') {
            $out .= '<div class="muted">' . $this->e($s['customer_address']) . '</div>';
        }
        $taxId = trim((string) ($s['customer_tax_id'] ?? ''));
        if ($taxId !== '' && ($s['customer_type'] ?? 'company') === 'company') {
            $out .= '<div class="muted">' . $taxIdLabel . ' ' . $this->e($taxId) . '</div>';
        }
        return $out;
    }

    protected function css(): string {
        return ReportService::css() . <<<'CSS'

.seller { font-size: 9.5px; color: #64748B; margin-top: 4px; line-height: 1.5; }
.doc-title { font-size: 10px; font-weight: 600; color: #64748B; text-transform: uppercase; letter-spacing: 0.6px; }
.doc-number { font-size: 17px; font-weight: bold; color: #0F172A; margin-top: 2px; }
.cols { width: 100%; border-collapse: separate; border-spacing: 8px 0; margin: 14px -8px 0 -8px; }
.box { border: 1px solid #E2E8F0; border-radius: 8px; padding: 11px 13px; vertical-align: top; }
.party { font-size: 13px; font-weight: 600; margin-top: 6px; }
.reason { font-size: 12px; margin-top: 6px; }
.small { font-size: 9.5px; margin-top: 6px; }
.totals { width: 50%; margin: 12px 0 0 50%; border-collapse: collapse; }
.totals td { padding: 6px 10px; font-size: 11px; border-bottom: 1px solid #E2E8F0; }
.totals tr.grand td { font-size: 13px; font-weight: bold; background: #F8FAFC; }
.totals tr.sub td { color: #64748B; font-size: 10px; padding-top: 3px; padding-bottom: 3px; }
.totals tr.balance td { font-size: 13px; font-weight: bold; border-bottom: none; }
.stamp { margin: 0 0 14px 0; padding: 9px 13px; border: 1px solid #FECACA; background: #FEF2F2;
         color: #991B1B; border-radius: 8px; font-size: 11px; font-weight: 600; }
CSS;
    }
}
