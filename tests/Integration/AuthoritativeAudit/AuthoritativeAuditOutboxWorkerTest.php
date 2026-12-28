<?php

declare(strict_types=1);

namespace Maatify\EventLogging\Tests\Integration\AuthoritativeAudit;

use Closure;
use DateTimeImmutable;
use Maatify\EventLogging\AuthoritativeAudit\Criteria\AuthoritativeAuditAdminQueryRequestDTO;
use Maatify\EventLogging\AuthoritativeAudit\Criteria\AuthoritativeAuditQueryDTO;
use Maatify\EventLogging\AuthoritativeAudit\DTO\AuthoritativeAuditViewDTO;
use Maatify\EventLogging\AuthoritativeAudit\Exception\AuthoritativeAuditStorageException;
use Maatify\EventLogging\AuthoritativeAudit\Factory\AuthoritativeAuditFactory;
use Maatify\EventLogging\AuthoritativeAudit\Repository\Mysql\AuthoritativeAuditOutboxQueueMysqlRepository;
use Maatify\EventLogging\AuthoritativeAudit\Service\AuthoritativeAuditOutboxWorker;
use Maatify\EventLogging\Exception\RowHydrationException;
use Maatify\EventLogging\Tests\Integration\Support\MysqlIntegrationTestCase;
use Maatify\EventLogging\Tests\Integration\Support\MysqlTestDatabase;
use Maatify\EventLogging\Tests\Support\FixedClock;
use Maatify\PhpPersistence\Transaction\Exception\TransactionExecutionException;
use PDO;
use Pdo\Mysql;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;

/** Runs the outbox worker against a real database. */
final class AuthoritativeAuditOutboxWorkerTest extends MysqlIntegrationTestCase
{
    private const string OUTBOX = 'maa_event_logging_authoritative_audit_outbox';
    private const string PENDING = 'maa_event_logging_authoritative_audit_pending';
    private const string LOG = 'maa_event_logging_authoritative_audit_log';
    private const string TIME = '2030-01-01T10:00:00.123456+00:00';

    protected function getDomainSchemaFile(): string
    {
        return 'schema/schema.maa_event_logging_authoritative_audit.sql';
    }

    /** @return array<int, string> */
    protected function getTableNames(): array
    {
        return [self::OUTBOX, self::PENDING, self::LOG];
    }

    /** @param Closure(): array{PDO, PDO|null} $connect */
    #[DataProvider('connections')]
    public function testARecordedEventBecomesReadable(Closure $connect): void
    {
        [$pdo, $logPdo] = $connect();
        $payload = ['name' => 'أحمد 🙂', 'price' => 10.5, 'nested' => ['list' => [1, null, true]], 'empty' => []];
        $this->record('role.assign', $payload);
        $this->record('role.remove', [], null);
        $outbox = $this->rows(self::OUTBOX);

        $result = AuthoritativeAuditFactory::createOutboxWorker($pdo, $this->clock(), $logPdo)->run();

        $this->assertSame([2, 0, 0, 0, null], [
            $result->copied, $result->failed, $result->status->pending, $result->status->setAside, $result->status->oldestPendingSeconds,
        ]);
        $this->assertSame($outbox, $this->rows(self::OUTBOX));
        $this->assertSame([], $this->rows(self::PENDING));

        $events = [...AuthoritativeAuditFactory::createReader($this->connection())->read()];
        $this->assertCount(2, $events);
        $this->assertEquals([
            'id' => $events[0]->id,
            'eventId' => $outbox[0]['event_id'],
            'actorType' => 'ADMIN',
            'actorId' => 'admin-1',
            'action' => 'role.assign',
            'targetType' => 'user',
            'targetId' => '7',
            'riskLevel' => 'HIGH',
            'ipAddress' => null,
            'userAgent' => null,
            'correlationId' => 'correlation',
            'changes' => $payload,
            'occurredAt' => new DateTimeImmutable(self::TIME),
        ], get_object_vars($events[0]));
        $this->assertSame([$outbox[1]['event_id'], 'role.remove', null, []], [
            $events[1]->eventId, $events[1]->action, $events[1]->targetId, $events[1]->changes,
        ]);
    }

    /** @return iterable<string, array{Closure(): array{PDO, PDO|null}}> */
    public static function connections(): iterable
    {
        yield 'one connection' => [static fn(): array => [MysqlTestDatabase::connect(), null]];
        yield 'emulated statements' => [static fn(): array => [MysqlTestDatabase::connect([PDO::ATTR_EMULATE_PREPARES => true]), null]];
        yield 'silent and unbuffered' => [static fn(): array => [
            MysqlTestDatabase::connect([PDO::ATTR_ERRMODE => PDO::ERRMODE_SILENT, Mysql::ATTR_USE_BUFFERED_QUERY => false]), null,
        ]];
        yield 'values as text' => [static fn(): array => [MysqlTestDatabase::connect([PDO::ATTR_STRINGIFY_FETCHES => true]), null]];
        yield 'own connection for the log' => [static fn(): array => [MysqlTestDatabase::connect(), MysqlTestDatabase::connect()]];
    }

