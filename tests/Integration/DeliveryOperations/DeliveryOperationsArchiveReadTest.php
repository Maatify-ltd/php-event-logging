<?php

declare(strict_types=1);

namespace Maatify\EventLogging\Tests\Integration\DeliveryOperations;

use DateTimeImmutable;
use DateTimeZone;
use Maatify\EventLogging\DeliveryOperations\Criteria\DeliveryOperationsAdminQueryRequestDTO;
use Maatify\EventLogging\DeliveryOperations\Criteria\DeliveryOperationsCursorDTO;
use Maatify\EventLogging\DeliveryOperations\Criteria\DeliveryOperationsQueryDTO;
use Maatify\EventLogging\DeliveryOperations\Exception\DeliveryOperationsStorageException;
use Maatify\EventLogging\DeliveryOperations\Factory\DeliveryOperationsFactory;
use Maatify\EventLogging\DeliveryOperations\Service\DeliveryOperationsReader;
use Maatify\EventLogging\Common\Enum\TrendIntervalEnum;
use Maatify\EventLogging\Tests\Integration\Support\MysqlTestDatabase;
use Maatify\EventLogging\Tests\Support\FixedClock;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A reader that includes the archive must answer as if no event had been moved.
 *
 * @phpstan-type Filters array{actorType?: string, actorId?: string, channel?: string, operationType?: string, targetType?: string, targetId?: string, status?: string, deliveryId?: string, requestId?: string, correlationId?: string}
 */
final class DeliveryOperationsArchiveReadTest extends TestCase
{
    private const string EVENTS = 'maa_event_logging_delivery_operations';
    private const string ARCHIVE = 'maa_event_logging_delivery_operations_archive';

    private PDO $pdo;

    protected function setUp(): void
    {
        parent::setUp();
        $this->pdo = MysqlTestDatabase::connect();
        MysqlTestDatabase::dropTables($this->pdo);
        foreach ([self::EVENTS, self::ARCHIVE] as $table) {
            $this->pdo->exec((string) file_get_contents(__DIR__ . "/../../../schema/schema.$table.sql"));
        }

        // Several events share a time, and the archived ones lie between the others. Each event has a twin that differs only
        // in its IDs, and one of the two is archived.
        for ($id = 1; $id <= 60; ++$id) {
            $i = $id % 30;
            $this->pdo->prepare('INSERT INTO ' . self::EVENTS . ' (id, event_id, channel, operation_type, actor_type, actor_id, target_type,'
                . ' target_id, status, attempt_no, delivery_id, scheduled_at, completed_at, correlation_id, request_id, provider, provider_message_id,'
                . ' error_code, error_message, metadata, occurred_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')->execute([
                    $id, "event-$id", 'channel' . $i % 2, 'type' . $i % 4, $i % 7 === 0 ? null : 'actor' . $i % 2, $i % 7 === 0 ? null : $i % 3,
                    $i % 5 === 0 ? null : 'type' . $i % 5, $i % 5 === 0 ? null : $i % 3, 'status' . $i % 3, $i % 4, 'delivery' . $i % 10,
                    $i % 4 === 0 ? null : sprintf('2025-01-%02d 09:00:00', 1 + $i % 10), $i % 3 === 0 ? null : sprintf('2025-01-%02d 11:00:00', 1 + $i % 10),
                    'corr' . $i % 5, 'req' . $i % 6, $i % 4 === 0 ? null : 'provider' . $i % 4, "message-$i", $i % 3 === 0 ? null : 'E' . $i % 3,
                    $i % 3 === 0 ? null : "100% of $i failed", "{\"i\": $id, \"batch\": {\"no\": " . $i % 3 . '}}', sprintf('2025-01-%02d 10:00:00', 1 + $i % 10),
                ]);
        }
    }

    protected function tearDown(): void
    {
        if (isset($this->pdo)) {
            MysqlTestDatabase::dropTables($this->pdo);
        }
        parent::tearDown();
    }

    /** @param Filters $filters */
    #[DataProvider('filters')]
    public function testAPageIsTheSameAsBeforeArchiving(array $filters): void
    {
        $requests = [];
        foreach ([null, 'ASC', ' asc ', 'desc', 'bad'] as $direction) {
            foreach ([[null, null], [1, 5], ['2', '7'], ["\0 3", " 9\n"], [1, "\0 50"], [2, 21], ['+02', 1], [-1, -1], ['x', 'x'], [999, 5], [PHP_INT_MAX, 200], [str_repeat('9', 30), 999]] as [$page, $perPage]) {
                $requests[] = new DeliveryOperationsAdminQueryRequestDTO(...$filters, page: $page, perPage: $perPage, sortDirection: $direction);
            }
        }
        $read = static fn(DeliveryOperationsReader $reader): array => array_map($reader->paginate(...), $requests);

        $this->assertTheArchiveChangesNothing($read);
    }

