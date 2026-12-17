<?php
namespace App\Controllers;
use App\Repositories\WarehouseRepository;
use App\Services\AuditService;

class WarehouseController extends BaseController {
    public function index(): void {
        header('Content-Type: application/json');
        $claims = $this->authorize('view_warehouses');
        $search = $_GET['search'] ?? null;
        $rows = (new WarehouseRepository())->findAllByTenant($claims['tenant_id'], $search);

        // view_warehouses alone (the sales rep, who picks a warehouse in New
        // sale) gets the list of names; contents and value need
        // view_warehouse_stock.
        if (!\App\Core\Permissions::can($claims['role'] ?? '', 'view_warehouse_stock')) {
            $rows = array_map(fn($w) => [
                'id' => $w['id'],
                'name' => $w['name'],
                'is_active' => $w['is_active'],
            ], $rows);
        }
        echo json_encode($rows);
    }

    public function store(): void {
        header('Content-Type: application/json');
        $claims = $this->authorize('manage_warehouses');
        $data = $this->getJsonBody();

        if (empty($data['name'])) {
            http_response_code(422);
            echo json_encode(['error' => 'NAME_REQUIRED']);
            return;
        }

        $warehouse = (new WarehouseRepository())->create($claims['tenant_id'], $data);
        AuditService::log($claims['tenant_id'], $claims['user_id'], 'create_warehouse', 'warehouse', $warehouse['id'], ['name' => $data['name']]);

        http_response_code(201);
        echo json_encode($warehouse);
    }

    public function update(): void {
        header('Content-Type: application/json');
        $claims = $this->authorize('manage_warehouses');
        $data = $this->getJsonBody();

        if (empty($data['id']) || empty($data['name'])) {
            http_response_code(422);
            echo json_encode(['error' => 'MISSING_FIELDS']);
            return;
        }

        $repo = new WarehouseRepository();
        if (!$repo->findById($claims['tenant_id'], $data['id'])) {
            http_response_code(404);
            echo json_encode(['error' => 'NOT_FOUND']);
            return;
        }

        $repo->update($claims['tenant_id'], $data['id'], $data);
        AuditService::log($claims['tenant_id'], $claims['user_id'], 'update_warehouse', 'warehouse', $data['id'], ['name' => $data['name']]);

        echo json_encode(['status' => 'updated']);
    }

    public function destroy(): void {
        header('Content-Type: application/json');
        $claims = $this->authorize('manage_warehouses');
        $data = $this->getJsonBody();

        if (empty($data['id'])) {
            http_response_code(422);
            echo json_encode(['error' => 'MISSING_FIELDS']);
            return;
        }

        $repo = new WarehouseRepository();
        $warehouse = $repo->findById($claims['tenant_id'], $data['id']);
        if (!$warehouse) {
            http_response_code(404);
            echo json_encode(['error' => 'NOT_FOUND']);
            return;
        }

        if (!$repo->canDelete($claims['tenant_id'], $data['id'])) {
            http_response_code(409);
            echo json_encode(['error' => 'WAREHOUSE_IN_USE']);
            return;
        }

        $repo->delete($claims['tenant_id'], $data['id']);
        AuditService::log($claims['tenant_id'], $claims['user_id'], 'delete_warehouse', 'warehouse', $data['id'], ['name' => $warehouse['name']]);

        echo json_encode(['status' => 'deleted']);
    }
}