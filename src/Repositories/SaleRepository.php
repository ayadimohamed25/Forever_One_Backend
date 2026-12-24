<?php
namespace App\Repositories;
use App\Config\Database;
use App\Core\Uuid;
use App\Services\NumberService;

class SaleRepository {
    /// Timbre fiscal (Tunisia): 1.000 DT on an invoice that carries it, part
    /// of the total incl. VAT and of the balance, never of the revenue excl.
    /// VAT. Each sale stores 1.000 or 0 (see stampDutyFor).
    public const STAMP_DUTY = 1.000;

    /// The timbre a new sale carries. `stamp_duty` in the request (true or
    /// false, 1 or 0) is the user's choice; left out, a company customer
    /// gets it and an individual (walk-in) does not.
    public static function stampDutyFor(\PDO $pdo, array $data): float {
        if (array_key_exists('stamp_duty', $data) && $data['stamp_duty'] !== null) {
            $v = $data['stamp_duty'];
            $on = is_bool($v) ? $v : (is_numeric($v) ? (float) $v > 0 : in_array(strtolower((string) $v), ['true', 'yes', 'on'], true));
            return $on ? self::STAMP_DUTY : 0.0;
        }
        $stmt = $pdo->prepare('SELECT customer_type FROM customers WHERE id = ?');
        $stmt->execute([$data['customer_id']]);
        return $stmt->fetchColumn() === 'individual' ? 0.0 : self::STAMP_DUTY;
    }

    public function findAllByTenant(string $tenantId, ?string $search = null): array {
        $pdo = Database::connect();

        $sql = 'SELECT s.*, c.name as customer_name,
                       COALESCE((SELECT SUM(p.amount) FROM payments p WHERE p.sale_id = s.id), 0) AS paid
                FROM sales s JOIN customers c ON c.id = s.customer_id
                WHERE s.tenant_id = ?';
        $params = [$tenantId];

        if ($search !== null && trim($search) !== '') {
            $sql .= ' AND (c.name LIKE ? OR s.reference LIKE ? OR s.number LIKE ?)';
            $like = '%' . trim($search) . '%';
            $params[] = $like;
            $params[] = $like;
            $params[] = $like;
        }

        $sql .= ' ORDER BY s.created_at DESC';

        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }

    public function findById(string $tenantId, string $id): ?array {
        $pdo = Database::connect();
        $stmt = $pdo->prepare(
            'SELECT s.*, c.name as customer_name,
                    COALESCE((SELECT SUM(p.amount) FROM payments p WHERE p.sale_id = s.id), 0) AS paid
             FROM sales s JOIN customers c ON c.id = s.customer_id
             WHERE s.tenant_id = ? AND s.id = ?'
        );
        $stmt->execute([$tenantId, $id]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    public function lines(string $saleId): array {
        $pdo = Database::connect();
        $stmt = $pdo->prepare(
            'SELECT sl.*, p.name AS product_name
             FROM sale_lines sl
             JOIN products p ON p.id = sl.product_id
             WHERE sl.sale_id = ?'
        );
        $stmt->execute([$saleId]);
        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }

    /// A sale with payments recorded against it is never deleted or edited —
    /// that would orphan the payment records.
    public function hasPayments(string $saleId): bool {
        $pdo = Database::connect();
        $stmt = $pdo->prepare('SELECT COUNT(*) FROM payments WHERE sale_id = ?');
        $stmt->execute([$saleId]);
        return (int) $stmt->fetchColumn() > 0;
    }

    public function updateNotes(string $tenantId, string $id, ?string $notes): void {
        Database::connect()
            ->prepare('UPDATE sales SET notes = ? WHERE id = ? AND tenant_id = ?')
            ->execute([$notes, $id, $tenantId]);
    }

    /// What the invoice and credit note PDFs print: the sale, what was paid,
    /// its customer, the seller (company) and who cancelled it.
    public function documentData(string $tenantId, string $id): array {
        $stmt = Database::connect()->prepare(
            'SELECT s.*, c.name AS customer_name, c.address AS customer_address,
                    c.tax_id AS customer_tax_id, c.customer_type,
                    t.name AS company_name, t.address AS company_address, t.phone AS company_phone,
                    t.tax_id AS company_tax_id, t.trade_register AS company_trade_register,
                    u.full_name AS cancelled_by_name,
                    COALESCE((SELECT SUM(p.amount) FROM payments p WHERE p.sale_id = s.id), 0) AS paid
             FROM sales s
             JOIN customers c ON c.id = s.customer_id
             JOIN tenants t ON t.id = s.tenant_id
             LEFT JOIN users u ON u.id = s.cancelled_by
             WHERE s.tenant_id = ? AND s.id = ?'
        );
        $stmt->execute([$tenantId, $id]);
        return $stmt->fetch(\PDO::FETCH_ASSOC) ?: [];
    }

    public function create(string $tenantId, array $data): array {
        $pdo = Database::connect();
        $pdo->beginTransaction();

        try {
            $saleId = Uuid::generate();
            $subtotalHt = 0;
            $totalVat = 0;
            $lines = [];

            foreach ($data['lines'] as $line) {
                $lineHt = $line['quantity'] * $line['unit_price'];
                $vatRate = isset($line['vat_rate']) ? (float) $line['vat_rate'] : 0;
                $vatAmount = $lineHt * $vatRate / 100;

                $subtotalHt += $lineHt;
                $totalVat += $vatAmount;

                $lines[] = $line + [
                    'line_total' => round($lineHt, 3),
                    'vat_rate' => $vatRate,
                    'vat_amount' => round($vatAmount, 3),
                ];
            }

            $stampDuty = self::stampDutyFor($pdo, $data);
            $total = $subtotalHt + $totalVat + $stampDuty;

            // Due date comes from the customer's payment terms when not given.
            $dueDate = $data['due_date'] ?? null;
            if ($dueDate === null) {
                $stmt = $pdo->prepare('SELECT payment_terms_days FROM customers WHERE id = ?');
                $stmt->execute([$data['customer_id']]);
                $terms = (int) $stmt->fetchColumn();
                if ($terms > 0) {
                    $dueDate = date('Y-m-d', strtotime("+$terms days"));
                }
            }

            // Next invoice number, locked until this transaction commits.
            $number = NumberService::next($pdo, $tenantId, 'sale');

            $stmt = $pdo->prepare(
                'INSERT INTO sales
                 (id, tenant_id, customer_id, warehouse_id, number, reference, due_date,
                  subtotal_ht, total_vat, stamp_duty, total, status, notes)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $stmt->execute([
                $saleId, $tenantId, $data['customer_id'], $data['warehouse_id'], $number,
                $data['reference'] ?? null,
                $dueDate,
                round($subtotalHt, 2),
                round($totalVat, 2),
                $stampDuty,
                round($total, 2),
                $data['status'] ?? 'confirmed',
                $data['notes'] ?? null,
            ]);

            $lineStmt = $pdo->prepare(
                'INSERT INTO sale_lines
                 (id, sale_id, product_id, quantity, unit_price, vat_rate, line_total, vat_amount)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $movementStmt = $pdo->prepare(
                'INSERT INTO stock_movements (id, tenant_id, product_id, warehouse_id, type, quantity, note)
                 VALUES (?, ?, ?, ?, \'out\', ?, ?)'
            );

            foreach ($lines as $line) {
                $lineStmt->execute([
                    Uuid::generate(), $saleId, $line['product_id'],
                    $line['quantity'], $line['unit_price'], $line['vat_rate'],
                    $line['line_total'], $line['vat_amount'],
                ]);

                $movementStmt->execute([
                    Uuid::generate(), $tenantId, $line['product_id'], $data['warehouse_id'],
                    $line['quantity'], "Sale $saleId",
                ]);
            }

            $pdo->commit();

            // The amounts as stored (decimal(10,2)), so the "created" message
            // and the list show the same total.
            return [
                'id' => $saleId,
                'number' => $number,
                'subtotal_ht' => round($subtotalHt, 2),
                'total_vat' => round($totalVat, 2),
                'stamp_duty' => $stampDuty,
                'total' => round($total, 2),
                'due_date' => $dueDate,
                'lines' => $lines,
            ];
        } catch (\Exception $e) {
            $pdo->rollBack();
            throw $e;
        }
    }

    /// Replaces the sale's lines and re-syncs the stock movements.
    public function update(string $tenantId, string $id, array $data): bool {
        $pdo = Database::connect();
        $pdo->beginTransaction();

        try {
            $subtotalHt = 0;
            $totalVat = 0;
            $lines = [];

            foreach ($data['lines'] as $line) {
                $lineHt = $line['quantity'] * $line['unit_price'];
                $vatRate = isset($line['vat_rate']) ? (float) $line['vat_rate'] : 0;
                $vatAmount = $lineHt * $vatRate / 100;

                $subtotalHt += $lineHt;
                $totalVat += $vatAmount;

                $lines[] = $line + [
                    'line_total' => round($lineHt, 3),
                    'vat_rate' => $vatRate,
                    'vat_amount' => round($vatAmount, 3),
                ];
            }

            // A draft keeps the timbre it was created with.
            $stmt = $pdo->prepare('SELECT stamp_duty FROM sales WHERE id = ? AND tenant_id = ?');
            $stmt->execute([$id, $tenantId]);
            $total = $subtotalHt + $totalVat + (float) $stmt->fetchColumn();

            $stmt = $pdo->prepare(
                'UPDATE sales
                 SET customer_id = ?, warehouse_id = ?, reference = ?,
                     subtotal_ht = ?, total_vat = ?, total = ?, notes = ?
                 WHERE id = ? AND tenant_id = ?'
            );
            $stmt->execute([
                $data['customer_id'], $data['warehouse_id'],
                $data['reference'] ?? null,
                round($subtotalHt, 3), round($totalVat, 3), round($total, 3),
                $data['notes'] ?? null,
                $id, $tenantId,
            ]);

            // Rebuild lines and movements from scratch — simpler and safer
            // than diffing, and the transaction keeps it atomic.
            $stmt = $pdo->prepare('DELETE FROM sale_lines WHERE sale_id = ?');
            $stmt->execute([$id]);

            $stmt = $pdo->prepare(
                'DELETE FROM stock_movements WHERE tenant_id = ? AND note = ?'
            );
            $stmt->execute([$tenantId, "Sale $id"]);

            $lineStmt = $pdo->prepare(
                'INSERT INTO sale_lines
                 (id, sale_id, product_id, quantity, unit_price, vat_rate, line_total, vat_amount)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $movementStmt = $pdo->prepare(
                'INSERT INTO stock_movements (id, tenant_id, product_id, warehouse_id, type, quantity, note)
                 VALUES (?, ?, ?, ?, \'out\', ?, ?)'
            );

            foreach ($lines as $line) {
                $lineStmt->execute([
                    Uuid::generate(), $id, $line['product_id'],
                    $line['quantity'], $line['unit_price'], $line['vat_rate'],
                    $line['line_total'], $line['vat_amount'],
                ]);
                $movementStmt->execute([
                    Uuid::generate(), $tenantId, $line['product_id'],
                    $data['warehouse_id'], $line['quantity'], "Sale $id",
                ]);
            }

            $pdo->commit();
            return true;
        } catch (\Exception $e) {
            $pdo->rollBack();
            throw $e;
        }
    }

    /// Cancels a confirmed sale. The invoice stays, keeps its number and is
    /// marked cancelled; it gets a credit note number (AV-YYYY-NNNN) from its
    /// own counter, inside the same transaction. The stock comes back through
    /// "return" movements added next to the original "out" ones: nothing in
    /// the history is removed.
    ///
    /// Returns the credit note number, or throws \DomainException with
    /// NOT_FOUND, ALREADY_CANCELLED or SALE_HAS_PAYMENTS.
    public function cancel(string $tenantId, string $id, string $userId, string $reason): string {
        $pdo = Database::connect();
        $pdo->beginTransaction();

        try {
            $stmt = $pdo->prepare('SELECT * FROM sales WHERE id = ? AND tenant_id = ? FOR UPDATE');
            $stmt->execute([$id, $tenantId]);
            $sale = $stmt->fetch(\PDO::FETCH_ASSOC);
            if (!$sale) throw new \DomainException('NOT_FOUND');
            if ($sale['status'] === 'cancelled') throw new \DomainException('ALREADY_CANCELLED');
            if ($this->hasPayments($id)) throw new \DomainException('SALE_HAS_PAYMENTS');

            $creditNote = NumberService::next($pdo, $tenantId, 'credit_note');
            $pdo->prepare(
                "UPDATE sales SET status = 'cancelled', credit_note_number = ?,
                        cancelled_at = NOW(), cancelled_by = ?, cancel_reason = ?
                 WHERE id = ? AND tenant_id = ?"
            )->execute([$creditNote, $userId, $reason, $id, $tenantId]);

            $stmt = $pdo->prepare(
                "SELECT product_id, warehouse_id, quantity FROM stock_movements
                 WHERE tenant_id = ? AND note = ? AND type = 'out'"
            );
            $stmt->execute([$tenantId, "Sale $id"]);
            $insert = $pdo->prepare(
                "INSERT INTO stock_movements (id, tenant_id, product_id, warehouse_id, type, quantity, note)
                 VALUES (?, ?, ?, ?, 'return', ?, ?)"
            );
            foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $m) {
                $insert->execute([
                    Uuid::generate(), $tenantId, $m['product_id'], $m['warehouse_id'], $m['quantity'],
                    "Return · {$sale['number']} cancelled ($creditNote)",
                ]);
            }

            $pdo->commit();
            return $creditNote;
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }
}