    /** @param Filters $filters */
    #[DataProvider('filters')]
    public function testCursorReadsAreTheSameAsBeforeArchiving(array $filters): void
    {
        $this->assertTheArchiveChangesNothing(static function (DeliveryOperationsReader $reader) use ($filters): array {
            $found = [];
            $last = null;
            do {
                $events = $reader->find(new DeliveryOperationsQueryDTO(...$filters, cursorOccurredAt: $last?->occurredAt, cursorId: $last?->id, limit: 7));
                array_push($found, ...$events);
                $last = $events === [] ? null : $events[count($events) - 1];
            } while ($last !== null);

            return $found;
        });
    }

    /** @param Filters $filters */
    #[DataProvider('filters')]
    public function testReportsAreTheSameAsBeforeArchiving(array $filters): void
    {
        $request = new DeliveryOperationsAdminQueryRequestDTO(...$filters, after: new DateTimeImmutable('2025-01-02T10:00Z'), before: new DateTimeImmutable('2025-01-09T10:00Z'));

        $this->assertTheArchiveChangesNothing(static fn(DeliveryOperationsReader $reader): array => [
            $reader->summarize($request),
            $reader->summarize($request, 2),
            ...$reader->trend($request, TrendIntervalEnum::DAY, new DateTimeZone('Africa/Cairo')),
        ]);
    }

    /** @return iterable<string, array{Filters}> */
    public static function filters(): iterable
    {
        yield 'none' => [[]];
        yield 'actor' => [['actorType' => 'actor1', 'actorId' => '1']];
        yield 'operation' => [['channel' => 'channel1', 'operationType' => 'type1', 'status' => 'status1']];
        yield 'delivery' => [['deliveryId' => 'delivery1']];
        yield 'target' => [['targetType' => 'type1', 'targetId' => '1']];
        yield 'request and correlation' => [['requestId' => 'req1', 'correlationId' => 'corr1']];
    }

    public function testDatesFilterBothTables(): void
    {
        $dates = ['after' => new DateTimeImmutable('2025-01-03T10:00Z'), 'before' => new DateTimeImmutable('2025-01-06T10:00Z')];

        $this->assertTheArchiveChangesNothing(static fn(DeliveryOperationsReader $reader): array => [
            $reader->paginate(new DeliveryOperationsAdminQueryRequestDTO(...$dates, perPage: 5)),
            ...$reader->find(new DeliveryOperationsQueryDTO(...$dates)),
        ]);
    }

    public function testReadingForwardIsTheSameAsBeforeArchiving(): void
    {
        $this->assertTheArchiveChangesNothing(static function (DeliveryOperationsReader $reader): array {
            $found = [];
            $cursor = null;
            do {
                $events = [...$reader->read($cursor, 7)];
                array_push($found, ...$events);
                $last = $events === [] ? null : $events[count($events) - 1];
                $cursor = $last === null ? null : new DeliveryOperationsCursorDTO($last->occurredAt, $last->id);
            } while ($cursor !== null);
            self::assertCount(60, $found);

            return $found;
        });
    }

    /** @param array{id?: int, eventId?: string, attemptNoMin?: int, attemptNoMax?: int, deliveryId?: string, provider?: string, providerMessageId?: string, errorCode?: string, errorMessageLike?: string, metadataFilters?: array<string, int>, scheduledAfter?: DateTimeImmutable, scheduledBefore?: DateTimeImmutable, completedAfter?: DateTimeImmutable, completedBefore?: DateTimeImmutable, nullStateFilters?: array<string, bool>} $filters */
    #[DataProvider('adminFilters')]
    public function testTheOtherAdminFiltersApplyToBothTables(array $filters, int $expected): void
    {
        $dates = ['after' => new DateTimeImmutable('2025-01-01T00:00Z'), 'before' => new DateTimeImmutable('2025-02-01T00:00Z')];
        $this->assertTheArchiveChangesNothing(static function (DeliveryOperationsReader $reader) use ($filters, $dates, $expected): array {
            $page = $reader->paginate(new DeliveryOperationsAdminQueryRequestDTO(...array_merge($filters, ['perPage' => 7, 'sortDirection' => 'ASC'])));
            $summary = $reader->summarize(new DeliveryOperationsAdminQueryRequestDTO(...array_merge($filters, $dates)));
            self::assertSame([$expected, $expected], [$page->filtered, $summary->events]);

            return [$page, $summary];
        });
    }

