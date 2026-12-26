<?php

namespace Tests\Unit\Testing;

use PDO;
use PDOException;
use PDOStatement;
use RuntimeException;
use Tests\Support\MariaDbTestSafetyGuard;
use Tests\TestCase;

class MariaDbTestSafetyGuardTest extends TestCase
{
    public function test_active_test_environment_passes_safety_guard(): void
    {
        MariaDbTestSafetyGuard::assertSafe($this->app);
        $this->assertTrue(true);
    }

    public function test_valid_mariadb_config_and_restricted_pdo_pass(): void
    {
        $config = $this->validMariaDbConfig();
        $pdo = new FakeGuardPdo(
            database: 'pulseops_testing',
            port: 3306,
            currentUser: 'pulseops_test@localhost',
            devSchemaVisible: 0,
            allowDevShowTables: false
        );

        MariaDbTestSafetyGuard::validateMariaDbConfigAndPdo($config, $pdo);
        $this->assertTrue(true);
    }

    public function test_rejects_non_mysql_driver_or_secondary_connection_override(): void
    {
        $pdo = $this->validPdo();

        $badDriver = $this->validMariaDbConfig();
        $badDriver['database']['default'] = 'sqlite';
        $this->assertGuardRejects(fn () => MariaDbTestSafetyGuard::validateMariaDbConfigAndPdo($badDriver, $pdo), "database.default must be 'mysql'");

        $badSecondary = $this->validMariaDbConfig();
        $badSecondary['queue']['connections']['database']['connection'] = 'dev_mysql';
        $this->assertGuardRejects(fn () => MariaDbTestSafetyGuard::validateMariaDbConfigAndPdo($badSecondary, $pdo), 'secondary connection');
    }

    public function test_rejects_db_url_and_socket_overrides(): void
    {
        $pdo = $this->validPdo();

        $withUrl = $this->validMariaDbConfig();
        $withUrl['database']['connections']['mysql']['url'] = 'mysql://root@127.0.0.1:3306/pulseops';
        $this->assertGuardRejects(fn () => MariaDbTestSafetyGuard::validateMariaDbConfigAndPdo($withUrl, $pdo), 'DB_URL');

        $withSocket = $this->validMariaDbConfig();
        $withSocket['database']['connections']['mysql']['unix_socket'] = '/tmp/mysql.sock';
        $this->assertGuardRejects(fn () => MariaDbTestSafetyGuard::validateMariaDbConfigAndPdo($withSocket, $pdo), 'DB_SOCKET');
    }

    public function test_rejects_wrong_host_port_database_or_username(): void
    {
        $pdo = $this->validPdo();

        $badHost = $this->validMariaDbConfig();
        $badHost['database']['connections']['mysql']['host'] = '192.168.1.50';
        $this->assertGuardRejects(fn () => MariaDbTestSafetyGuard::validateMariaDbConfigAndPdo($badHost, $pdo), 'unapproved DB host');

        $badPort = $this->validMariaDbConfig();
        $badPort['database']['connections']['mysql']['port'] = 3307;
        $this->assertGuardRejects(fn () => MariaDbTestSafetyGuard::validateMariaDbConfigAndPdo($badPort, $pdo), 'unapproved DB port');

        $badDb = $this->validMariaDbConfig();
        $badDb['database']['connections']['mysql']['database'] = 'pulseops';
        $this->assertGuardRejects(fn () => MariaDbTestSafetyGuard::validateMariaDbConfigAndPdo($badDb, $pdo), "database must be 'pulseops_testing'");

        $badUser = $this->validMariaDbConfig();
        $badUser['database']['connections']['mysql']['username'] = 'root';
        $this->assertGuardRejects(fn () => MariaDbTestSafetyGuard::validateMariaDbConfigAndPdo($badUser, $pdo), "username must be 'pulseops_test'");
    }