    public function testOnlyCommittedEventsAreCopiedInTheOrderOfRecording(): void
    {
        $this->record('first');
        $host = MysqlTestDatabase::connect();
        $host->beginTransaction();
        AuthoritativeAuditFactory::create($host, $this->clock())->record('late', 'LOW', 'ADMIN', 1, 'user', 7, [], 'correlation');
        $this->record('third');
        $worker = $this->worker();

        $this->assertSame(1, $worker->run(1)->copied);
        $this->assertSame(['first'], $this->copiedActions());
        $worker->run();
        $this->assertSame(['first', 'third'], $this->copiedActions());
        $host->commit();
        $worker->run();
        $this->assertSame(['first', 'third', 'late'], $this->copiedActions());

        $host->beginTransaction();
        AuthoritativeAuditFactory::create($host, $this->clock())->record('undone', 'LOW', 'ADMIN', 1, 'user', 7, [], 'correlation');
        $host->rollBack();
        $this->assertSame([], $this->rows(self::PENDING));
    }

    public function testManyEventsKeepTheirOrderAndARetriedEventTakesItsPlaceAgain(): void
    {
        // With only a few rows, the database returns them in this order even when the query does not ask for it.
        $actions = array_map(static fn(int $number): string => "action-$number", range(1, 40));
        foreach ($actions as $action) {
            $this->record($action);
        }
        $this->connection()->exec('UPDATE ' . self::PENDING . " SET attempts = 10, set_aside_at = created_at ORDER BY id LIMIT 5");
        $this->assertSame(5, $this->worker()->retrySetAside());

        $this->assertSame(40, $this->worker()->run()->copied);

        $this->assertSame($actions, $this->copiedActions());
    }

    public function testAnEventThatTheLogAlreadyHasIsNotCopiedTwice(): void
    {
        $this->record('role.assign');
        $pending = $this->rows(self::PENDING)[0];
        $this->worker()->run();
        $log = $this->rows(self::LOG);

        foreach ([null, MysqlTestDatabase::connect()] as $logPdo) {
            $this->connection()->prepare('INSERT INTO ' . self::PENDING . ' (event_id, created_at) VALUES (?, ?)')
                ->execute([$pending['event_id'], $pending['created_at']]);

            $this->assertSame(1, AuthoritativeAuditFactory::createOutboxWorker($this->connection(), $this->clock(), $logPdo)->run()->copied);
            $this->assertSame($log, $this->rows(self::LOG));
            $this->assertSame([], $this->rows(self::PENDING));
        }
    }

    public function testTheDocumentedStatementRebuildsTheLog(): void
    {
        $this->record('first');
        $this->record('second');
        $this->worker()->run();
        $log = $this->rows(self::LOG);
        $this->record('third');
        $this->connection()->exec('DELETE FROM ' . self::LOG);
        $document = file_get_contents(__DIR__ . '/../../../docs/architecture/AUTHORITATIVE_AUDIT_PIPELINE.md');
        $this->assertIsString($document);
        $this->assertSame(1, preg_match('/```sql\n(INSERT.+?)```/s', $document, $matches));

        $this->assertSame(2, $this->connection()->exec($matches[1] ?? ''));
        $this->assertSame(3, $this->worker()->run()->copied);

        $rebuilt = $this->rows(self::LOG);
        $this->assertEqualsCanonicalizing(['first', 'second', 'third'], array_column($rebuilt, 'action'));
        $this->assertEqualsCanonicalizing(
            array_map(static fn(array $row): array => ['id' => 0] + $row, $log),
            array_map(static fn(array $row): array => ['id' => 0] + $row, array_values(array_filter($rebuilt, static fn(array $row): bool => $row['action'] !== 'third'))),
        );
    }

    public function testAFailedEventWaitsIsSetAsideAndCanBeTriedAgain(): void
    {
        $this->record('a long action');
        $this->record('ok');
        $this->connection()->exec('ALTER TABLE ' . self::LOG . ' MODIFY action VARCHAR(5) NOT NULL');

        $result = $this->worker(maxAttempts: 2)->run();
        $this->assertSame([1, 1, 1, 0, 0], [
            $result->copied, $result->failed, $result->status->pending, $result->status->setAside, $result->status->oldestPendingSeconds,
        ]);
        $this->assertSame(['ok'], $this->copiedActions());
        $this->assertSame([1, '2030-01-01 10:01:00.123456', null, 'PDOException 22001 1406'], $this->state());

        // It is not due yet, but it already counts as waiting.
        $early = $this->worker('2030-01-01T10:01:00.123455+00:00', 2)->run();
        $this->assertSame([0, 0, 1, 60], [$early->copied, $early->failed, $early->status->pending, $early->status->oldestPendingSeconds]);

        $second = $this->worker('2030-01-01T10:01:00.123456+00:00', 2)->run();
        $this->assertSame([0, 1, 0, 1, null], [
            $second->copied, $second->failed, $second->status->pending, $second->status->setAside, $second->status->oldestPendingSeconds,
        ]);
        $this->assertSame([2, null, '2030-01-01 10:01:00.123456', 'PDOException 22001 1406'], $this->state());

        $later = $this->worker('2040-01-01T00:00:00+00:00', 2);
        $this->assertSame([0, 0], [$later->run()->copied, $later->run()->failed]);

        // An event that was set aside takes no place in the limit.
        $this->record('next');
        $this->assertSame(1, $later->run(1)->copied);

        $this->connection()->exec('ALTER TABLE ' . self::LOG . ' MODIFY action VARCHAR(128) NOT NULL');
        $this->assertSame(1, $later->retrySetAside());
        $this->assertSame([0, null, null, 'PDOException 22001 1406'], $this->state());
        $this->assertSame(0, $later->retrySetAside());
        $this->assertSame(1, $later->run()->copied);
        $this->assertSame(['ok', 'next', 'a long action'], $this->copiedActions());
    }

