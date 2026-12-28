<?php

declare(strict_types=1);

namespace Maatify\EventLogging\Tests\Integration\Support;

use Closure;
use DateTimeImmutable;
use Maatify\EventLogging\AuthoritativeAudit\Exception\AuthoritativeAuditStorageException;
use Maatify\EventLogging\Common\DTO\RetentionRunResultDTO;
use Maatify\EventLogging\Exception\ArchiveTableException;
use Maatify\EventLogging\Exception\RowHydrationException;
use Maatify\EventLogging\Tests\Support\FixedClock;
use Maatify\PhpPersistence\Transaction\Exception\TransactionExecutionException;
use PDO;
use PDOException;
use PDOStatement;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Throwable;

/**
 * Moves old events of one domain on a real server. Each domain runs all of these tests with its own archiver and tables.
 * A domain that can also delete events extends DeletingArchiverTestCase.
 */
abstract class ArchiverTestCase extends TestCase
{
    /** The original table. The archive table has the same name with `_archive`. */
    abstract protected static function table(): string;

    /** The name in the schema file that creates the original table. */
    protected static function schemaOfTheTable(): string
    {
        return static::table();
    }

    /** @return array<string, string> SQL values of the required columns, except `id`, `event_id` and `occurred_at`. */
    abstract protected static function requiredValues(): array;

    /** The column with the name of the event, which is required and accepts more than 20 characters. */
    abstract protected static function nameColumn(): string;

    /** @return class-string<Throwable> */
    abstract protected static function storageException(): string;

    /** The columns and values of an event with the ID 41 from 2025-01-08 09:59:59.999999 UTC, with a value in every column. */
    abstract protected static function completeEvent(): string;

    /** @return non-empty-string The start of the message of every storage failure. */
    abstract protected static function failureMessage(): string;

    /** @param string $method The method of a case of `methods()`. */
    abstract protected function callArchiver(PDO $pdo, FixedClock $clock, string $method, int $olderThanDays, ?int $limit): RetentionRunResultDTO;

    protected PDO $pdo;

    protected function setUp(): void
    {
        parent::setUp();
        $this->pdo = MysqlTestDatabase::connect();
        MysqlTestDatabase::dropTables($this->pdo);
        foreach ([static::schemaOfTheTable(), self::archiveTable()] as $schema) {
            $this->pdo->exec((string) file_get_contents(__DIR__ . "/../../../schema/schema.$schema.sql"));
        }
    }

    protected function tearDown(): void
    {
        if (isset($this->pdo)) {
            MysqlTestDatabase::dropTables($this->pdo);
        }
        parent::tearDown();
    }

    /** @param array<int, mixed> $options */
    #[DataProvider('connections')]
    public function testArchivingMovesOnlyOlderEventsWithoutAChange(array $options): void
    {
        $this->pdo->exec('INSERT INTO ' . static::table() . ' ' . static::completeEvent());
        $this->insert(42, '0000-01-01 00:00:00');
        $this->insert(43, '2025-01-08 10:00:00.000000');
        $this->insert(44, '2025-01-09 10:00:00');
        [, $old, , $new] = $before = $this->rows(static::table());
        $this->assertNotContains(null, $before[0]);

        $result = $this->runArchiver('archive', 2, null, MysqlTestDatabase::connect($options));

        $this->assertSame([2, false], [$result->events, $result->hasMore]);
        $this->assertSame([$before[0], $old], $this->rows(self::archiveTable()));
        $this->assertSame([$before[2], $new], $this->rows(static::table()));

        $again = $this->runArchiver('archive', 2);
        $this->assertSame([0, false], [$again->events, $again->hasMore]);
        $this->assertCount(2, $this->rows(self::archiveTable()));
    }