    public function test_rejects_mismatched_live_pdo_identity_or_accessible_dev_database(): void
    {
        $config = $this->validMariaDbConfig();

        $wrongLiveDb = new FakeGuardPdo('pulseops', 3306, 'pulseops_test@localhost', 0, false);
        $this->assertGuardRejects(fn () => MariaDbTestSafetyGuard::validateMariaDbConfigAndPdo($config, $wrongLiveDb), 'SELECT DATABASE()');

        $wrongLiveUser = new FakeGuardPdo('pulseops_testing', 3306, 'root@localhost', 0, false);
        $this->assertGuardRejects(fn () => MariaDbTestSafetyGuard::validateMariaDbConfigAndPdo($config, $wrongLiveUser), 'CURRENT_USER()');

        $devVisible = new FakeGuardPdo('pulseops_testing', 3306, 'pulseops_test@localhost', 1, false);
        $this->assertGuardRejects(fn () => MariaDbTestSafetyGuard::validateMariaDbConfigAndPdo($config, $devVisible), 'metadata visibility');

        $devAccessible = new FakeGuardPdo('pulseops_testing', 3306, 'pulseops_test@localhost', 0, true);
        $this->assertGuardRejects(fn () => MariaDbTestSafetyGuard::validateMariaDbConfigAndPdo($config, $devAccessible), 'can query development database');
    }

    public function test_assert_cli_safe_rejects_when_mariadb_opt_in_is_missing(): void
    {
        $prev = $_ENV['PULSEOPS_MARIADB_TESTING'] ?? null;
        if ($prev === '1') {
            $this->assertTrue(true);
            return;
        }

        $this->assertGuardRejects(
            fn () => MariaDbTestSafetyGuard::assertCliSafe($this->app),
            'PULSEOPS_MARIADB_TESTING=1 is required'
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function validMariaDbConfig(): array
    {
        return [
            'database' => [
                'default' => 'mysql',
                'connections' => [
                    'mysql' => [
                        'host' => '127.0.0.1',
                        'port' => '3306',
                        'database' => 'pulseops_testing',
                        'username' => 'pulseops_test',
                        'unix_socket' => '',
                        'url' => null,
                    ],
                ],
            ],
            'queue' => ['connections' => ['database' => ['connection' => null]]],
            'cache' => ['stores' => ['database' => ['connection' => null]]],
            'session' => ['connection' => null],
        ];
    }

    private function validPdo(): FakeGuardPdo
    {
        return new FakeGuardPdo('pulseops_testing', 3306, 'pulseops_test@localhost', 0, false);
    }

    private function assertGuardRejects(callable $fn, string $expectedMessage): void
    {
        try {
            $fn();
            $this->fail("Expected RuntimeException containing [{$expectedMessage}].");
        } catch (RuntimeException $e) {
            $this->assertStringContainsString($expectedMessage, $e->getMessage());
        }
    }
}

final class FakeGuardPdo extends PDO
{
    public function __construct(
        private readonly string $database,
        private readonly int $port,
        private readonly string $currentUser,
        private readonly int $devSchemaVisible,
        private readonly bool $allowDevShowTables
    ) {
        // Deliberately skip parent::__construct() for in-memory fake PDO
    }

    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
    {
        $normalized = trim($query);

        if ($normalized === 'SELECT DATABASE()') {
            return new FakeGuardStatement($this->database);
        }

        if ($normalized === 'SELECT @@port') {
            return new FakeGuardStatement($this->port);
        }

        if ($normalized === 'SELECT CURRENT_USER()') {
            return new FakeGuardStatement($this->currentUser);
        }

        if (str_contains($normalized, 'information_schema.SCHEMATA')) {
            return new FakeGuardStatement($this->devSchemaVisible);
        }

        if (str_starts_with($normalized, 'SHOW TABLES FROM `pulseops`')) {
            if (! $this->allowDevShowTables) {
                throw new PDOException('SQLSTATE[42000]: Access denied for user');
            }

            return new FakeGuardStatement('users');
        }

        throw new PDOException("Unexpected query in FakeGuardPdo: {$normalized}");
    }
}

final class FakeGuardStatement extends PDOStatement
{
    public function __construct(private readonly mixed $value)
    {
    }

    public function fetchColumn(int $column = 0): mixed
    {
        return $this->value;
    }
}
