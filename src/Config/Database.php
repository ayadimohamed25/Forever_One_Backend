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

    private static function open(): PDO {
        $dsn = "mysql:host={$_ENV['DB_HOST']};dbname={$_ENV['DB_NAME']};charset=utf8mb4";
        return new PDO($dsn, $_ENV['DB_USER'], $_ENV['DB_PASS'], [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        ]);
    }
}