    /** @return iterable<string, array{array<int, mixed>}> */
    public static function connections(): iterable
    {
        yield 'native statements' => [[]];
        yield 'emulated statements' => [[PDO::ATTR_EMULATE_PREPARES => true]];
        yield 'numbers as text' => [[PDO::ATTR_STRINGIFY_FETCHES => true]];
        yield 'silent errors' => [[PDO::ATTR_ERRMODE => PDO::ERRMODE_SILENT]];
    }

    public function testALimitTakesTheOldestEventsFirst(): void
    {
        // The ID decides between equal times, and a higher ID can be older.
        foreach ([1 => '03', 2 => '02', 3 => '02', 4 => '01', 5 => '04'] as $id => $day) {
            $this->insert($id, "2025-01-$day 10:00:00");
        }

        $queries = [];
        $result = $this->runArchiver('archive', 2, 2, $this->connectionThatRecords($queries));
        $this->assertSame([2, true], [$result->events, $result->hasMore]);
        $this->assertSame([2, 4], $this->ids(self::archiveTable()));
        // The database happens to read the rows in this order, so the result alone does not prove that the query asks for it.
        $selections = array_values(array_filter($queries, static fn(string $query): bool => str_contains($query, ' LIMIT 2')));
        $this->assertCount(1, $selections);
        $this->assertMatchesRegularExpression('/ ORDER BY (event\.)?occurred_at, (event\.)?id LIMIT 2\b/', $selections[0]);

        $result = $this->runArchiver('archive', 2, -5);
        $this->assertSame([1, true], [$result->events, $result->hasMore]);
        $this->assertSame([2, 3, 4], $this->ids(self::archiveTable()));

        $result = $this->runArchiver('archive', 2, 2);
        $this->assertSame([2, false], [$result->events, $result->hasMore]);
        $this->assertSame([], $this->ids(static::table()));
    }

    public function testARunHasSeveralBatchesAndAFailureKeepsThoseBeforeIt(): void
    {
        $this->insertMany(static::table());
        // The archive already has the ID of an event in the second batch.
        $this->insert(1500, '2025-01-01 00:00:00', self::archiveTable());

        $failure = $this->failureOf('archive');
        $this->assertStringStartsWith(static::failureMessage(), $failure->getMessage());
        $this->assertInstanceOf(PDOException::class, $failure->getPrevious());
        $this->assertSame(range(1001, 2500), $this->ids(static::table()));
        $this->assertSame([...range(1, 1000), 1500], $this->ids(self::archiveTable()));

        $this->pdo->exec('DELETE FROM ' . self::archiveTable() . ' WHERE id = 1500');
        $limited = $this->runArchiver('archive', 2, 1200);
        $this->assertSame([1200, true], [$limited->events, $limited->hasMore]);
        $this->assertSame([300, false], [($rest = $this->runArchiver('archive', 2))->events, $rest->hasMore]);
        $this->assertSame(range(1, 2500), $this->ids(self::archiveTable()));
    }

    #[DataProvider('methods')]
    public function testAnIdThatPhpCannotHoldStopsTheRun(string $method, string $table): void
    {
        $this->insert(1, '2025-01-01 10:00:00', $table);
        $this->pdo->exec("UPDATE $table SET id = 18446744073709551615");

        $failure = $this->failureOf($method);

        $this->assertStringStartsWith(static::failureMessage(), $failure->getMessage());
        $this->assertInstanceOf(RowHydrationException::class, $failure->getPrevious());
        $this->assertCount(1, $this->rows($table));
    }

    #[DataProvider('differentTables')]
    public function testADifferentArchiveTableStopsTheRun(string $change): void
    {
        $this->insert(1, '2025-01-01 10:00:00');
        $this->pdo->exec($change);

        $failure = $this->failureOf('archive');
        $this->assertSame(static::failureMessage() . 'The columns of ' . self::archiveTable() . ' must exist and be the same as those of ' . static::table() . '.', $failure->getMessage());
        $this->assertInstanceOf(ArchiveTableException::class, $failure->getPrevious());
        $this->assertSame([1], $this->ids(static::table()));
    }

