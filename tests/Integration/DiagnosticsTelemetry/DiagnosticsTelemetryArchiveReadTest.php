<?php

declare(strict_types=1);

namespace Maatify\EventLogging\Tests\Integration\DiagnosticsTelemetry;

use DateTimeImmutable;
use DateTimeZone;
use Maatify\EventLogging\DiagnosticsTelemetry\Criteria\DiagnosticsTelemetryAdminQueryRequestDTO;
use Maatify\EventLogging\DiagnosticsTelemetry\Criteria\DiagnosticsTelemetryCursorDTO;
use Maatify\EventLogging\DiagnosticsTelemetry\Criteria\DiagnosticsTelemetryQueryDTO;
use Maatify\EventLogging\DiagnosticsTelemetry\Exception\DiagnosticsTelemetryStorageException;
use Maatify\EventLogging\DiagnosticsTelemetry\Factory\DiagnosticsTelemetryFactory;
use Maatify\EventLogging\DiagnosticsTelemetry\Service\DiagnosticsTelemetryReader;
use Maatify\EventLogging\Common\Enum\TrendIntervalEnum;
use Maatify\EventLogging\Common\Repository\Mysql\EventTables;
use Maatify\EventLogging\Tests\Integration\Support\MysqlTestDatabase;
use PDO;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A reader that includes the archive must answer as if no event had been moved.
 *
 * @phpstan-type Filters array{actorType?: string, actorId?: string, eventKey?: string, severity?: string, requestId?: string, correlationId?: string}
 */
#[CoversClass(EventTables::class)]
final class DiagnosticsTelemetryArchiveReadTest extends TestCase
{
    private const string EVENTS = 'maa_event_logging_diagnostics_telemetry';
    private const string ARCHIVE = 'maa_event_logging_diagnostics_telemetry_archive';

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
            $this->pdo->prepare('INSERT INTO ' . self::EVENTS . ' (id, event_id, actor_type, actor_id, event_key, severity, route_name, ip_address, user_agent, duration_ms,'
                . ' request_id, correlation_id, metadata, occurred_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')->execute([
                    $id, "event-$id", $i % 2 === 0 ? 'user' : 'admin', $i % 7 === 0 ? null : $i % 3, 'key' . $i % 4, 'severity' . $i % 3,
                    $i % 5 === 0 ? null : 'route' . $i % 5, "10.0.0.$i", "agent $i", $i % 4 === 0 || $id % 3 === 0 ? null : 7 * $id, 'req' . $i % 6, 'corr' . $i % 5, "{\"i\": $i}", sprintf('2025-01-%02d 10:00:00', 1 + $i % 10),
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
                $requests[] = new DiagnosticsTelemetryAdminQueryRequestDTO(...$filters, page: $page, perPage: $perPage, sortDirection: $direction);
            }
        }
        $read = static fn(DiagnosticsTelemetryReader $reader): array => array_map($reader->paginate(...), $requests);

