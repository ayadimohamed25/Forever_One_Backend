<?php
namespace App\Controllers;
use App\Repositories\StockMovementRepository;
use App\Services\AuditService;

class StockController extends BaseController {
    public function storeMovement(): void {
        header('Content-Type: application/json');
        $claims = $this->authorize('manage_stock');
        $data = $this->getJsonBody();

        foreach (['product_id', 'warehouse_id', 'type', 'quantity'] as $field) {
            if (!isset($data[$field]) || $data[$field] === '') {
                http_response_code(422);
                echo json_encode(['error' => 'FIELD_REQUIRED', 'field' => $field]);
                return;
            }
        }

        $repo = new StockMovementRepository();
        $movement = $repo->create($claims['tenant_id'], $data);
        AuditService::log($claims['tenant_id'], $claims['user_id'], 'stock_movement', 'stock_movement', $movement['id'], ['type' => $data['type'], 'quantity' => $data['quantity']]);
        $currentStock = $repo->currentStock($claims['tenant_id'], $data['product_id'], $data['warehouse_id']);

        http_response_code(201);
        echo json_encode(['movement' => $movement, 'current_stock' => $currentStock]);
    }

    public function listMovements(): void {
        header('Content-Type: application/json');
        $claims = $this->authorize('manage_stock');
        $repo = new StockMovementRepository();
        echo json_encode(['movements' => $repo->recent($claims['tenant_id'])]);
    }
}