    /** @return iterable<string, array{string}> */
    public static function differentTables(): iterable
    {
        yield 'missing' => ['DROP TABLE ' . self::archiveTable()];
        yield 'shorter column' => ['ALTER TABLE ' . self::archiveTable() . ' MODIFY ' . static::nameColumn() . ' VARCHAR(20) NOT NULL'];
        yield 'other collation' => ['ALTER TABLE ' . self::archiveTable() . ' MODIFY actor_id VARCHAR(64) NULL'];
        yield 'required column' => ['ALTER TABLE ' . self::archiveTable() . ' MODIFY correlation_id CHAR(36) NOT NULL'];
        yield 'column only in the original' => ['ALTER TABLE ' . static::table() . ' ADD host_note INT NULL'];
        yield 'column only in the archive' => ['ALTER TABLE ' . self::archiveTable() . ' ADD host_note INT NULL'];
    }

    public function testAColumnThatTheHostAddedToBothTablesIsMoved(): void
    {
        foreach ([self::archiveTable() . ' ADD `host ``note` INT NULL FIRST', static::table() . ' ADD `host ``note` INT NULL'] as $change) {
            $this->pdo->exec("ALTER TABLE $change");
        }
        $this->insert(1, '2025-01-01 10:00:00');
        $this->pdo->exec('UPDATE ' . static::table() . ' SET `host ``note` = 5');

        $this->assertSame(1, $this->runArchiver('archive', 2)->events);
        $this->assertSame(5, $this->rows(self::archiveTable())[0]['host `note'] ?? null);
    }

    /** The test account sees only one database, so this checks the SQL. */
    public function testTheColumnsAreThoseOfTheOwnDatabaseInAFixedOrder(): void
    {
        $queries = [];
        $this->runArchiver('archive', 2, null, $this->connectionThatRecords($queries));

        $columnQueries = array_values(array_filter($queries, static fn(string $query): bool => str_contains($query, 'information_schema')));
        $this->assertCount(1, $columnQueries);
        $this->assertStringContainsString(' WHERE TABLE_SCHEMA = DATABASE() AND ', $columnQueries[0]);
        $this->assertStringEndsWith(' ORDER BY COLUMN_NAME', $columnQueries[0]);
    }

    /** @param Closure(PDO): mixed $prepare */
    #[DataProvider('unusableConnections')]
    public function testAConnectionThatDoesNotCommitByItselfIsRefused(Closure $prepare): void
    {
        $this->insert(1, '2025-01-01 10:00:00');
        $this->insert(2, '2025-01-01 10:00:00', self::archiveTable());
        $pdo = MysqlTestDatabase::connect();
        $prepare($pdo);

        foreach (static::methods() as [$method]) {
            $failure = $this->failureOf($method, $pdo);
            $this->assertSame(static::failureMessage() . 'Moving or deleting old events needs a connection in autocommit mode without an open transaction.', $failure->getMessage());
            $this->assertInstanceOf(TransactionExecutionException::class, $failure->getPrevious());
        }
        $this->assertSame([[1], [2]], [$this->ids(static::table()), $this->ids(self::archiveTable())]);
    }

    /** @return iterable<string, array{Closure(PDO): mixed}> */
    public static function unusableConnections(): iterable
    {
        yield 'open transaction' => [static fn(PDO $pdo): bool => $pdo->beginTransaction()];
        yield 'no autocommit' => [static fn(PDO $pdo): int|false => $pdo->exec('SET autocommit = 0')];
    }

    public function testAnEventThatAnotherConnectionHoldsIsSkippedAndReported(): void
    {
        foreach ([1, 2, 3] as $id) {
            $this->insert($id, "2025-01-0$id 10:00:00");
        }
        $other = MysqlTestDatabase::connect();
        $other->beginTransaction();
        $other->exec('DELETE FROM ' . static::table() . ' WHERE id = 2');

        $result = $this->runArchiver('archive', 2);

        $this->assertSame([2, true], [$result->events, $result->hasMore]);
        $this->assertSame([1, 3], $this->ids(self::archiveTable()));
        $other->rollBack();
        $this->assertSame(1, $this->runArchiver('archive', 2)->events);
    }