    public function testAnEventWithoutAnOutboxRowDoesNotStopTheOthers(): void
    {
        $this->record('gone');
        $this->record('kept');
        $this->connection()->exec('DELETE FROM ' . self::OUTBOX . " WHERE action = 'gone'");

        $result = $this->worker()->run();

        $this->assertSame([1, 1], [$result->copied, $result->failed]);
        $this->assertSame([1, '2030-01-01 10:01:00.123456', null, 'The outbox has no row for the event.'], $this->state());
    }

    public function testTheDocumentedStatementRemovesOnlyEventsWithoutAnOutboxRow(): void
    {
        $this->record('gone');
        $this->record('a long action');
        $this->connection()->exec('DELETE FROM ' . self::OUTBOX . " WHERE action = 'gone'");
        $this->connection()->exec('ALTER TABLE ' . self::LOG . ' MODIFY action VARCHAR(5) NOT NULL');
        $this->assertSame(2, $this->worker(maxAttempts: 1)->run()->status->setAside);
        $document = file_get_contents(__DIR__ . '/../../../docs/architecture/AUTHORITATIVE_AUDIT_PIPELINE.md');
        $this->assertIsString($document);
        $this->assertSame(1, preg_match('/```sql\n(DELETE.+?)```/s', $document, $matches));

        $this->assertSame(1, $this->connection()->exec($matches[1] ?? ''));

        $this->assertSame([1, null, '2030-01-01 10:00:00.123456', 'PDOException 22001 1406'], $this->state());
    }

    public function testAWorkerWithAnOldListChangesNothing(): void
    {
        $this->record('role.assign');
        $now = new DateTimeImmutable(self::TIME);
        $first = new AuthoritativeAuditOutboxQueueMysqlRepository($this->connection(), $this->connection());
        $second = new AuthoritativeAuditOutboxQueueMysqlRepository($other = MysqlTestDatabase::connect(), $other);
        $id = array_key_first($second->due($now, 10));
        $this->assertIsInt($id);

        $first->fail($id, 1, 'first', $now, $now->modify('+1 minute'));
        $this->assertSame([], $second->due($now, 10));
        $this->assertFalse($second->copy($id, $now), 'The event is no longer due.');
        $second->fail($id, 1, 'second', $now, null);
        $this->assertSame([1, '2030-01-01 10:01:00.123456', null, 'first'], $this->state());

        $first->fail($id, 2, 'first', $now, null);
        $this->assertFalse($second->copy($id, $now), 'The event is set aside.');
        $second->fail($id, 3, 'second', $now, $now);
        $this->assertSame([2, null, '2030-01-01 10:00:00.123456', 'first'], $this->state());
        $this->assertSame([], $this->rows(self::LOG));
    }

    public function testARetryWithAnOldListLeavesAnEventAloneThatIsBackInTheQueue(): void
    {
        $this->record('role.assign');
        $this->connection()->exec('RENAME TABLE ' . self::LOG . ' TO hidden_log');
        $this->assertSame(1, $this->worker(maxAttempts: 1)->run()->status->setAside);

        // Another retry and another failure happen after the list was read and before the event is changed.
        $slow = $this->specialConnection(beforeUpdate: function (): void {
            $this->assertSame(1, $this->worker()->retrySetAside());
            $this->assertSame(1, $this->worker()->run()->failed);
        });

        $this->assertSame(0, AuthoritativeAuditFactory::createOutboxWorker($slow, $this->clock())->retrySetAside());
        $this->assertSame([1, '2030-01-01 10:01:00.123456', null, 'PDOException 42S02 1146'], $this->state());
        $this->connection()->exec('RENAME TABLE hidden_log TO ' . self::LOG);
    }

    public function testStatusReportsTheOldestEventAndNeverANegativeAge(): void
    {
        $this->record('role.assign');
        AuthoritativeAuditFactory::create($this->connection(), new FixedClock(new DateTimeImmutable('2030-01-01T10:30:00.123456+00:00')))
            ->record('role.remove', 'LOW', 'ADMIN', 1, 'user', 7, [], 'correlation');

        $this->assertSame(0, $this->worker('2030-01-01T09:00:00+00:00')->status()->oldestPendingSeconds);
        $this->assertSame(3600, $this->worker('2030-01-01T11:00:00+00:00')->status()->oldestPendingSeconds);
    }

    public function testAnInvalidPendingRowIsAStorageFailure(): void
    {
        $this->record('role.assign');
        $this->connection()->exec('ALTER TABLE ' . self::PENDING . ' MODIFY created_at VARCHAR(30) NOT NULL');
        $this->connection()->exec('UPDATE ' . self::PENDING . " SET created_at = 'not a date'");

        try {
            $this->worker()->status();
            $this->fail('The call reported success.');
        } catch (AuthoritativeAuditStorageException $exception) {
            $this->assertInstanceOf(RowHydrationException::class, $exception->getPrevious());
        }
    }

