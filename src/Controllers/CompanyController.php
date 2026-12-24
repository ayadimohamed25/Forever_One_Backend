<?php
namespace App\Controllers;
use App\Repositories\CompanyRepository;
use App\Services\AuditService;

/// Settings > Company (admin only): the seller's name, address, phone,
/// matricule fiscal and registre de commerce, printed on every invoice.
class CompanyController extends BaseController {
    public function show(): void {
        header('Content-Type: application/json');
        $claims = $this->authorize('manage_company');
        echo json_encode((new CompanyRepository())->find($claims['tenant_id']));
    }

    public function update(): void {
        header('Content-Type: application/json');
        $claims = $this->authorize('manage_company');
        $data = $this->getJsonBody();

        if (trim((string) ($data['name'] ?? '')) === '') {
            http_response_code(422);
            echo json_encode(['error' => 'NAME_REQUIRED']);
            return;
        }

        $repo = new CompanyRepository();
        $repo->update($claims['tenant_id'], $data);
        AuditService::log($claims['tenant_id'], $claims['user_id'], 'update_company', 'company', $claims['tenant_id']);
        echo json_encode($repo->find($claims['tenant_id']));
    }
}