    public function testARecorderDoesNotWaitForARun(): void
    {
        $this->insert(1, '2025-01-01 10:00:00');
        $recorder = MysqlTestDatabase::connect();
        $recorder->exec('SET SESSION innodb_lock_wait_timeout = 1');
        $duringTheBatch = function () use ($recorder): void {
            // Both times touch the end of the range that the run has just searched.
            $this->insert(2, '2025-01-01 11:00:00', static::table(), $recorder);
            $this->insert(3, '2025-01-10 10:00:00', static::table(), $recorder);
        };

        $this->assertSame(2, $this->runArchiver('archive', 2, null, $this->connectionThatRuns($duringTheBatch))->events);
        $this->assertSame([[3], [1, 2]], [$this->ids(static::table()), $this->ids(self::archiveTable())]);
    }

    /**
     * With a full batch and current statistics, the database would rather scan a table of this size than use the IDs. The scan
     * would wait for rows that the run did not choose.
     */
    #[DataProvider('methods')]
    public function testAFullBatchDoesNotWaitForRowsThatItDidNotChoose(string $method, string $table): void
    {
        $this->insertMany($table);
        $other = MysqlTestDatabase::connect();
        $other->beginTransaction();
        $other->exec("UPDATE $table SET " . static::nameColumn() . " = 'held' WHERE id = 2000");
        $this->insert(9000, '2025-01-10 10:00:00', $table, $other);
        $pdo = MysqlTestDatabase::connect();
        $pdo->exec('SET SESSION innodb_lock_wait_timeout = 1');

        $result = $this->runArchiver($method, 2, null, $pdo);

        $this->assertSame([2499, true], [$result->events, $result->hasMore]);
        $other->rollBack();
        $this->assertSame([2000], $this->ids($table));
    }

    public function testASmallTableWithALargeIdDoesNotWaitEither(): void
    {
        $this->insert(1, '2025-01-01 10:00:00');
        $this->insert(5_000_000_000, '2025-01-01 10:00:00');
        $statement = $this->pdo->query('ANALYZE TABLE ' . static::table());
        $this->assertNotFalse($statement);
        $statement->fetchAll();
        $other = MysqlTestDatabase::connect();
        $other->beginTransaction();
        $other->exec('UPDATE ' . static::table() . ' SET ' . static::nameColumn() . " = 'held' WHERE id = 1");
        $pdo = MysqlTestDatabase::connect();
        $pdo->exec('SET SESSION innodb_lock_wait_timeout = 1');

        $this->assertSame(1, $this->runArchiver('archive', 2, null, $pdo)->events);
        $other->rollBack();
        $this->assertSame([[1], [5_000_000_000]], [$this->ids(static::table()), $this->ids(self::archiveTable())]);
    }

    public function testARunNeedsExactlyTheDocumentedPrivileges(): void
    {
        $privileges = [
            static::table() => ['SELECT', 'DELETE'],
            self::archiveTable() => static::storageException() === AuthoritativeAuditStorageException::class ? ['SELECT', 'INSERT'] : ['SELECT', 'DELETE', 'INSERT'],
        ];
        $failures = MysqlTestDatabase::withPrivileges($privileges, $this->failuresOfAllMethods(...));
        $this->assertSame([], $failures);

        foreach (MysqlTestDatabase::withoutOne($privileges) as $missing => $others) {
            $failures = MysqlTestDatabase::withPrivileges($others, $this->failuresOfAllMethods(...));
            $this->assertNotSame([], $failures, "Without $missing");
        }
    }