    public function testAFailedEventComesAfterTheOthersAndALowLimitCopiesOne(): void
    {
        $this->record('a long action');
        $this->connection()->exec('ALTER TABLE ' . self::LOG . ' MODIFY action VARCHAR(5) NOT NULL');
        $this->assertSame(1, $this->worker()->run()->failed);
        $this->connection()->exec('ALTER TABLE ' . self::LOG . ' MODIFY action VARCHAR(128) NOT NULL');
        $this->record('new');
        // The index returns the events in this order even when the query does not ask for it.
        $this->connection()->exec('DROP INDEX idx_auth_audit_pending_due ON ' . self::PENDING);
        $worker = $this->worker('2030-01-01T11:00:00+00:00');

        $this->assertSame(1, $worker->run(0)->copied);
        $this->assertSame(['new'], $this->copiedActions());
        $worker->run(-5);
        $this->assertSame(['new', 'a long action'], $this->copiedActions());
    }

    public function testAPayloadThatIsLargerThanTheSortBufferDoesNotStopReading(): void
    {
        $buffer = $this->connection()->query('SELECT @@sort_buffer_size');
        $this->assertNotFalse($buffer);
        $size = $buffer->fetchColumn();
        $this->assertIsInt($size);
        $payload = ['text' => str_repeat('x', 2 * $size)];
        $this->record('small');
        $this->record('large', $payload);
        $this->record('small');
        $this->worker()->run();
        $reader = AuthoritativeAuditFactory::createReader($this->connection());

        $expected = [[], $payload, []];
        $changes = static fn(AuthoritativeAuditViewDTO $event): ?array => $event->changes;
        $this->assertSame($expected, array_map($changes, [...$reader->read()]));
        $this->assertSame($expected, array_map($changes, $reader->find(new AuthoritativeAuditQueryDTO(targetType: 'user'))));
        $page = $reader->paginate(new AuthoritativeAuditAdminQueryRequestDTO(targetType: 'user'));
        $this->assertSame($expected, array_map($changes, $page->items));
    }

    /** @param array<int, mixed> $options */
    #[DataProvider('statementModes')]
    public function testAnEventThatIsTooLargeForTheLogIsCountedAndDoesNotStopTheOthers(array $options, int $quotes, bool $fits): void
    {
        $this->record('large', ['text' => str_repeat('"', $quotes)]);
        $this->record('small');
        $logPdo = $this->specialConnection($options, packet: 10_000);

        $result = AuthoritativeAuditFactory::createOutboxWorker(MysqlTestDatabase::connect(), $this->clock(), $logPdo)->run();

        $this->assertSame($fits ? [2, 0] : [1, 1], [$result->copied, $result->failed]);
        $this->assertSame($fits ? ['large', 'small'] : ['small'], $this->copiedActions());
        if (! $fits) {
            $this->assertSame([1, '2030-01-01 10:01:00.123456', null, 'The event is larger than max_allowed_packet of the log allows.'], $this->state());
        }

        // One database copies the row on the server and has no such limit.
        $this->assertSame($fits ? 0 : 1, $this->worker('2030-01-01T11:00:00+00:00')->run()->copied);
    }

    /** @param array<int, mixed> $options */
    #[TestWith([[]])]
    #[TestWith([[PDO::ATTR_EMULATE_PREPARES => true]])]
    public function testAnEventCanFillThePacketOfTheLogExactly(array $options): void
    {
        $this->record('full');
        $event = $this->rows('maa_event_logging_authoritative_audit_outbox')[0];
        // The package keeps 4,096 bytes for the statement itself, and an emulated statement puts each value in quotes.
        $size = 4096;
        foreach (['event_id', 'actor_type', 'actor_id', 'action', 'target_type', 'target_id', 'risk_level', 'payload', 'correlation_id', 'created_at'] as $column) {
            $value = $event[$column];
            $this->assertIsString($value);
            $size += strlen($options === [] ? $value : (string) $this->connection()->quote($value));
        }

        foreach ([[$size - 1, [0, 1]], [$size, [1, 0]]] as [$packet, $expected]) {
            $clock = new FixedClock(new DateTimeImmutable($packet === $size ? '2030-01-01T11:00:00+00:00' : self::TIME));
            $result = AuthoritativeAuditFactory::createOutboxWorker(MysqlTestDatabase::connect(), $clock, $this->specialConnection($options, packet: $packet))->run();
            $this->assertSame($expected, [$result->copied, $result->failed]);
        }
    }

    public function testAnEventIsSetAsideAfterTenFailedAttemptsByDefault(): void
    {
        $this->record('a long action');
        $this->connection()->exec('ALTER TABLE ' . self::LOG . ' MODIFY action VARCHAR(5) NOT NULL');
        $this->connection()->exec('UPDATE ' . self::PENDING . ' SET attempts = 8');

        foreach ([['2030-01-01T10:00:00+00:00', 0], ['2030-01-01T11:00:00+00:00', 1]] as [$time, $setAside]) {
            $worker = AuthoritativeAuditFactory::createOutboxWorker($this->connection(), new FixedClock(new DateTimeImmutable($time)));
            $this->assertSame($setAside, $worker->run()->status->setAside);
        }
        $this->assertSame(10, $this->state()[0]);
    }

    /** @return iterable<string, array{array<int, mixed>, int, bool}> */
    public static function statementModes(): iterable
    {
        // JSON stores a quote as two bytes, and an emulated statement sends these as four.
        yield 'native, too large' => [[], 3_000, false];
        yield 'native, fits' => [[], 2_000, true];
        yield 'emulated, too large' => [[PDO::ATTR_EMULATE_PREPARES => true], 2_000, false];
        yield 'emulated, fits' => [[PDO::ATTR_EMULATE_PREPARES => true], 1_000, true];
    }