    /** @return iterable<string, array{array<string, mixed>, int}> */
    public static function adminFilters(): iterable
    {
        yield 'archived ID' => [['id' => 1], 1];
        yield 'other ID' => [['id' => 3], 1];
        yield 'event ID' => [['eventId' => 'event-2'], 1];
        yield 'attempts' => [['attemptNoMin' => 1, 'attemptNoMax' => 2], 30];
        yield 'delivery' => [['deliveryId' => 'delivery3'], 6];
        yield 'provider' => [['provider' => 'provider1', 'providerMessageId' => 'message-5'], 2];
        yield 'error' => [['errorCode' => 'E1', 'errorMessageLike' => '% of 1 failed'], 2];
        yield 'metadata' => [['metadataFilters' => ['$.batch.no' => 1, '$.i' => 31]], 1];
        yield 'scheduled' => [['scheduledAfter' => new DateTimeImmutable('2025-01-03T09:00Z'), 'scheduledBefore' => new DateTimeImmutable('2025-01-03T09:00Z')], 4];
        yield 'completed' => [['completedAfter' => new DateTimeImmutable('2025-01-03T11:00Z'), 'completedBefore' => new DateTimeImmutable('2025-01-03T11:00Z')], 4];
        yield 'null states' => [['nullStateFilters' => ['provider' => true, 'errorCode' => false]], 10];
    }

    public function testEveryStoredValueIsReadFromBothTables(): void
    {
        $this->pdo->exec('UPDATE ' . self::EVENTS . " SET actor_type = 'user', actor_id = 'Ab', target_type = 'customer', target_id = 'aB',"
            . " scheduled_at = '2025-01-01 09:00:00.000001', completed_at = '2025-01-01 09:00:00.000002', provider = 'provider',"
            . " error_code = 'E1', error_message = 'text', attempt_no = 4294967295, delivery_id = 'dE-1' WHERE id IN (1, 60)");
        $this->archive();
        $columns = 'id, event_id, channel, operation_type, actor_type, actor_id, target_type, target_id, status, attempt_no, delivery_id, scheduled_at,'
            . ' completed_at, correlation_id, request_id, provider, provider_message_id, error_code, error_message';
        $statement = $this->pdo->query("(SELECT $columns FROM " . self::EVENTS . ' WHERE id IN (1, 60)) UNION ALL'
            . " (SELECT $columns FROM " . self::ARCHIVE . ' WHERE id IN (1, 60)) ORDER BY id');
        $this->assertNotFalse($statement);
        $stored = $statement->fetchAll(PDO::FETCH_NUM);
        $this->assertCount(2, $stored);
        foreach ($stored as $row) {
            $this->assertIsArray($row);
            $this->assertNotContains(null, $row);
        }

        $read = [];
        foreach (DeliveryOperationsFactory::createReader($this->pdo, includeArchive: true)->read() as $event) {
            if (in_array($event->id, [1, 60], true)) {
                $this->assertSame($event->id, $event->metadata['i'] ?? null);
                $read[$event->id] = [
                    $event->id, $event->eventId, $event->channel, $event->operationType, $event->actorType, $event->actorId, $event->targetType,
                    $event->targetId, $event->status, $event->attemptNo, $event->deliveryId, $event->scheduledAt?->format('Y-m-d H:i:s.u'),
                    $event->completedAt?->format('Y-m-d H:i:s.u'), $event->correlationId, $event->requestId, $event->provider,
                    $event->providerMessageId, $event->errorCode, $event->errorMessage,
                ];
            }
        }
        ksort($read);
        $this->assertSame($stored, array_values($read));
    }