        $this->assertTheArchiveChangesNothing($read);
    }

    /** @param Filters $filters */
    #[DataProvider('filters')]
    public function testCursorReadsAreTheSameAsBeforeArchiving(array $filters): void
    {
        $this->assertTheArchiveChangesNothing(static function (DiagnosticsTelemetryReader $reader) use ($filters): array {
            $found = [];
            $last = null;
            do {
                $events = $reader->find(new DiagnosticsTelemetryQueryDTO(...$filters, cursorOccurredAt: $last?->occurredAt, cursorId: $last?->id, limit: 7));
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
        $request = new DiagnosticsTelemetryAdminQueryRequestDTO(...$filters, after: new DateTimeImmutable('2025-01-02T10:00Z'), before: new DateTimeImmutable('2025-01-09T10:00Z'));

        $this->assertTheArchiveChangesNothing(static fn(DiagnosticsTelemetryReader $reader): array => [
            $reader->summarize($request),
            $reader->summarize($request, 2),
            ...$reader->trend($request, TrendIntervalEnum::DAY, new DateTimeZone('Africa/Cairo')),
        ]);
    }

    /** @return iterable<string, array{Filters}> */
    public static function filters(): iterable
    {
        yield 'none' => [[]];
        yield 'actor' => [['actorType' => 'admin', 'actorId' => '1']];
        yield 'event key' => [['eventKey' => 'key1']];
        yield 'severity' => [['severity' => 'severity1']];
        yield 'request and correlation' => [['requestId' => 'req1', 'correlationId' => 'corr1']];
    }

    public function testDatesFilterBothTables(): void
    {
        $dates = ['after' => new DateTimeImmutable('2025-01-03T10:00Z'), 'before' => new DateTimeImmutable('2025-01-06T10:00Z')];

        $this->assertTheArchiveChangesNothing(static fn(DiagnosticsTelemetryReader $reader): array => [
            $reader->paginate(new DiagnosticsTelemetryAdminQueryRequestDTO(...$dates, perPage: 5)),
            ...$reader->find(new DiagnosticsTelemetryQueryDTO(...$dates)),
        ]);
    }

    public function testReadingForwardIsTheSameAsBeforeArchiving(): void
    {
        $this->assertTheArchiveChangesNothing(static function (DiagnosticsTelemetryReader $reader): array {
            $found = [];
            $cursor = null;
            do {
                $events = [...$reader->read($cursor, 7)];
                array_push($found, ...$events);
                $last = $events === [] ? null : $events[count($events) - 1];
                $cursor = $last === null ? null : new DiagnosticsTelemetryCursorDTO($last->occurredAt, $last->id);
            } while ($cursor !== null);
            self::assertCount(60, $found);

            return $found;
        });
    }

    public function testEveryStoredValueIsReadFromBothTables(): void
    {
        $this->pdo->exec('UPDATE ' . self::EVENTS . " SET actor_id = 'Ab', route_name = 'here', ip_address = '::1', user_agent = 'agent',"
            . " duration_ms = 4294967295, metadata = '{\"a\": 1}' WHERE id IN (1, 60)");
        $this->archive();
        $columns = 'id, event_id, event_key, severity, actor_type, actor_id, correlation_id, request_id, route_name, ip_address, user_agent, duration_ms';
        $statement = $this->pdo->query("(SELECT $columns FROM " . self::EVENTS . ' WHERE id IN (1, 60)) UNION ALL'
            . " (SELECT $columns FROM " . self::ARCHIVE . ' WHERE id IN (1, 60)) ORDER BY id');
        $this->assertNotFalse($statement);
        $stored = $statement->fetchAll(PDO::FETCH_NUM);
        $this->assertCount(2, $stored);

        $read = [];
        foreach (DiagnosticsTelemetryFactory::createReader($this->pdo, includeArchive: true)->read() as $event) {
            if (in_array($event->id, [1, 60], true)) {
                $this->assertSame(['here', '::1', 'agent', 4294967295, ['a' => 1]], [
                    $event->routeName, $event->ipAddress, $event->userAgent, $event->durationMs, $event->metadata,
                ]);
                $read[$event->id] = [
                    $event->id, $event->eventId, $event->eventKey, $event->severity, $event->actorType, $event->actorId, $event->correlationId,
                    $event->requestId, $event->routeName, $event->ipAddress, $event->userAgent, $event->durationMs,
                ];
            }
        }
        ksort($read);
        $this->assertSame($stored, array_values($read));
    }

    public function testDurationsCoverBothTables(): void
    {
        $this->pdo->exec('UPDATE ' . self::EVENTS . ' SET duration_ms = CASE id WHEN 1 THEN 10 WHEN 3 THEN 21 END, event_key = IF(id IN (1, 3, 4), \'timed\', event_key)');
        $this->archive();
        $request = new DiagnosticsTelemetryAdminQueryRequestDTO(eventKey: 'timed', after: new DateTimeImmutable('2025-01-01T00:00Z'), before: new DateTimeImmutable('2025-02-01T00:00Z'));

        $timed = DiagnosticsTelemetryFactory::createReader($this->pdo, includeArchive: true)->summarize($request)->topEventKeys;

        // The average is over the two events that have a duration, one in each table.
        $this->assertCount(1, $timed);
        $this->assertSame(['timed', 3, 16, 21], [$timed[0]->value, $timed[0]->events, $timed[0]->averageDurationMs, $timed[0]->longestDurationMs]);
    }

    public function testAReaderDoesNotIncludeTheArchiveByDefault(): void
    {
        $this->archive();
        $request = new DiagnosticsTelemetryAdminQueryRequestDTO(after: new DateTimeImmutable('2025-01-01T00:00Z'), before: new DateTimeImmutable('2025-02-01T00:00Z'));
        $counts = static fn(DiagnosticsTelemetryReader $reader): array => [
            $reader->paginate($request)->total,
            $reader->paginate($request)->filtered,
            count($reader->find(new DiagnosticsTelemetryQueryDTO(limit: 100))),
            count([...$reader->read()]),
            $reader->summarize($request)->events,
        ];

        $this->assertSame([30, 30, 30, 30, 30], $counts(DiagnosticsTelemetryFactory::createReader($this->pdo)));
        $this->assertSame([60, 60, 60, 60, 60], $counts(DiagnosticsTelemetryFactory::createReader($this->pdo, includeArchive: true)));

        $this->pdo->exec('DROP TABLE ' . self::ARCHIVE);
        $this->assertSame([30, 30, 30, 30, 30], $counts(DiagnosticsTelemetryFactory::createReader($this->pdo)));
        $this->expectException(DiagnosticsTelemetryStorageException::class);
        $counts(DiagnosticsTelemetryFactory::createReader($this->pdo, includeArchive: true));
    }

    /** @param callable(DiagnosticsTelemetryReader): array<mixed> $read */
    private function assertTheArchiveChangesNothing(callable $read): void
    {
        $expected = $read(DiagnosticsTelemetryFactory::createReader($this->pdo));
        $this->assertNotEmpty($expected);
        $this->archive();

        foreach ([[], [PDO::ATTR_EMULATE_PREPARES => true], [PDO::ATTR_STRINGIFY_FETCHES => true]] as $options) {
            $this->assertEquals($expected, $read(DiagnosticsTelemetryFactory::createReader(MysqlTestDatabase::connect($options), includeArchive: true)));
        }
    }

    /** Moves half of the events, from every part of the range. */
    private function archive(): void
    {
        $this->pdo->exec('INSERT INTO ' . self::ARCHIVE . ' SELECT * FROM ' . self::EVENTS . ' WHERE id % 4 IN (1, 2)');
        $this->pdo->exec('DELETE FROM ' . self::EVENTS . ' WHERE id % 4 IN (1, 2)');
    }
}
