<?php
namespace App\Controllers;
use App\Repositories\SaleRepository;
use App\Services\AuditService;
use App\Services\CreditNoteService;
use App\Services\InvoiceService;

class SaleController extends BaseController {
    public function index(): void {
        header('Content-Type: application/json');
        $claims = $this->authorize('view_sales');
        $search = $_GET['search'] ?? null;
        echo json_encode((new SaleRepository())->findAllByTenant($claims['tenant_id'], $search));
    }

    public function show(): void {
        header('Content-Type: application/json');
        $claims = $this->authorize('view_sales');
        $id = $_GET['id'] ?? '';

        $repo = new SaleRepository();
        $sale = $repo->findById($claims['tenant_id'], $id);

        if (!$sale) {
            http_response_code(404);
            echo json_encode(['error' => 'NOT_FOUND']);
            return;
        }

        echo json_encode([
            'sale' => $sale,
            'lines' => $repo->lines($id),
        ]);
    }

    public function store(): void {
        header('Content-Type: application/json');
        $claims = $this->authorize('manage_sales');
        $data = $this->getJsonBody();

        foreach (['customer_id', 'warehouse_id', 'lines'] as $field) {
            if (empty($data[$field])) {
                http_response_code(422);
                echo json_encode(['error' => 'FIELD_REQUIRED', 'field' => $field]);
                return;
            }
        }

        if (!is_array($data['lines']) || count($data['lines']) === 0) {
            http_response_code(422);
            echo json_encode(['error' => 'LINES_REQUIRED']);
            return;
        }

        try {
            $sale = (new SaleRepository())->create($claims['tenant_id'], $data);
            AuditService::log($claims['tenant_id'], $claims['user_id'], 'create_sale', 'sale', $sale['id'], ['total' => $sale['total']]);
            http_response_code(201);
            echo json_encode($sale);
        } catch (\Exception $e) {
            http_response_code(500);
            echo json_encode(['error' => 'SAVE_FAILED']);
        }
    }

    public function update(): void {
        header('Content-Type: application/json');
        $claims = $this->authorize('manage_sales');
        $data = $this->getJsonBody();

        if (empty($data['id']) || empty($data['lines'])) {
            http_response_code(422);
            echo json_encode(['error' => 'MISSING_FIELDS']);
            return;
        }

        $repo = new SaleRepository();
        $sale = $repo->findById($claims['tenant_id'], $data['id']);
        if (!$sale) {
            http_response_code(404);
            echo json_encode(['error' => 'NOT_FOUND']);
            return;
        }

        // A cancelled invoice is closed: it keeps its number and its lines.
        if (($sale['status'] ?? '') === 'cancelled') {
            http_response_code(409);
            echo json_encode(['error' => 'SALE_CANCELLED']);
            return;
        }

        // A confirmed invoice is locked: changing its lines, prices, customer,
        // warehouse or dates would rewrite its stock movements. Only the notes
        // change (POST /sales/notes); a mistake is fixed by Correct (cancel
        // with a credit note, then a new invoice).
        if (($sale['status'] ?? '') === 'confirmed') {
            http_response_code(409);
            echo json_encode(['error' => 'SALE_LOCKED']);
            return;
        }

        // Editing a sale that has payments would desynchronise the balance.
        if ($repo->hasPayments($data['id'])) {
            http_response_code(409);
            echo json_encode(['error' => 'SALE_HAS_PAYMENTS']);
            return;
        }

        try {
            $repo->update($claims['tenant_id'], $data['id'], $data);
            AuditService::log($claims['tenant_id'], $claims['user_id'], 'update_sale', 'sale', $data['id']);
            echo json_encode(['status' => 'updated']);
        } catch (\Exception $e) {
            http_response_code(500);
            echo json_encode(['error' => 'SAVE_FAILED']);
        }
    }

    /// The only change a confirmed sale accepts: its internal notes. They are
    /// not on the invoice's amounts and move no stock.
    public function notes(): void {
        header('Content-Type: application/json');
        $claims = $this->authorize('manage_sales');
        $data = $this->getJsonBody();

        if (empty($data['id'])) {
            http_response_code(422);
            echo json_encode(['error' => 'MISSING_FIELDS']);
            return;
        }

        $repo = new SaleRepository();
        $sale = $repo->findById($claims['tenant_id'], $data['id']);
        if (!$sale) {
            http_response_code(404);
            echo json_encode(['error' => 'NOT_FOUND']);
            return;
        }
        if (($sale['status'] ?? '') === 'cancelled') {
            http_response_code(409);
            echo json_encode(['error' => 'SALE_CANCELLED']);
            return;
        }

        $notes = trim((string) ($data['notes'] ?? ''));
        $repo->updateNotes($claims['tenant_id'], $data['id'], $notes === '' ? null : $notes);
        AuditService::log($claims['tenant_id'], $claims['user_id'], 'update_sale_notes', 'sale', $data['id']);
        echo json_encode(['status' => 'updated']);
    }