    #[TestWith(['beginTransaction'])]
    #[TestWith(['commit'])]
    public function testAnEventStaysInTheQueueWhenTheTransactionOfTheLogFails(string $fails): void
    {
        $this->record('role.assign');
        $logPdo = $this->specialConnection([PDO::ATTR_ERRMODE => PDO::ERRMODE_SILENT], fails: $fails);

        $result = AuthoritativeAuditFactory::createOutboxWorker(MysqlTestDatabase::connect(), $this->clock(), $logPdo)->run();

        $this->assertSame([0, 1, 1], [$result->copied, $result->failed, $result->status->pending]);
        $this->assertSame([], $this->rows(self::LOG));
        $this->assertSame([1, '2030-01-01 10:01:00.123456', null, TransactionExecutionException::class . ' 0'], $this->state());
    }

    /** The whole transaction starts again, and not only that of the log. */
    public function testAConflictInTheLogIsTriedFiveTimes(): void
    {
        $this->record('role.assign');
        $logPdo = new class (
            (string) getenv('EVENT_LOGGING_TEST_MYSQL_DSN'),
            (string) getenv('EVENT_LOGGING_TEST_MYSQL_USER'),
            (string) getenv('EVENT_LOGGING_TEST_MYSQL_PASSWORD'),
        ) extends PDO {
            public int $tries = 0;

            public function beginTransaction(): bool
            {
                $this->tries++;

                throw AuthoritativeAuditOutboxWorkerTest::deadlock();
            }
        };

        $result = AuthoritativeAuditFactory::createOutboxWorker(MysqlTestDatabase::connect(), $this->clock(), $logPdo)->run();

        $this->assertSame([0, 1, 5], [$result->copied, $result->failed, $logPdo->tries]);
        $this->assertSame([1, '2030-01-01 10:01:00.123456', null, 'PDOException 0 40001 1213'], $this->state());
    }

    public function testAConflictInTheLogIsReportedWhenItsRollbackFails(): void
    {
        $this->record('role.assign');
        $logPdo = new class (
            (string) getenv('EVENT_LOGGING_TEST_MYSQL_DSN'),
            (string) getenv('EVENT_LOGGING_TEST_MYSQL_USER'),
            (string) getenv('EVENT_LOGGING_TEST_MYSQL_PASSWORD'),
        ) extends PDO {
            public int $tries = 0;

            /** @param array<int, mixed> $options */
            public function prepare(string $query, array $options = []): \PDOStatement|false
            {
                if (str_starts_with($query, 'INSERT')) {
                    $this->tries++;

                    throw AuthoritativeAuditOutboxWorkerTest::deadlock();
                }

                return parent::prepare($query, $options);
            }

            public function rollBack(): bool
            {
                throw new \ErrorException('Packets out of order.');
            }
        };

        $result = AuthoritativeAuditFactory::createOutboxWorker(MysqlTestDatabase::connect(), $this->clock(), $logPdo)->run();

        $this->assertSame([0, 1, 1], [$result->copied, $result->failed, $logPdo->tries]);
        $this->assertSame([1, '2030-01-01 10:01:00.123456', null, 'PDOException 0 40001 1213'], $this->state());
    }

    public function testAnUpdateOfTheQueueIsTriedAgainAfterAConflict(): void
    {
        $this->record('a long action');
        $this->connection()->exec('ALTER TABLE ' . self::LOG . ' MODIFY action VARCHAR(5) NOT NULL');
        $conflicts = 0;
        $conflict = static function () use (&$conflicts): never {
            $conflicts++;

            throw self::deadlock();
        };

        $worker = AuthoritativeAuditFactory::createOutboxWorker($this->specialConnection(beforeUpdate: $conflict), $this->clock(), maxAttempts: 1);
        $this->assertSame([1, 1], [$worker->run()->failed, $worker->status()->setAside]);

        $worker = AuthoritativeAuditFactory::createOutboxWorker($this->specialConnection(beforeUpdate: $conflict), $this->clock());
        $this->assertSame([1, 0, 2], [$worker->retrySetAside(), $worker->status()->setAside, $conflicts]);
    }

    public static function deadlock(): \PDOException
    {
        $conflict = new \PDOException('Deadlock found.');
        $conflict->errorInfo = ['40001', 1213, 'Deadlock found.'];

        return $conflict;
    }

    public function testAFailedRollbackDoesNotHideTheFirstFailure(): void
    {
        $this->record('a long action');
        $this->connection()->exec('ALTER TABLE ' . self::LOG . ' MODIFY action VARCHAR(5) NOT NULL');
        $logPdo = $this->specialConnection(fails: 'rollBack');

        AuthoritativeAuditFactory::createOutboxWorker(MysqlTestDatabase::connect(), $this->clock(), $logPdo)->run();

        $this->assertSame([1, '2030-01-01 10:01:00.123456', null, 'PDOException 22001 1406'], $this->state());
    }

