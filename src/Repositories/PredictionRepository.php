<?php
namespace App\Repositories;
use App\Config\Database;

class PredictionRepository {
    public function stockForecast(string $tenantId): array {
        $pdo = Database::connect();

        $stmt = $pdo->prepare(
            "SELECT p.id, p.name, p.min_threshold,
                    COALESCE(SUM(CASE WHEN sm.type IN ('in','return') THEN sm.quantity
                                      WHEN sm.type='out' THEN -sm.quantity ELSE 0 END), 0) as current_stock
             FROM products p
             LEFT JOIN stock_movements sm ON sm.product_id = p.id
             WHERE p.tenant_id = ?
             GROUP BY p.id, p.name, p.min_threshold"
        );
        $stmt->execute([$tenantId]);
        $products = $stmt->fetchAll(\PDO::FETCH_ASSOC);

        $results = [];
        foreach ($products as $p) {
            // Average daily sales over the last 30 days
            $stmt = $pdo->prepare(
                "SELECT COALESCE(SUM(sl.quantity), 0) as sold,
                        GREATEST(DATEDIFF(NOW(), MIN(s.created_at)), 1) as days_span
                 FROM sale_lines sl
                 JOIN sales s ON s.id = sl.sale_id
                 WHERE s.tenant_id = ? AND s.status <> 'cancelled' AND sl.product_id = ?
                   AND s.created_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)"
            );
            $stmt->execute([$tenantId, $p['id']]);
            $sales = $stmt->fetch(\PDO::FETCH_ASSOC);

            $dailyRate = $sales['sold'] > 0 ? $sales['sold'] / $sales['days_span'] : 0;
            $daysOfCoverage = $dailyRate > 0 ? floor($p['current_stock'] / $dailyRate) : null;

            // Suggest ordering enough for 30 days plus the safety threshold
            $suggestedOrder = $dailyRate > 0
                ? max(0, ceil(($dailyRate * 30) + $p['min_threshold'] - $p['current_stock']))
                : 0;

            $urgency = 'ok';
            if ($p['current_stock'] <= $p['min_threshold']) {
                $urgency = 'critical';
            } elseif ($daysOfCoverage !== null && $daysOfCoverage <= 7) {
                $urgency = 'warning';
            }
            // An OK product needs no order yet: suggesting one ("to order
            // +119" next to "OK") contradicted the status.
            if ($urgency === 'ok') {
                $suggestedOrder = 0;
            }

            $results[] = [
                'product_id' => $p['id'],
                'name' => $p['name'],
                'current_stock' => (int) $p['current_stock'],
                'min_threshold' => (int) $p['min_threshold'],
                'daily_sales_rate' => round($dailyRate, 2),
                'days_of_coverage' => $daysOfCoverage,
                'suggested_order' => (int) $suggestedOrder,
                'urgency' => $urgency,
            ];
        }

        // Most urgent first
        usort($results, function ($a, $b) {
            $order = ['critical' => 0, 'warning' => 1, 'ok' => 2];
            return $order[$a['urgency']] <=> $order[$b['urgency']];
        });