    /// The credit note of a cancelled sale, as a PDF (AV-YYYY-NNNN).
    public function creditNote(): void {
        $claims = $this->authorize('view_sales');
        $locale = ReportController::reportLanguage($_GET);
        $repo = new SaleRepository();
        $sale = $repo->findById($claims['tenant_id'], (string) ($_GET['id'] ?? ''));

        if (!$sale) {
            header('Content-Type: application/json');
            http_response_code(404);
            echo json_encode(['error' => 'NOT_FOUND']);
            return;
        }
        if (($sale['status'] ?? '') !== 'cancelled' || empty($sale['credit_note_number'])) {
            header('Content-Type: application/json');
            http_response_code(409);
            echo json_encode(['error' => 'NOT_CANCELLED']);
            return;
        }

        $pdf = (new CreditNoteService())->render(
            $repo->documentData($claims['tenant_id'], $sale['id']),
            $repo->lines($sale['id']),
            $locale,
        );
        $this->sendPdf($pdf, $sale['credit_note_number'] . '.pdf', $locale);
    }

    /// The invoice (facture, FAC-YYYY-NNNN) as a PDF: seller, customer, lines,
    /// VAT per rate, timbre fiscal, total, paid and balance. A cancelled
    /// invoice is still printable, marked cancelled with its credit note.
    public function invoice(): void {
        $claims = $this->authorize('view_sales');
        $locale = ReportController::reportLanguage($_GET);
        $repo = new SaleRepository();
        $sale = $repo->findById($claims['tenant_id'], (string) ($_GET['id'] ?? ''));

        if (!$sale) {
            header('Content-Type: application/json');
            http_response_code(404);
            echo json_encode(['error' => 'NOT_FOUND']);
            return;
        }
        if (($sale['status'] ?? '') === 'draft' || empty($sale['number'])) {
            header('Content-Type: application/json');
            http_response_code(409);
            echo json_encode(['error' => 'NOT_ISSUED']);
            return;
        }

        $pdf = (new InvoiceService())->render(
            $repo->documentData($claims['tenant_id'], $sale['id']),
            $repo->lines($sale['id']),
            $locale,
        );
        $this->sendPdf($pdf, $sale['number'] . '.pdf', $locale);
    }

    private function sendPdf(string $pdf, string $filename, string $locale): void {
        header('Content-Type: application/pdf');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        header('Content-Length: ' . strlen($pdf));
        header('Content-Language: ' . $locale);
        echo $pdf;
    }

    /// Cancel a confirmed sale (admin and finance only). There is no delete:
    /// an issued invoice number is never removed.
    public function cancel(): void {
        header('Content-Type: application/json');
        $claims = $this->authorize('cancel_sales');
        $data = $this->getJsonBody();

        $reason = trim((string) ($data['reason'] ?? ''));
        if (empty($data['id'])) {
            http_response_code(422);
            echo json_encode(['error' => 'MISSING_FIELDS']);
            return;
        }
        if (mb_strlen($reason) < 3) {
            http_response_code(422);
            echo json_encode(['error' => 'REASON_REQUIRED']);
            return;
        }

        $repo = new SaleRepository();
        $sale = $repo->findById($claims['tenant_id'], $data['id']);
        if (!$sale) {
            http_response_code(404);
            echo json_encode(['error' => 'NOT_FOUND']);
            return;
        }

        try {
            $creditNote = $repo->cancel($claims['tenant_id'], $data['id'], $claims['user_id'], $reason);
        } catch (\DomainException $e) {
            http_response_code(409);
            echo json_encode(['error' => $e->getMessage()]);
            return;
        } catch (\Throwable $e) {
            http_response_code(500);
            echo json_encode(['error' => 'CANCEL_FAILED']);
            return;
        }

        AuditService::log($claims['tenant_id'], $claims['user_id'], 'cancel_sale', 'sale', $data['id'], [
            'number' => $sale['number'], 'credit_note' => $creditNote,
            'total' => $sale['total'], 'reason' => $reason,
        ]);
        echo json_encode(['status' => 'cancelled', 'credit_note_number' => $creditNote]);
    }
}
