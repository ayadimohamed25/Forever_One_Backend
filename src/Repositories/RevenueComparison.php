<?php
namespace App\Repositories;

use App\Core\Clock;

/// Revenue excl. VAT over the last N days against the N days before: the one
/// comparison Home (its 30-day chart), the Copilot and the director report
/// all use, so they always show the same figures and the same % change.
///
/// Rolling, never a calendar month: on the 3rd a month-to-date figure would
/// be three days set against a whole month (or against three days), which
/// reads as a collapse or a boom. The windows are whole days, like Home's
/// chart: the last 30 days are today and the 29 days before it; the
/// previous 30 days are the 30 days before those. Cancelled sales don't count.
final class RevenueComparison {
    public const DAYS = 30;

    /**
     * @return array{days:int, from:string, to:string, previous_from:string, previous_to:string,
     *               revenue:float, count:int, previous_revenue:float, previous_count:int,
     *               growth_percent:?float}
     *   from/to and previous_from/previous_to are the first and last day of each window.
     */
    public static function compute(\PDO $pdo, string $tenantId, int $days = self::DAYS): array {
        $from = Clock::daysAgo($days - 1);
        $tomorrow = Clock::daysAgo(-1);
        $previousFrom = Clock::daysAgo(2 * $days - 1);

        $sum = function (string $start, string $end) use ($pdo, $tenantId): array {
            $st = $pdo->prepare(
                "SELECT COALESCE(SUM(subtotal_ht), 0), COUNT(*) FROM sales
                 WHERE tenant_id = ? AND status <> 'cancelled' AND created_at >= ? AND created_at < ?"
            );
            $st->execute([$tenantId, $start, $end]);
            $r = $st->fetch(\PDO::FETCH_NUM);
            return [round((float) $r[0], 2), (int) $r[1]];
        };
        [$revenue, $count] = $sum($from, $tomorrow);
        [$previous, $previousCount] = $sum($previousFrom, $from);

        return [
            'days' => $days,
            'from' => $from,
            'to' => Clock::today(),
            'previous_from' => $previousFrom,
            'previous_to' => Clock::daysAgo($days),
            'revenue' => $revenue,
            'count' => $count,
            'previous_revenue' => $previous,
            'previous_count' => $previousCount,
            'growth_percent' => $previous > 0.009 ? ($revenue - $previous) / $previous * 100 : null,
        ];
    }

    /** "+8.5%" / "−3.0%", exactly as Home prints it (both languages), or null with nothing to compare. */
    public static function formatGrowth(?float $growth): ?string {
        if ($growth === null) return null;
        return ($growth >= 0 ? '+' : '−') . number_format(abs($growth), 1, '.', '') . '%';
    }
}
