<?php
namespace App\Controllers;

use App\Core\Permissions;
use App\Repositories\NotificationRepository;

/// GET /notifications: the active alerts the signed-in user is allowed to
/// see. In-app only (the bell badge and the Notifications screen).
class NotificationController extends BaseController {
    /// Which permission unlocks each notification type: the one needed to act
    /// on it (a payment alert opens the payment form, a late delivery opens
    /// the order), so nobody gets an alert they cannot open.
    public const TYPE_PERMISSION = [
        'out_of_stock' => 'view_products',
        'low_stock' => 'view_products',
        'overdue_payment' => 'manage_payments',
        'credit_exceeded' => 'view_customers',
        'supplier_payment_due' => ['view_purchases', 'manage_payments'],
        'pending_delivery' => 'manage_purchases',
    ];

    public function index(): void {
        header('Content-Type: application/json');
        $claims = $this->authenticate();
        $role = $claims['role'] ?? '';

        $allowed = self::typesFor($role);

        echo json_encode((new NotificationRepository())->forTenant($claims['tenant_id'], $allowed));
    }

    /// The notification types [$role] may receive; a type needing several
    /// permissions needs all of them.
    public static function typesFor(string $role): array {
        $allowed = [];
        foreach (self::TYPE_PERMISSION as $type => $needs) {
            foreach ((array) $needs as $permission) {
                if (!Permissions::can($role, $permission)) continue 2;
            }
            $allowed[] = $type;
        }
        return $allowed;
    }
}