    /** @return list<string> The methods that threw the storage exception, each with one old event in each table. */
    private function failuresOfAllMethods(PDO $pdo): array
    {
        $failures = [];
        foreach (static::methods() as [$method, $table]) {
            $this->pdo->exec('DELETE FROM ' . static::table());
            $this->pdo->exec('DELETE FROM ' . self::archiveTable());
            $this->insert(1, '2025-01-01 10:00:00', $table);
            try {
                $this->assertSame(1, $this->runArchiver($method, 2, null, $pdo)->events);
            } catch (Throwable $failure) {
                $this->assertInstanceOf(static::storageException(), $failure);
                $this->assertSame([1], $this->ids($table));
                $failures[] = $method;
            }
        }

        return $failures;
    }

    #[DataProvider('methods')]
    public function testARunNeedsABinaryLogOfRows(string $method, string $table): void
    {
        foreach (['ROW', 'MIXED', null] as $id => $format) {
            $this->insert($id + 1, '2025-01-01 10:00:00', $table);
            $pdo = MysqlTestDatabase::connect();
            if ($format !== null) {
                $pdo->exec("SET SESSION binlog_format = '$format'");
            }
            $this->assertSame(1, $this->runArchiver($method, 2, null, $pdo)->events);
        }

        $this->insert(9, '2025-01-01 10:00:00', $table);
        $before = [$this->rows(static::table()), $this->rows(self::archiveTable())];
        $pdo = MysqlTestDatabase::connect();
        $pdo->exec("SET SESSION binlog_format = 'STATEMENT'");
        $this->assertInstanceOf(PDOException::class, $this->failureOf($method, $pdo)->getPrevious());
        $this->assertSame($before, [$this->rows(static::table()), $this->rows(self::archiveTable())]);
    }

    #[DataProvider('methods')]
    public function testAMissingIndexIsAStorageFailure(string $method, string $table): void
    {
        $this->insert(1, '2025-01-01 10:00:00', $table);
        $statement = $this->pdo->query("SHOW INDEX FROM $table WHERE Column_name = 'occurred_at' AND Seq_in_index = 1");
        $this->assertNotFalse($statement);
        $index = $statement->fetchColumn(2);
        $this->assertIsString($index);
        $this->assertMatchesRegularExpression('/^idx_\w+_time$/', $index);
        $this->pdo->exec("ALTER TABLE $table RENAME INDEX $index TO renamed");

        $this->assertInstanceOf(PDOException::class, $this->failureOf($method)->getPrevious());
        $this->assertSame([1], $this->ids($table));
    }

    /** The second run starts when the first one has copied its batch and is about to delete it. */
    #[DataProvider('methods')]
    public function testTwoRunsAtTheSameTimeShareTheEvents(string $method, string $table): void
    {
        $this->insertMany($table);
        $second = null;
        $pdo = $this->connectionThatRuns(function () use ($method, &$second): void {
            $pdo = MysqlTestDatabase::connect();
            $pdo->exec('SET SESSION innodb_lock_wait_timeout = 1');
            $second = $this->runArchiver($method, 2, 1000, $pdo);
        });

        $first = $this->runArchiver($method, 2, null, $pdo);

        $this->assertInstanceOf(RetentionRunResultDTO::class, $second);
        $this->assertSame([1500, 1000], [$first->events, $second->events]);
        $this->assertSame([false, true], [$first->hasMore, $second->hasMore]);
        $this->assertSame([], $this->ids($table));
        $this->assertSame($method === 'archive' ? range(1, 2500) : [], $this->ids(self::archiveTable()));
    }

    /** @return iterable<string, array{string, string}> Each method of the archiver, with the table that it takes events from. */
    public static function methods(): iterable
    {
        yield 'archive' => ['archive', static::table()];
    }

