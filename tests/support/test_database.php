<?php
/**
 * A separate database for the tests.
 *
 * The demo database (forever_one) holds numbered invoices that must never
 * have gaps, so no test may write to it. Every test script that needs data
 * starts with:
 *
 *     require __DIR__ . '/support/test_database.php';
 *     $api = TestDatabase::start();          // fresh forever_one_test + an API on it
 *
 * start() drops and recreates forever_one_test, loads database/schema.sql,
 * runs database/migrate.php and database/seed_demo.php in it, points this
 * process at it, and starts PHP's built-in web server on the same database
 * so the HTTP checks go through the real API. It refuses to run against any
 * database whose name does not end in "_test".
 */
require __DIR__ . '/../../vendor/autoload.php';

final class TestDatabase {
    public const NAME = 'forever_one_test';
    public const PORT = 8099;
    private static $server = null;
    private static array $env = [];

    public static function root(): string { return dirname(__DIR__, 2); }

    /** Fresh database + API. Returns the API base URL. */
    public static function start(): string {
        // Read the connection settings from .env, but never the database name.
        $dotenv = Dotenv\Dotenv::createMutable(self::root())->safeLoad();
        foreach (['DB_HOST', 'DB_USER', 'DB_PASS', 'JWT_SECRET'] as $k) {
            self::$env[$k] = $_ENV[$k] ?? '';
        }
        self::$env['DB_NAME'] = self::NAME;
        if (!str_ends_with(self::$env['DB_NAME'], '_test')) {
            fwrite(STDERR, "Refusing to run: the test database name must end in _test.\n");
            exit(2);
        }
        foreach (self::$env as $k => $v) { $_ENV[$k] = $v; putenv("$k=$v"); }

        $pdo = new PDO('mysql:host=' . self::$env['DB_HOST'] . ';charset=utf8mb4',
            self::$env['DB_USER'], self::$env['DB_PASS'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $db = self::NAME;
        $pdo->exec("DROP DATABASE IF EXISTS `$db`");
        $pdo->exec("CREATE DATABASE `$db` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
        $pdo->exec("USE `$db`");
        $pdo->exec(file_get_contents(self::root() . '/database/schema.sql'));
        $tables = (int) $pdo->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = '$db'")->fetchColumn();
        if ($tables < 15) { fwrite(STDERR, "schema.sql did not load ($tables tables).\n"); exit(2); }

        foreach (['migrate', 'seed_demo'] as $script) {
            self::run([PHP_BINARY, self::root() . "/database/$script.php"]);
        }

        // The API on the test database (the routes live under the folder's own name).
        $root = dirname(self::root());
        $this_dir = basename(self::root());
        $null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
        $cmd = [PHP_BINARY, '-S', '127.0.0.1:' . self::PORT, '-t', $root];
        self::$server = proc_open($cmd, [['pipe', 'r'], ['file', $null, 'w'], ['file', $null, 'w']],
            $pipes, $root, array_merge(getenv(), self::$env));
        register_shutdown_function([self::class, 'stop']);
        $url = 'http://127.0.0.1:' . self::PORT . "/$this_dir/public/index.php/api/v1";
        for ($i = 0; $i < 50; $i++) {
            if (@fsockopen('127.0.0.1', self::PORT, $e, $s, 0.2)) return $url;
            usleep(100000);
        }
        fwrite(STDERR, "The test API did not start.\n");
        exit(2);
    }

    public static function stop(): void {
        if (self::$server) { proc_terminate(self::$server); proc_close(self::$server); self::$server = null; }
    }

    /** The demo company's password, from the seed script (not repeated here). */
    public static function demoPassword(): string {
        preg_match("/DEMO_PASSWORD = '([^']*)'/", file_get_contents(self::root() . '/database/seed_demo.php'), $m);
        return $m[1];
    }

    /** One API call: [status, decoded JSON]. */
    public static function http(string $base, string $method, string $path, ?string $token = null, ?array $body = null): array {
        $ctx = stream_context_create(['http' => [
            'method' => $method, 'ignore_errors' => true, 'timeout' => 20,
            'header' => "Content-Type: application/json\r\n" . ($token ? "Authorization: Bearer $token\r\n" : ''),
            'content' => $body ? json_encode($body) : '',
        ]]);
        $raw = @file_get_contents($base . $path, false, $ctx);
        if ($raw === false) return [0, null];
        preg_match('#HTTP/\S+ (\d+)#', $http_response_header[0] ?? '', $c);
        return [(int) ($c[1] ?? 0), json_decode($raw, true)];
    }

    public static function login(string $base, string $email): ?string {
        return self::http($base, 'POST', '/auth/login', null, ['email' => $email, 'password' => self::demoPassword()])[1]['token'] ?? null;
    }

    /** Runs a PHP script on the test database (extra environment variables allowed). */
    public static function run(array $cmd, array $env = []): void {
        $p = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, self::root(), array_merge(getenv(), self::$env, $env));
        $out = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
        if (proc_close($p) !== 0) { fwrite(STDERR, "Failed: " . basename($cmd[1]) . "\n$out\n"); exit(2); }
    }
}
