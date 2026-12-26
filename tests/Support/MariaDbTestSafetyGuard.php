<?php

namespace Tests\Support;

use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\DB;
use PDO;
use PDOException;
use RuntimeException;

class MariaDbTestSafetyGuard
{
    public const APPROVED_DATABASE = 'pulseops_testing';
    public const PROTECTED_DEV_DATABASE = 'pulseops';
    public const APPROVED_USERNAME = 'pulseops_test';
    public const APPROVED_PORT = 3306;

    /**
     * Approved local hosts for isolated MariaDB testing.
     *
     * @var list<string>
     */
    public const APPROVED_HOSTS = ['127.0.0.1', 'localhost'];

    /**
     * Guard PHPUnit test execution before RefreshDatabase or any destructive DB operation.
     *
     * Allows isolated SQLite :memory: unless MariaDB mode is requested, and fails closed
     * for any non-SQLite or MariaDB test run.
     */
    public static function assertSafe(Application $app): void
    {
        $config = $app['config'];

        self::assertNoConfigCache($app);
        self::assertTestingEnvironment($app);

        $mariaDbFlag = self::readRawEnv('PULSEOPS_MARIADB_TESTING');
        $defaultDriver = (string) $config->get('database.default', '');
        $sqliteDb = (string) $config->get('database.connections.sqlite.database', '');
        $sqliteUrl = $config->get('database.connections.sqlite.url');

        if (
            $mariaDbFlag !== '1'
            && $defaultDriver === 'sqlite'
            && $sqliteDb === ':memory:'
            && ($sqliteUrl === null || $sqliteUrl === '')
        ) {
            return;
        }

        self::assertCliSafe($app);
    }

    /**
     * Reusable fail-closed guard for explicitly authorized MariaDB testing CLI scripts,
     * workers, and MariaDB PHPUnit runs. Never permits SQLite fallback.
     */
    public static function assertCliSafe(Application $app): void
    {
        self::assertNoConfigCache($app);
        self::assertTestingEnvironment($app);

        $mariaDbFlag = self::readRawEnv('PULSEOPS_MARIADB_TESTING');
        if ($mariaDbFlag !== '1') {
            throw new RuntimeException(
                'Fail-closed DB guard: PULSEOPS_MARIADB_TESTING=1 is required for MariaDB testing.'
            );
        }

        $config = $app['config']->all();
        $pdo = DB::connection('mysql')->getPdo();

        self::validateMariaDbConfigAndPdo($config, $pdo);
    }

    /**
     * Pure validation core (testable with synthetic config arrays and PDO stubs).
     *
     * @param  array<string, mixed>  $config
     */
    public static function validateMariaDbConfigAndPdo(array $config, PDO $pdo): void
    {
        $dbConfig = $config['database'] ?? [];
        $defaultDriver = (string) ($dbConfig['default'] ?? '');

        if ($defaultDriver !== 'mysql') {
            throw new RuntimeException(
                "Fail-closed DB guard: database.default must be 'mysql', got '{$defaultDriver}'."
            );
        }

        // Reject alternate secondary connection overrides that could bypass the mysql connection
        foreach ([
            'queue.connections.database.connection' => $config['queue']['connections']['database']['connection'] ?? null,
            'cache.stores.database.connection' => $config['cache']['stores']['database']['connection'] ?? null,
            'session.connection' => $config['session']['connection'] ?? null,
        ] as $key => $override) {
            if (is_string($override) && $override !== '' && $override !== 'mysql') {
                throw new RuntimeException(
                    "Fail-closed DB guard: secondary connection [{$key}={$override}] is forbidden."
                );
            }
        }

        $mysql = $dbConfig['connections']['mysql'] ?? [];

        $url = $mysql['url'] ?? null;
        if (is_string($url) && trim($url) !== '') {
            throw new RuntimeException('Fail-closed DB guard: DB_URL connection overrides are forbidden.');
        }

        $socket = $mysql['unix_socket'] ?? null;
        if (is_string($socket) && trim($socket) !== '') {
            throw new RuntimeException('Fail-closed DB guard: DB_SOCKET overrides are forbidden.');
        }

        $host = strtolower(trim((string) ($mysql['host'] ?? '')));
        if (! in_array($host, self::APPROVED_HOSTS, true)) {
            throw new RuntimeException(
                "Fail-closed DB guard: unapproved DB host [{$host}]."
            );
        }

        $port = (int) ($mysql['port'] ?? 0);
        if ($port !== self::APPROVED_PORT) {
            throw new RuntimeException(
                "Fail-closed DB guard: unapproved DB port [{$port}]."
            );
        }

        $database = (string) ($mysql['database'] ?? '');
        if ($database !== self::APPROVED_DATABASE) {
            throw new RuntimeException(
                "Fail-closed DB guard: database must be 'pulseops_testing', got '{$database}'."
            );
        }

        $username = (string) ($mysql['username'] ?? '');
        if ($username !== self::APPROVED_USERNAME) {
            throw new RuntimeException(
                "Fail-closed DB guard: username must be 'pulseops_test', got '{$username}'."
            );
        }

        // Verify actual live PDO connection identity
        $actualDb = (string) $pdo->query('SELECT DATABASE()')->fetchColumn();
        if ($actualDb !== self::APPROVED_DATABASE) {
            throw new RuntimeException(
                "Fail-closed DB guard: live PDO SELECT DATABASE() returned '{$actualDb}'."
            );
        }

        $actualPort = (int) $pdo->query('SELECT @@port')->fetchColumn();
        if ($actualPort !== self::APPROVED_PORT) {
            throw new RuntimeException(
                "Fail-closed DB guard: live PDO @@port returned '{$actualPort}'."
            );
        }

        $currentUser = (string) $pdo->query('SELECT CURRENT_USER()')->fetchColumn();
        if (! str_starts_with($currentUser, self::APPROVED_USERNAME . '@')) {
            throw new RuntimeException(
                "Fail-closed DB guard: live PDO CURRENT_USER() '{$currentUser}' is not restricted test account."
            );
        }

        // Verify development schema is completely invisible/inaccessible to this account
        $devSchemaCount = (int) $pdo->query(
            "SELECT COUNT(*) FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = '" . self::PROTECTED_DEV_DATABASE . "'"
        )->fetchColumn();

        if ($devSchemaCount > 0) {
            throw new RuntimeException(
                'Fail-closed DB guard: test account has metadata visibility on development database [pulseops].'
            );
        }

        try {
            $pdo->query('SHOW TABLES FROM `' . self::PROTECTED_DEV_DATABASE . '`');
            throw new RuntimeException(
                'Fail-closed DB guard: test account can query development database [pulseops].'
            );
        } catch (PDOException) {
            // Expected access-denied failure proves development DB isolation
        }
    }

    protected static function assertNoConfigCache(Application $app): void
    {
        if ($app->configurationIsCached() || is_file(base_path('bootstrap/cache/config.php'))) {
            throw new RuntimeException(
                'Fail-closed DB guard: cached configuration detected (bootstrap/cache/config.php). Clear config cache before running tests.'
            );
        }
    }

    protected static function assertTestingEnvironment(Application $app): void
    {
        if (! $app->environment('testing')) {
            throw new RuntimeException(
                "Fail-closed DB guard: APP_ENV must be 'testing', got '{$app->environment()}'."
            );
        }
    }

    protected static function readRawEnv(string $key): ?string
    {
        if (isset($_ENV[$key])) {
            return (string) $_ENV[$key];
        }

        if (isset($_SERVER[$key])) {
            return (string) $_SERVER[$key];
        }

        $val = getenv($key);

        return $val === false ? null : (string) $val;
    }
}