    /** @param list<string> $queries Receives every prepared query. */
    private function connectionThatRecords(array &$queries): PDO
    {
        return new class ($queries) extends PDO {
            /** @param list<string> $queries */
            public function __construct(public array &$queries)
            {
                parent::__construct((string) getenv('EVENT_LOGGING_TEST_MYSQL_DSN'), (string) getenv('EVENT_LOGGING_TEST_MYSQL_USER'), (string) getenv('EVENT_LOGGING_TEST_MYSQL_PASSWORD'));
            }

            /** @param array<int, mixed> $options */
            public function prepare(string $query, array $options = []): PDOStatement|false
            {
                $this->queries[] = $query;

                return parent::prepare($query, $options);
            }
        };
    }

    /** @param Closure(): void $duringTheBatch Runs once, before the first batch is deleted. */
    private function connectionThatRuns(Closure $duringTheBatch): PDO
    {
        return new class ($duringTheBatch) extends PDO {
            private bool $done = false;

            public function __construct(private readonly Closure $duringTheBatch)
            {
                parent::__construct((string) getenv('EVENT_LOGGING_TEST_MYSQL_DSN'), (string) getenv('EVENT_LOGGING_TEST_MYSQL_USER'), (string) getenv('EVENT_LOGGING_TEST_MYSQL_PASSWORD'));
            }

            /** @param array<int, mixed> $options */
            public function prepare(string $query, array $options = []): PDOStatement|false
            {
                if (! $this->done && str_starts_with($query, 'DELETE')) {
                    $this->done = true;
                    ($this->duringTheBatch)();
                }

                return parent::prepare($query, $options);
            }
        };
    }

    /** Adds 2500 old events and updates the statistics that the database uses to choose between an index and a scan. */
    private function insertMany(string $table): void
    {
        MysqlTestDatabase::allowLongRecursion($this->pdo);
        $this->pdo->exec("INSERT INTO $table (id, event_id, occurred_at, " . implode(', ', array_keys(static::requiredValues())) . ')'
            . " WITH RECURSIVE n (i) AS (SELECT 1 UNION ALL SELECT i + 1 FROM n WHERE i < 2500) SELECT i, i, '2025-01-01' + INTERVAL i SECOND, "
            . implode(', ', static::requiredValues()) . ' FROM n');
        $statement = $this->pdo->query("ANALYZE TABLE $table");
        $this->assertNotFalse($statement);
        $statement->fetchAll();
    }

    protected static function archiveTable(): string
    {
        return static::table() . '_archive';
    }

    protected function runArchiver(string $method, int $olderThanDays, ?int $limit = null, ?PDO $pdo = null): RetentionRunResultDTO
    {
        return $this->callArchiver($pdo ?? $this->pdo, new FixedClock(new DateTimeImmutable('2025-01-10T12:00:00+02:00')), $method, $olderThanDays, $limit);
    }

    /** Runs the archiver, which must throw the storage exception of the domain. */
    protected function failureOf(string $method, ?PDO $pdo = null): Throwable
    {
        try {
            $this->runArchiver($method, 2, null, $pdo);
        } catch (Throwable $failure) {
            $this->assertInstanceOf(static::storageException(), $failure);

            return $failure;
        }

        $this->fail("$method() reported success.");
    }

    protected function insert(int $id, string $occurredAt, ?string $table = null, ?PDO $pdo = null): void
    {
        $table ??= static::table();
        ($pdo ?? $this->pdo)->exec("INSERT INTO $table (id, event_id, occurred_at, " . implode(', ', array_keys(static::requiredValues())) . ')'
            . " VALUES ($id, 'event-$id', '$occurredAt', " . implode(', ', static::requiredValues()) . ')');
    }

    /** @return list<int> */
    protected function ids(string $table): array
    {
        return array_map(static function (array $row): int {
            self::assertIsInt($row['id']);

            return $row['id'];
        }, $this->rows($table));
    }

    /** @return list<array<string, mixed>> */
    protected function rows(string $table): array
    {
        $statement = $this->pdo->query("SELECT * FROM $table ORDER BY id");
        $this->assertNotFalse($statement);
        /** @var list<array<string, mixed>> $rows */
        $rows = $statement->fetchAll();

        return $rows;
    }
}
