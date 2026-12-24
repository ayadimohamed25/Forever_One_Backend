<?php
namespace App\Controllers;
use App\Repositories\PurchaseRepository;
use App\Services\AuditService;


class PurchaseController extends BaseController {
       public function index(): void {
        header('Content-Type: application/json');
        $claims = $this->authorize('view_purchases');
        $search = $_GET['search'] ?? null;
        echo json_encode((new PurchaseRepository())->findAllByTenant($claims['tenant_id'], $search));
    }

    public function show(): void {
        header('Content-Type: application/json');
        $claims = $this->authorize('view_purchases');
        $id = $_GET['id'] ?? '';

        $repo = new PurchaseRepository();
        $purchase = $repo->findById($claims['tenant_id'], $id);

        if (!$purchase) {
            http_response_code(404);
            echo json_encode(['error' => 'NOT_FOUND']);
            return;
        }

        echo json_encode([
            'purchase' => $purchase,
            'lines' => $repo->lines($id),
        ]);
    }

    public function update(): void {
        header('Content-Type: application/json');
        $claims = $this->authorize('manage_purchases');
        $data = $this->getJsonBody();

        if (empty($data['id']) || empty($data['lines'])) {
            http_response_code(422);
            echo json_encode(['error' => 'MISSING_FIELDS']);
            return;
        }

        $repo = new PurchaseRepository();
        $purchase = $repo->findById($claims['tenant_id'], $data['id']);
        if (!$purchase) {
            http_response_code(404);
            echo json_encode(['error' => 'NOT_FOUND']);
            return;
        }

        if (($purchase['status'] ?? '') === 'cancelled') {
            http_response_code(409);
            echo json_encode(['error' => 'PURCHASE_CANCELLED']);
            return;
        }

        // A received purchase is locked: changing it would rewrite the stock
        // movements it brought in. Only the notes change (POST
        // /purchases/notes); a mistake is fixed by Correct (cancel, then a
        // new purchase).
        if (($purchase['status'] ?? '') === 'received') {
            http_response_code(409);
            echo json_encode(['error' => 'PURCHASE_LOCKED']);
            return;
        }

        if ($repo->hasPayments($data['id'])) {
            http_response_code(409);
            echo json_encode(['error' => 'PURCHASE_HAS_PAYMENTS']);
            return;
        }

        try {
            $repo->update($claims['tenant_id'], $data['id'], $data);
            AuditService::log($claims['tenant_id'], $claims['user_id'], 'update_purchase', 'purchase', $data['id']);
            echo json_encode(['status' => 'updated']);
        } catch (\Exception $e) {
            http_response_code(500);
            echo json_encode(['error' => 'SAVE_FAILED']);
        }
    }

    /// The only change a received purchase accepts: its notes.
    public function notes(): void {
        header('Content-Type: application/json');
        $claims = $this->authorize('manage_purchases');
        $data = $this->getJsonBody();

        if (empty($data['id'])) {
            http_response_code(422);
            echo json_encode(['error' => 'MISSING_FIELDS']);
            return;
        }

        $repo = new PurchaseRepository();
        $purchase = $repo->findById($claims['tenant_id'], $data['id']);
        if (!$purchase) {
            http_response_code(404);
            echo json_encode(['error' => 'NOT_FOUND']);
            return;
        }
        if (($purchase['status'] ?? '') === 'cancelled') {
            http_response_code(409);
            echo json_encode(['error' => 'PURCHASE_CANCELLED']);
            return;
        }

        $notes = trim((string) ($data['notes'] ?? ''));
        $repo->updateNotes($claims['tenant_id'], $data['id'], $notes === '' ? null : $notes);
        AuditService::log($claims['tenant_id'], $claims['user_id'], 'update_purchase_notes', 'purchase', $data['id']);
        echo json_encode(['status' => 'updated']);
    }

    /// Cancel a purchase (admin and finance only). There is no delete.
    public function cancel(): void {
        header('Content-Type: application/json');
        $claims = $this->authorize('cancel_purchases');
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

        try {
            $purchase = (new PurchaseRepository())->cancel($claims['tenant_id'], $data['id'], $claims['user_id'], $reason);
        } catch (\DomainException $e) {
            http_response_code($e->getMessage() === 'NOT_FOUND' ? 404 : 409);
            echo json_encode(['error' => $e->getMessage()]);
            return;
        } catch (\Throwable $e) {
            http_response_code(500);
            echo json_encode(['error' => 'CANCEL_FAILED']);
            return;
        }

        AuditService::log($claims['tenant_id'], $claims['user_id'], 'cancel_purchase', 'purchase', $data['id'], [
            'number' => $purchase['number'], 'total' => $purchase['total'], 'reason' => $reason,
        ]);
        echo json_encode(['status' => 'cancelled']);
    }

    public function store(): void {
        header('Content-Type: application/json');
        $claims = $this->authorize('manage_purchases');
        $data = $this->getJsonBody();

        foreach (['supplier_id', 'warehouse_id', 'lines'] as $field) {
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
            $purchase = (new PurchaseRepository())->create($claims['tenant_id'], $data);
            AuditService::log($claims['tenant_id'], $claims['user_id'], 'create_purchase', 'purchase', $purchase['id'], ['total' => $purchase['total']]);
            http_response_code(201);
            echo json_encode($purchase);
        } catch (\Exception $e) {
            http_response_code(500);
            echo json_encode(['error' => 'SAVE_FAILED']);
        }
    }
    public function receive(): void {
        header('Content-Type: application/json');
        $claims = $this->authorize('manage_purchases');
        $data = $this->getJsonBody();

        if (empty($data['id'])) {
            http_response_code(422);
            echo json_encode(['error' => 'MISSING_FIELDS']);
            return;
        }

        $ok = (new PurchaseRepository())->markReceived(
            $claims['tenant_id'],
            $data['id'],
            $data['received_date'] ?? null
        );

        if (!$ok) {
            http_response_code(409);
            echo json_encode(['error' => 'PURCHASE_ALREADY_RECEIVED']);
            return;
        }

        AuditService::log($claims['tenant_id'], $claims['user_id'], 'receive_purchase', 'purchase', $data['id']);
        echo json_encode(['status' => 'received']);
    }
}