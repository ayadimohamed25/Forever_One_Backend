<?php
namespace App\Controllers;
use App\Repositories\ProductRepository;
use App\Services\AuditService;

class ProductController extends BaseController {
    /// What a product shows to [$role]: cost, the default supplier and the
    /// purchase unit belong to the roles that manage products (the owner's
    /// margin is not for the sales counter).
    private static function forRole(array $product, string $role): array {
        if (!\App\Core\Permissions::can($role, 'manage_products')) {
            unset($product['cost'], $product['default_supplier_id'], $product['supplier_name'],
                  $product['purchase_unit'], $product['units_per_purchase']);
        }
        return $product;
    }

    public function index(): void {
        header('Content-Type: application/json');
        $claims = $this->authorize('view_products');

        $products = (new ProductRepository())->findAllByTenant(
            $claims['tenant_id'],
            $_GET['search'] ?? null,
            $_GET['category_id'] ?? null,
            isset($_GET['active_only']) && $_GET['active_only'] === '1'
        );

        echo json_encode(array_map(fn($p) => self::forRole($p, $claims['role'] ?? ''), $products));
    }

    public function show(): void {
        header('Content-Type: application/json');
        $claims = $this->authorize('view_products');
        $id = $_GET['id'] ?? '';

        $repo = new ProductRepository();
        $product = $repo->findById($claims['tenant_id'], $id);

        if (!$product) {
            http_response_code(404);
            echo json_encode(['error' => 'NOT_FOUND']);
            return;
        }

        echo json_encode([
            'product' => self::forRole($product, $claims['role'] ?? ''),
            'stock_history' => $repo->stockHistory($claims['tenant_id'], $id),
        ]);
    }

    public function store(): void {
        header('Content-Type: application/json');
        $claims = $this->authorize('manage_products');
        $data = $this->getJsonBody();

        if (empty($data['name'])) {
            http_response_code(422);
            echo json_encode(['error' => 'NAME_REQUIRED']);
            return;
        }

        if (trim((string) ($data['sku'] ?? '')) !== ''
            && (new ProductRepository())->skuTaken($claims['tenant_id'], $data['sku'])) {
            http_response_code(409);
            echo json_encode(['error' => 'SKU_TAKEN']);
            return;
        }

        $product = (new ProductRepository())->create($claims['tenant_id'], $data);
        AuditService::log($claims['tenant_id'], $claims['user_id'], 'create_product', 'product', $product['id'], ['name' => $data['name']]);

        http_response_code(201);
        echo json_encode($product);
    }

    public function update(): void {
        header('Content-Type: application/json');
        $claims = $this->authorize('manage_products');
        $data = $this->getJsonBody();

        if (empty($data['id']) || empty($data['name'])) {
            http_response_code(422);
            echo json_encode(['error' => 'MISSING_FIELDS']);
            return;
        }

        $repo = new ProductRepository();
        if (!$repo->findById($claims['tenant_id'], $data['id'])) {
            http_response_code(404);
            echo json_encode(['error' => 'NOT_FOUND']);
            return;
        }

        if (trim((string) ($data['sku'] ?? '')) !== ''
            && $repo->skuTaken($claims['tenant_id'], $data['sku'], $data['id'])) {
            http_response_code(409);
            echo json_encode(['error' => 'SKU_TAKEN']);
            return;
        }

        $repo->update($claims['tenant_id'], $data['id'], $data);
        AuditService::log($claims['tenant_id'], $claims['user_id'], 'update_product', 'product', $data['id'], ['name' => $data['name']]);

        echo json_encode(['status' => 'updated']);
    }

    public function destroy(): void {
        header('Content-Type: application/json');
        $claims = $this->authorize('manage_products');
        $data = $this->getJsonBody();

        if (empty($data['id'])) {
            http_response_code(422);
            echo json_encode(['error' => 'MISSING_FIELDS']);
            return;
        }

        $repo = new ProductRepository();
        $product = $repo->findById($claims['tenant_id'], $data['id']);
        if (!$product) {
            http_response_code(404);
            echo json_encode(['error' => 'NOT_FOUND']);
            return;
        }

        if (!$repo->canDelete($claims['tenant_id'], $data['id'])) {
            http_response_code(409);
            echo json_encode(['error' => 'PRODUCT_IN_USE']);
            return;
        }

        $repo->delete($claims['tenant_id'], $data['id']);
        AuditService::log($claims['tenant_id'], $claims['user_id'], 'delete_product', 'product', $data['id'], ['name' => $product['name']]);

        echo json_encode(['status' => 'deleted']);
    }
}