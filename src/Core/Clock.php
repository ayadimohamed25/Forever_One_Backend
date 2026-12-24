<?php
namespace App\Core;

/// "Now" for date windows (revenue comparisons, Home's chart). Always the real
/// time, except inside a test script that calls Clock::set() to check a
/// moment such as the 3rd of a month. Nothing in the API calls set().
final class Clock {
    private static ?int $fixed = null;

    public static function now(): int { return self::$fixed ?? time(); }

    /** Tests only: pin "now" (null goes back to the real time). */
    public static function set(?int $timestamp): void { self::$fixed = $timestamp; }

    public static function today(): string { return date('Y-m-d', self::now()); }

    /** The date $days days before today (negative: after). */
    public static function daysAgo(int $days): string {
        return date('Y-m-d', strtotime(self::today() . ' ' . sprintf('%+d', -$days) . ' days'));
    }
}
