<?php
namespace App\Controllers;
use App\Repositories\PaymentRepository;
use App\Services\AuditService;

class PaymentController extends BaseController {
    public function store(): void {
        header('Content-Type: application/json');
        $claims = $this->authorize('manage_payments');
        $data = $this->getJsonBody();

        if (empty($data['amount']) || (empty($data['sale_id']) && empty($data['purchase_id']))) {
            http_response_code(422);
            echo json_encode(['error' => 'MISSING_FIELDS']);
            return;
        }
        if (!empty($data['sale_id']) && !empty($data['purchase_id'])) {
            http_response_code(422);
            echo json_encode(['error' => 'INVALID_PAYMENT_TARGET']);
            return;
        }

        // Nothing is paid against a cancelled sale or purchase.
        $table = !empty($data['sale_id']) ? 'sales' : 'purchases';
        $target = $data['sale_id'] ?? $data['purchase_id'];
        $st = \App\Config\Database::connect()->prepare("SELECT status FROM $table WHERE id = ? AND tenant_id = ?");
        $st->execute([$target, $claims['tenant_id']]);
        if ($st->fetchColumn() === 'cancelled') {
            http_response_code(409);
            echo json_encode(['error' => 'DOCUMENT_CANCELLED']);
            return;
        }

        $repo = new PaymentRepository();
        $payment = $repo->create($claims['tenant_id'], $data);
        AuditService::log($claims['tenant_id'], $claims['user_id'], 'record_payment', 'payment', $payment['id'], ['amount' => $data['amount']]);

        $balance = !empty($data['sale_id'])
            ? $repo->getSaleBalance($claims['tenant_id'], $data['sale_id'])
            : $repo->getPurchaseBalance($claims['tenant_id'], $data['purchase_id']);

        http_response_code(201);
        echo json_encode(['payment' => $payment, 'balance' => $balance]);
    }

    public function saleBalance(): void {
        header('Content-Type: application/json');
        $claims = $this->authorize('manage_payments');
        $saleId = $_GET['sale_id'] ?? '';
        echo json_encode((new PaymentRepository())->getSaleBalance($claims['tenant_id'], $saleId));
    }

    public function purchaseBalance(): void {
        header('Content-Type: application/json');
        $claims = $this->authorize('manage_payments');
        $purchaseId = $_GET['purchase_id'] ?? '';
        echo json_encode((new PaymentRepository())->getPurchaseBalance($claims['tenant_id'], $purchaseId));
    }
}