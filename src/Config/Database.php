<?php
namespace App\Config;
use PDO;

class Database {
    private static ?PDO $pdo = null;

    /// One connection per request: every repository shares it instead of
    /// opening its own (the Copilot context alone opened six).
    public static function connect(): PDO {
        return self::$pdo ??= self::open();
    }

    /// A real environment variable wins over .env (so the tests can point
    /// the same code at forever_one_test); otherwise the .env value.
    private static function env(string $key): string {
        $v = getenv($key);
        return $v !== false ? $v : ($_ENV[$key] ?? '');
    }

    private static function open(): PDO {
        $dsn = 'mysql:host=' . self::env('DB_HOST') . ';dbname=' . self::env('DB_NAME') . ';charset=utf8mb4';
        return new PDO($dsn, self::env('DB_USER'), self::env('DB_PASS'), [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        ]);
    }
}