    public function testEventsAreReturnedToTheQueueOneByOne(): void
    {
        $this->record('first');
        $this->record('second');
        $this->connection()->exec('RENAME TABLE ' . self::LOG . ' TO hidden_log');
        $this->assertSame(2, $this->worker(maxAttempts: 1)->run()->status->setAside);
        $this->connection()->exec('RENAME TABLE hidden_log TO ' . self::LOG);
        $other = MysqlTestDatabase::connect();
        $other->beginTransaction();
        $held = $other->query('SELECT id FROM ' . self::PENDING . ' ORDER BY id DESC LIMIT 1 FOR UPDATE');
        $this->assertNotFalse($held);
        $held->fetchAll();
        $this->connection()->exec('SET SESSION innodb_lock_wait_timeout = 1');

        // One statement for both events would undo the first one, and would lock a range while it waits for the second.
        try {
            $this->worker()->retrySetAside();
            $this->fail('The call reported success.');
        } catch (AuthoritativeAuditStorageException) {
            $this->assertSame([null, '2030-01-01 10:00:00.123456'], array_column($this->rows(self::PENDING), 'set_aside_at'));
        }
        $other->rollBack();
        $this->assertSame(1, $this->worker()->retrySetAside());
    }

    public function testAnotherWorkerAndTheRecorderDoNotWaitForAnEventInProgress(): void
    {
        $this->record('held');
        $this->record('free');
        $other = MysqlTestDatabase::connect();
        $other->beginTransaction();
        $held = $other->query('SELECT id FROM ' . self::PENDING . ' ORDER BY id LIMIT 1 FOR UPDATE');
        $this->assertNotFalse($held);
        $held->fetchAll();
        $this->connection()->exec('SET SESSION innodb_lock_wait_timeout = 1');

        $this->record('new');
        $result = $this->worker()->run();

        $this->assertSame([2, 0, 1], [$result->copied, $result->failed, $result->status->pending]);
        $this->assertSame(['free', 'new'], $this->copiedActions());
        $this->assertSame(0, $this->worker()->retrySetAside(), 'An event that was not set aside is left alone.');
        $other->rollBack();
        $this->assertSame(1, $this->worker()->run()->copied);
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testAnUnreachableDatabaseStopsTheRunWithoutAFailedAttempt(bool $loseTheLog): void
    {
        $this->record('first');
        $this->record('second');
        $pdo = MysqlTestDatabase::connect();
        $logPdo = MysqlTestDatabase::connect();
        $id = ($loseTheLog ? $logPdo : $pdo)->query('SELECT CONNECTION_ID()');
        $this->assertNotFalse($id);
        $connectionId = $id->fetchColumn();
        $this->assertIsInt($connectionId);

        // The connection is lost after the first event was copied.
        $clock = new class (new DateTimeImmutable(self::TIME), fn() => $this->connection()->exec("KILL $connectionId")) extends FixedClock {
            private int $calls = 0;

            /** @param Closure(): mixed $disconnect */
            public function __construct(DateTimeImmutable $now, private readonly Closure $disconnect)
            {
                parent::__construct($now);
            }

            public function now(): DateTimeImmutable
            {
                if (++$this->calls === 3) {
                    ($this->disconnect)();
                }

                return parent::now();
            }
        };

        try {
            @AuthoritativeAuditFactory::createOutboxWorker($pdo, $clock, $logPdo)->run();
            $this->fail('The run reported success.');
        } catch (AuthoritativeAuditStorageException) {
            $this->assertSame(['first'], $this->copiedActions());
            $this->assertSame([0, null, null, null], $this->state());
        }
        $this->assertSame(1, $this->worker()->run()->copied);
        $this->assertSame(['first', 'second'], $this->copiedActions());
    }

    /** @param Closure(PDO): mixed $prepare */
    #[DataProvider('unsuitableConnections')]
    public function testAConnectionThatDoesNotCommitByItselfIsRejected(Closure $prepare): void
    {
        $this->record('role.assign');
        $unsuitable = MysqlTestDatabase::connect();
        $prepare($unsuitable);

        foreach ([[$unsuitable, null], [$unsuitable, MysqlTestDatabase::connect()], [MysqlTestDatabase::connect(), $unsuitable]] as [$pdo, $logPdo]) {
            $worker = AuthoritativeAuditFactory::createOutboxWorker($pdo, $this->clock(), $logPdo);
            foreach ([static fn() => $worker->run(), static fn() => $worker->retrySetAside()] as $call) {
                try {
                    $call();
                    $this->fail('The call reported success.');
                } catch (AuthoritativeAuditStorageException $exception) {
                    $this->assertStringContainsString('autocommit', $exception->getMessage());
                }
            }
        }
        $this->assertSame([0, null, null, null], $this->state());
        $this->assertSame([], $this->rows(self::LOG));
    }

    /** @return iterable<string, array{Closure(PDO): mixed}> */
    public static function unsuitableConnections(): iterable
    {
        yield 'open transaction' => [static fn(PDO $pdo): bool => $pdo->beginTransaction()];
        yield 'no autocommit by statement' => [static fn(PDO $pdo): int|false => $pdo->exec('SET autocommit = 0')];
        yield 'no autocommit' => [static fn(PDO $pdo): bool => $pdo->setAttribute(PDO::ATTR_AUTOCOMMIT, 0)];
    }

    public function testTheLogCanBeInAnotherDatabase(): void
    {
        $logPdo = MysqlTestDatabase::connect();
        $name = $logPdo->query('SELECT DATABASE()');
        $this->assertNotFalse($name);
        $name = $name->fetchColumn();
        $this->assertIsString($name);
        $logPdo->exec("CREATE DATABASE {$name}_log");
        try {
            $logPdo->exec("USE {$name}_log");
            // Each database has only the tables that the worker may use there.
            $logPdo->exec('CREATE TABLE ' . self::LOG . " LIKE $name." . self::LOG);
            $this->connection()->exec('DROP TABLE ' . self::LOG);
            $this->record('first');
            $this->connection()->exec('DELETE FROM ' . self::OUTBOX);
            $this->record('second');
            $worker = AuthoritativeAuditFactory::createOutboxWorker(MysqlTestDatabase::connect(), $this->clock(), $logPdo, 1);

            $result = $worker->run();
            $this->assertSame([1, 1, 1], [$result->copied, $result->failed, $result->status->setAside]);
            $this->assertSame(1, $worker->retrySetAside());
            $this->assertSame([1, 0], [$worker->status()->pending, $worker->status()->setAside]);

            $reader = AuthoritativeAuditFactory::createReader($logPdo);
            $this->assertSame(['second'], array_column([...$reader->read()], 'action'));
        } finally {
            $logPdo->exec("DROP DATABASE {$name}_log");
        }
    }

    public function testTheWorkerAndTheRecorderNeedExactlyTheDocumentedPrivileges(): void
    {
        $recorder = [self::OUTBOX => ['INSERT'], self::PENDING => ['INSERT']];
        $record = function (PDO $pdo): bool {
            try {
                AuthoritativeAuditFactory::create($pdo, $this->clock())->record('limited', 'LOW', 'ADMIN', 1, 'user', 7, [], 'correlation');
            } catch (AuthoritativeAuditStorageException) {
                return false;
            }

            return true;
        };
        $this->assertTrue(MysqlTestDatabase::withPrivileges($recorder, $record));
        foreach (MysqlTestDatabase::withoutOne($recorder) as $missing => $others) {
            $this->assertFalse(MysqlTestDatabase::withPrivileges($others, $record), "Without $missing");
        }

        $worker = [self::OUTBOX => ['SELECT'], self::PENDING => ['SELECT', 'UPDATE', 'DELETE'], self::LOG => ['SELECT', 'INSERT', 'UPDATE']];
        $this->assertTrue(MysqlTestDatabase::withPrivileges($worker, $this->worksCompletely(...)));
        foreach (MysqlTestDatabase::withoutOne($worker) as $missing => $others) {
            $this->assertFalse(MysqlTestDatabase::withPrivileges($others, $this->worksCompletely(...)), "Without $missing");
        }
    }

    /** Tells whether a worker with this connection copies an event, sets one aside that has no outbox row, and returns it to the queue. */
    private function worksCompletely(PDO $pdo): bool
    {
        foreach ([self::OUTBOX, self::PENDING, self::LOG] as $table) {
            $this->connection()->exec("DELETE FROM $table");
        }
        $this->record('orphan');
        $this->connection()->exec('DELETE FROM ' . self::OUTBOX);
        $this->record('good');
        $worker = AuthoritativeAuditFactory::createOutboxWorker($pdo, $this->clock(), maxAttempts: 1);
        try {
            $result = $worker->run();

            return [$result->copied, $result->failed] === [1, 1] && $worker->retrySetAside() === 1;
        } catch (AuthoritativeAuditStorageException) {
            return false;
        }
    }

    /** MySQL adds a space after each number, so it returns more bytes than it received. */
    public function testAPayloadJustBelowThePacketLimitIsStoredButMySqlCannotReturnIt(): void
    {
        $limit = $this->connection()->query('SELECT @@max_allowed_packet');
        $this->assertNotFalse($limit);
        $limit = $limit->fetchColumn();
        $this->assertIsNumeric($limit);
        $payload = range(1_000_000_000, 1_000_000_000 + intdiv((int) $limit, 11) - 1000);
        $this->assertLessThan((int) $limit, strlen(json_encode($payload, JSON_THROW_ON_ERROR)));
        $isMariaDb = MysqlTestDatabase::isMariaDb($this->connection());
        $this->record('full', $payload);
        $this->record('small', [1]);

        $separate = AuthoritativeAuditFactory::createOutboxWorker(MysqlTestDatabase::connect(), $this->clock(), MysqlTestDatabase::connect())->run();
        $this->assertSame($isMariaDb ? [2, 0] : [1, 1], [$separate->copied, $separate->failed]);
        if (! $isMariaDb) {
            $error = $this->state()[3];
            $this->assertIsString($error);
            $this->assertStringContainsString('22032 3140', $error);
            // With one connection, the server copies the payload without returning it.
            $this->assertSame(1, $this->worker('2030-01-01T11:00:00+00:00')->run()->copied);
        }

        $length = $this->connection()->query('SELECT JSON_LENGTH(changes) FROM ' . self::LOG . " WHERE action = 'full'");
        $this->assertNotFalse($length);
        $this->assertEquals(count($payload), $length->fetchColumn());
        $changes = array_column([...AuthoritativeAuditFactory::createReader(MysqlTestDatabase::connect())->read()], 'changes', 'action');
        $this->assertSame([1], $changes['small']);
        $this->assertSame($isMariaDb ? $payload : null, $changes['full']);

        $this->expectException(AuthoritativeAuditStorageException::class);
        @AuthoritativeAuditFactory::create(MysqlTestDatabase::connect(), $this->clock())
            ->record('too large', 'LOW', 'ADMIN', 1, 'user', 7, ['text' => str_repeat('x', (int) $limit)], 'correlation');
    }

    /** MySQL needs several times more bytes than the text for many small values. */
    public function testThePacketLimitAlsoCountsTheFormInWhichMySqlStoresAPayload(): void
    {
        $limit = $this->connection()->query('SELECT @@max_allowed_packet');
        $this->assertNotFalse($limit);
        $limit = $limit->fetchColumn();
        $this->assertIsNumeric($limit);
        $payload = array_fill(0, intdiv((int) $limit, 8), [1]);
        $this->assertLessThan(0.6 * (int) $limit, strlen(json_encode($payload, JSON_THROW_ON_ERROR)));

        try {
            $this->record('many values', $payload);
            $stored = true;
        } catch (AuthoritativeAuditStorageException $exception) {
            $this->assertStringContainsString('max_allowed_packet', $exception->getMessage());
            $stored = false;
        }

        $this->assertSame(MysqlTestDatabase::isMariaDb($this->connection()), $stored);
        $this->assertCount($stored ? 1 : 0, $this->rows(self::OUTBOX));
    }

    public function testAMissingPendingTableFailsTheRunAndTheRecorder(): void
    {
        $this->connection()->exec('DROP TABLE ' . self::PENDING);
        foreach ([fn() => $this->worker()->run(), fn() => $this->worker()->status(), fn() => $this->worker()->retrySetAside(), fn() => $this->record('role.assign')] as $call) {
            try {
                $call();
                $this->fail('The call reported success.');
            } catch (AuthoritativeAuditStorageException $exception) {
                $this->assertNotNull($exception->getPrevious());
            }
        }
        $this->assertSame([], $this->rows(self::OUTBOX));
    }

    /**
     * Connection that reports a smaller packet size, fails at one step of a transaction, or runs code before its first
     * update.
     *
     * @param array<int, mixed> $options
     */
    private function specialConnection(array $options = [], ?int $packet = null, ?string $fails = null, ?Closure $beforeUpdate = null): PDO
    {
        $options += [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false];

        return new class (
            (string) getenv('EVENT_LOGGING_TEST_MYSQL_DSN'),
            (string) getenv('EVENT_LOGGING_TEST_MYSQL_USER'),
            (string) getenv('EVENT_LOGGING_TEST_MYSQL_PASSWORD'),
            $options,
            $packet,
            $fails,
            $beforeUpdate,
        ) extends PDO {
            /** @param array<int, mixed> $options */
            public function __construct(string $dsn, string $user, string $password, array $options, private readonly ?int $packet, private readonly ?string $fails, private ?Closure $beforeUpdate)
            {
                parent::__construct($dsn, $user, $password, $options);
            }

            /** @param array<int, mixed> $options */
            public function prepare(string $query, array $options = []): \PDOStatement|false
            {
                if ($this->beforeUpdate !== null && str_starts_with($query, 'UPDATE')) {
                    $hook = $this->beforeUpdate;
                    $this->beforeUpdate = null;
                    $hook();
                }

                return parent::prepare($this->packet === null ? $query : str_replace('@@max_allowed_packet', (string) $this->packet, $query), $options);
            }

            public function beginTransaction(): bool
            {
                return $this->fails !== 'beginTransaction' && parent::beginTransaction();
            }

            public function commit(): bool
            {
                if ($this->fails !== 'commit') {
                    return parent::commit();
                }
                parent::rollBack();

                return false;
            }

            public function rollBack(): bool
            {
                parent::rollBack();

                return $this->fails !== 'rollBack' ? true : throw new \PDOException('The rollback failed.');
            }
        };
    }

    /** @param array<mixed> $payload */
    private function record(string $action, array $payload = [], ?string $targetId = '7'): void
    {
        AuthoritativeAuditFactory::create($this->connection(), $this->clock())
            ->record($action, 'HIGH', 'ADMIN', 'admin-1', 'user', $targetId, $payload, 'correlation');
    }

    private function worker(string $now = self::TIME, int $maxAttempts = 10): AuthoritativeAuditOutboxWorker
    {
        return AuthoritativeAuditFactory::createOutboxWorker($this->connection(), new FixedClock(new DateTimeImmutable($now)), maxAttempts: $maxAttempts);
    }

    private function clock(): FixedClock
    {
        return new FixedClock(new DateTimeImmutable(self::TIME));
    }

    /** @return list<mixed> Attempts, next attempt, time of setting aside and last error of the one pending event. */
    private function state(): array
    {
        $rows = $this->rows(self::PENDING);
        $this->assertCount(1, $rows);

        return [$rows[0]['attempts'], $rows[0]['next_attempt_at'], $rows[0]['set_aside_at'], $rows[0]['last_error']];
    }

    /** @return list<mixed> */
    private function copiedActions(): array
    {
        return array_column($this->rows(self::LOG), 'action');
    }

    /** @return list<array<string, mixed>> */
    private function rows(string $table): array
    {
        $statement = $this->connection()->query("SELECT * FROM $table ORDER BY id");
        $this->assertNotFalse($statement);
        /** @var list<array<string, mixed>> $rows */
        $rows = $statement->fetchAll(PDO::FETCH_ASSOC);

        return $rows;
    }

    private function connection(): PDO
    {
        return $this->pdo ?? throw new RuntimeException('The integration connection is missing.');
    }
}