        return $results;
    }

    public function dormantProducts(string $tenantId, int $days = 30): array {
        $pdo = Database::connect();
        $stmt = $pdo->prepare(
            "SELECT p.id, p.name,
                    MAX(s.created_at) as last_sale,
                    COALESCE(DATEDIFF(NOW(), MAX(s.created_at)), 9999) as days_since_sale
             FROM products p
             LEFT JOIN sale_lines sl ON sl.product_id = p.id
             LEFT JOIN sales s ON s.id = sl.sale_id AND s.tenant_id = ? AND s.status <> 'cancelled'
             WHERE p.tenant_id = ?
             GROUP BY p.id, p.name
             HAVING days_since_sale >= ?
             ORDER BY days_since_sale DESC"
        );
        
        $stmt->execute([$tenantId, $tenantId, $days]);
        $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);

        return array_map(function ($r) {
            $neverSold = $r['last_sale'] === null;
            return [
                'id' => $r['id'],
                'name' => $r['name'],
                'last_sale' => $r['last_sale'],
                'days_since_sale' => $neverSold ? null : (int) $r['days_since_sale'],
                'never_sold' => $neverSold,
            ];
        }, $rows);
    }

    /// Ranks customers to follow up (0–100). Returns facts rather than a
    /// sentence, so the app and the PDF can phrase the reason in the user's
    /// language instead of hard-coded French.
    ///
    /// How the score is made (see score()): what is LATE counts most, what is
    /// merely unpaid but not due yet counts very little.
    public function customerScoring(string $tenantId): array {
        $pdo = Database::connect();
        // One row per customer. "Overdue" = an invoice past its due date with
        // something left to pay; days late counts from that due date.
        $stmt = $pdo->prepare(
            "SELECT c.id, c.name, c.phone, c.credit_limit,
                    COALESCE(SUM(CASE WHEN s.status <> 'cancelled' THEN s.total END), 0) as total_sales,
                    COALESCE((SELECT SUM(pay.amount) FROM payments pay
                              JOIN sales s2 ON s2.id = pay.sale_id
                              WHERE s2.customer_id = c.id), 0) as total_paid,
                    MAX(CASE WHEN s.status <> 'cancelled' THEN s.created_at END) as last_purchase,
                    COALESCE(DATEDIFF(NOW(), MAX(CASE WHEN s.status <> 'cancelled' THEN s.created_at END)), 9999) as days_since_purchase,
                    (SELECT COUNT(*) FROM sales s7
                     WHERE s7.customer_id = c.id AND s7.status <> 'cancelled' AND s7.due_date < CURDATE()
                       AND s7.total - COALESCE((SELECT SUM(p7.amount) FROM payments p7
                                                WHERE p7.sale_id = s7.id), 0) > 0.009) as overdue_count,
                    COALESCE((SELECT SUM(s8.total - COALESCE((SELECT SUM(p8.amount) FROM payments p8
                                                              WHERE p8.sale_id = s8.id), 0))
                              FROM sales s8
                              WHERE s8.customer_id = c.id AND s8.status <> 'cancelled' AND s8.due_date < CURDATE()
                                AND s8.total - COALESCE((SELECT SUM(p9.amount) FROM payments p9
                                                         WHERE p9.sale_id = s8.id), 0) > 0.009), 0) as overdue_amount,
                    COALESCE((SELECT MAX(DATEDIFF(CURDATE(), s10.due_date))
                              FROM sales s10
                              WHERE s10.customer_id = c.id AND s10.status <> 'cancelled' AND s10.due_date < CURDATE()
                                AND s10.total - COALESCE((SELECT SUM(p10.amount) FROM payments p10
                                                          WHERE p10.sale_id = s10.id), 0) > 0.009), 0) as max_days_late
             FROM customers c
             LEFT JOIN sales s ON s.customer_id = c.id
             WHERE c.tenant_id = ?
             GROUP BY c.id, c.name, c.phone, c.credit_limit"
        );
        $stmt->execute([$tenantId]);
        $customers = $stmt->fetchAll(\PDO::FETCH_ASSOC);

        $results = [];
        foreach ($customers as $c) {
            $balance = (float) $c['total_sales'] - (float) $c['total_paid'];
            $daysSince = (int) $c['days_since_purchase'];
            $creditLimit = (float) $c['credit_limit'];
            $neverPurchased = $daysSince >= 9999;
            $overLimit = $creditLimit > 0 && $balance > $creditLimit;
            $overdueAmount = (float) $c['overdue_amount'];
            $daysLate = (int) $c['max_days_late'];

            $results[] = [
                'customer_id' => $c['id'],
                'name' => $c['name'],
                'phone' => $c['phone'],
                'balance' => round($balance, 2),
                'credit_limit' => round($creditLimit, 2),
                'days_since_purchase' => $neverPurchased ? null : $daysSince,
                'never_purchased' => $neverPurchased,
                'over_credit_limit' => $overLimit,
                'overdue_count' => (int) $c['overdue_count'],
                'overdue_amount' => round($overdueAmount, 2),
                'days_late' => $daysLate,
                'score' => self::score($balance, $creditLimit, $overdueAmount, $daysLate,
                    $neverPurchased ? null : $daysSince),
            ];
        }

        // Highest score first; the larger debt breaks a tie.
        usort($results, fn($a, $b) => [$b['score'], $b['balance']] <=> [$a['score'], $a['balance']]);
        return $results;
    }

    /// The follow-up score, 0–100, from six things:
    ///   up to 40  the overdue amount (500 DT or more overdue = all 40)
    ///   up to 30  how late the oldest overdue invoice is (60 days or more = all 30)
    ///   15        the customer owes more than their credit limit (when one is set)
    ///   up to 10  the whole unpaid balance against the credit limit (only with a limit)
    ///   up to 10  no purchase for a while (31–60 days: 5, over 60 or never: 10)
    ///   up to 5   unpaid money that is not due yet (500 DT or more = all 5)
    /// A fresh invoice that is not due yet therefore ranks low: a customer who
    /// bought today and owes 1.87 DT scores 0, and any real overdue debt scores
    /// above even a large invoice that is still within its terms.
    public static function score(
        float $balance, float $creditLimit, float $overdueAmount, int $daysLate, ?int $daysSincePurchase
    ): int {
        $score = 0.0;
        if ($overdueAmount > 0.009) {
            $score += min(40, $overdueAmount / 500 * 40);
            $score += min(30, $daysLate / 60 * 30);
        }
        $notDue = max(0.0, $balance - $overdueAmount);
        $score += min(5, $notDue / 500 * 5);
        if ($creditLimit > 0 && $balance > 0) {
            $score += min(10, $balance / $creditLimit * 10);
            if ($balance > $creditLimit) $score += 15;
        }
        if ($daysSincePurchase === null || $daysSincePurchase > 60) {
            $score += 10;
        } elseif ($daysSincePurchase > 30) {
            $score += 5;
        }
        return (int) round(min(100, $score));
    }
}