    public function testTheLargestEventOfTheDefaultPolicyDoesNotStopReading(): void
    {
        foreach ([self::EVENTS, self::ARCHIVE] as $table) {
            $this->pdo->exec("DELETE FROM $table");
        }
        $recorder = DeliveryOperationsFactory::create($this->pdo, new FixedClock(new DateTimeImmutable('2025-01-01T10:00:00Z')));
        $metadata = ['a' => array_fill(0, 16370, 0.5), 'k' => 1];
        for ($i = 0; $i < 4; ++$i) {
            $recorder->record('email', 'send', 'failed', $i, metadata: $metadata, errorMessage: str_repeat('🙂', 16383));
        }
        // The event is larger than the sort buffer, so sorting it as a whole would fail in MySQL. MariaDB has a larger buffer.
        if (MysqlTestDatabase::isMariaDb($this->pdo)) {
            $this->pdo->exec('SET SESSION sort_buffer_size = 100000');
        }
        $size = MysqlTestDatabase::isMariaDb($this->pdo) ? 'LENGTH(metadata)' : 'JSON_STORAGE_SIZE(metadata)';
        $sizes = $this->pdo->query("SELECT MIN($size + LENGTH(error_message)) > @@sort_buffer_size FROM " . self::EVENTS);
        $this->assertNotFalse($sizes);
        $this->assertSame(1, $sizes->fetchColumn());
        $read = static function (DeliveryOperationsReader $reader) use ($metadata): array {
            $results = [
                [...$reader->read()],
                $reader->find(new DeliveryOperationsQueryDTO(status: 'failed')),
                $reader->paginate(new DeliveryOperationsAdminQueryRequestDTO(status: 'failed', sortDirection: 'ASC'))->items,
                $reader->paginate(new DeliveryOperationsAdminQueryRequestDTO())->items,
                $reader->paginate(new DeliveryOperationsAdminQueryRequestDTO(status: 'failed', metadataFilters: ['$.k' => 1], sortDirection: 'ASC'))->items,
                $reader->paginate(new DeliveryOperationsAdminQueryRequestDTO(metadataFilters: ['$.k' => 1, '$.a' => 0.5], sortDirection: 'ASC'))->items,
                $reader->paginate(new DeliveryOperationsAdminQueryRequestDTO(metadataFilters: ['$.k' => 1]))->items,
            ];
            foreach ($results as $events) {
                self::assertCount(4, $events);
                foreach ($events as $event) {
                    self::assertSame($metadata, $event->metadata);
                }
            }

            return $results;
        };

        $expected = $read(DeliveryOperationsFactory::createReader($this->pdo));
        $this->pdo->exec('INSERT INTO ' . self::ARCHIVE . ' SELECT * FROM ' . self::EVENTS . ' WHERE attempt_no < 2');
        $this->pdo->exec('DELETE FROM ' . self::EVENTS . ' WHERE attempt_no < 2');
        $this->assertEquals($expected, $read(DeliveryOperationsFactory::createReader($this->pdo, includeArchive: true)));
    }

    public function testAReaderDoesNotIncludeTheArchiveByDefault(): void
    {
        $this->archive();
        $request = new DeliveryOperationsAdminQueryRequestDTO(after: new DateTimeImmutable('2025-01-01T00:00Z'), before: new DateTimeImmutable('2025-02-01T00:00Z'));
        $counts = static fn(DeliveryOperationsReader $reader): array => [
            $reader->paginate($request)->total,
            $reader->paginate($request)->filtered,
            count($reader->find(new DeliveryOperationsQueryDTO(limit: 100))),
            count([...$reader->read()]),
            $reader->summarize($request)->events,
        ];

        $this->assertSame([30, 30, 30, 30, 30], $counts(DeliveryOperationsFactory::createReader($this->pdo)));
        $this->assertSame([60, 60, 60, 60, 60], $counts(DeliveryOperationsFactory::createReader($this->pdo, includeArchive: true)));

        $this->pdo->exec('DROP TABLE ' . self::ARCHIVE);
        $this->assertSame([30, 30, 30, 30, 30], $counts(DeliveryOperationsFactory::createReader($this->pdo)));
        $this->expectException(DeliveryOperationsStorageException::class);
        $counts(DeliveryOperationsFactory::createReader($this->pdo, includeArchive: true));
    }

    /** @param callable(DeliveryOperationsReader): array<mixed> $read */
    private function assertTheArchiveChangesNothing(callable $read): void
    {
        $expected = $read(DeliveryOperationsFactory::createReader($this->pdo));
        $this->assertNotEmpty($expected);
        $this->archive();

        foreach ([[], [PDO::ATTR_EMULATE_PREPARES => true], [PDO::ATTR_STRINGIFY_FETCHES => true]] as $options) {
            $this->assertEquals($expected, $read(DeliveryOperationsFactory::createReader(MysqlTestDatabase::connect($options), includeArchive: true)));
        }
    }

    /** Moves half of the events, from every part of the range. */
    private function archive(): void
    {
        $this->pdo->exec('INSERT INTO ' . self::ARCHIVE . ' SELECT * FROM ' . self::EVENTS . ' WHERE id % 4 IN (1, 2)');
        $this->pdo->exec('DELETE FROM ' . self::EVENTS . ' WHERE id % 4 IN (1, 2)');
    }
}
