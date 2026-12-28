<?php

declare(strict_types=1);

namespace Maatify\EventLogging\Tests\Integration\Support;

use Closure;
use PDO;
use Pdo\Mysql;
use PDOException;
use RuntimeException;

/** Connects to the disposable server started by tests/Infrastructure/with-mysql.sh. */
final class MysqlTestDatabase
{
    private const array TABLES = [
        'maa_event_logging_audit_trail',
        'maa_event_logging_audit_trail_archive',
        'maa_event_logging_authoritative_audit_log',
        'maa_event_logging_authoritative_audit_log_archive',
        'maa_event_logging_authoritative_audit_outbox',
        'maa_event_logging_authoritative_audit_pending',
        'maa_event_logging_behavior_trace',
        'maa_event_logging_behavior_trace_archive',
        'maa_event_logging_delivery_operations',
        'maa_event_logging_delivery_operations_archive',
        'maa_event_logging_diagnostics_telemetry',
        'maa_event_logging_diagnostics_telemetry_archive',
        'maa_event_logging_security_signals',
        'maa_event_logging_security_signals_archive',
    ];

    /** @param array<int, mixed> $options */
    public static function connect(array $options = []): PDO
    {
        return self::connectAs(self::environment('EVENT_LOGGING_TEST_MYSQL_USER'), self::environment('EVENT_LOGGING_TEST_MYSQL_PASSWORD'), $options);
    }

    /**
     * Runs the code with a connection of a new account that has only these privileges, and removes the account.
     *
     * @template T
     * @param array<string, list<string>> $privileges Privileges for each table.
     * @param Closure(PDO): T $work
     * @return T
     */
    public static function withPrivileges(array $privileges, Closure $work): mixed
    {
        $admin = self::connect();
        $user = 'limited_' . bin2hex(random_bytes(8));
        $password = bin2hex(random_bytes(16));
        $admin->exec("CREATE USER '$user'@'%' IDENTIFIED BY '$password'");
        try {
            foreach (array_filter($privileges) as $table => $names) {
                $admin->exec('GRANT ' . implode(', ', $names) . " ON $table TO '$user'@'%'");
            }

            return $work(self::connectAs($user, $password));
        } finally {
            $admin->exec("DROP USER '$user'@'%'");
        }
    }

    /**
     * The same privileges without one of them, for each of them.
     *
     * @param array<string, list<string>> $privileges
     *
     * @return iterable<string, array<string, list<string>>>
     */
    public static function withoutOne(array $privileges): iterable
    {
        foreach ($privileges as $table => $names) {
            foreach ($names as $name) {
                yield "$name on $table" => [$table => array_values(array_diff($names, [$name]))] + $privileges;
            }
        }
    }

    /** @param array<int, mixed> $options */
    private static function connectAs(string $user, string $password, array $options = []): PDO
    {
        try {
            return new PDO(
                self::environment('EVENT_LOGGING_TEST_MYSQL_DSN'),
                $user,
                $password,
                $options + [
                    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                    PDO::ATTR_EMULATE_PREPARES => false,
                    // A failed test can leave a transaction open. Dropping the tables must then fail and not wait for a year.
                    Mysql::ATTR_INIT_COMMAND => 'SET SESSION lock_wait_timeout = 5',
                ],
            );
        } catch (PDOException $exception) {
            self::reportSetupFailure($exception);
            throw $exception;
        }
    }

    /**
     * Mutation testing takes every failed test for a change that the tests noticed, also when only the database was
     * missing. mutation.sh therefore gives a file for these failures, and rejects the score when the file is not empty.
     */
    public static function reportSetupFailure(PDOException $exception): void
    {
        $file = getenv('EVENT_LOGGING_TEST_SETUP_FAILURES');
        if (is_string($file) && $file !== '') {
            file_put_contents($file, $exception->getMessage() . PHP_EOL, FILE_APPEND | LOCK_EX);
        }
    }

    public static function isMariaDb(PDO $pdo): bool
    {
        $version = $pdo->getAttribute(PDO::ATTR_SERVER_VERSION);

        return is_string($version) && str_contains($version, 'MariaDB');
    }

    /** Allows a `WITH RECURSIVE` query with 5000 steps on this connection. */
    public static function allowLongRecursion(PDO $pdo): void
    {
        $pdo->exec('SET SESSION ' . (self::isMariaDb($pdo) ? 'max_recursive_iterations' : 'cte_max_recursion_depth') . ' = 5000');
    }

    /** MySQL writes blanks between the parts of a stored JSON value, and MariaDB keeps the text that it received. */
    public static function withoutBlanks(string $json): string
    {
        return str_replace([': ', ', '], [':', ','], $json);
    }

    /** Drops every package table. An open transaction is rolled back first. */
    public static function dropTables(PDO $pdo): void
    {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        $pdo->exec('DROP TABLE IF EXISTS ' . implode(', ', self::TABLES));
    }

    private static function environment(string $name): string
    {
        $value = getenv($name);
        if (! is_string($value) || $value === '') {
            throw new RuntimeException("$name is missing. Run the suite with \"composer test:integration\".");
        }

        return $value;
    }
}
