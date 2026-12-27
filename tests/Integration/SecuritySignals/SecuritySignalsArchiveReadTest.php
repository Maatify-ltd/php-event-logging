<?php

declare(strict_types=1);

namespace Maatify\EventLogging\Tests\Integration\SecuritySignals;

use DateTimeImmutable;
use DateTimeZone;
use Maatify\EventLogging\SecuritySignals\Criteria\SecuritySignalsAdminQueryRequestDTO;
use Maatify\EventLogging\SecuritySignals\Criteria\SecuritySignalsCursorDTO;
use Maatify\EventLogging\SecuritySignals\Criteria\SecuritySignalsQueryDTO;
use Maatify\EventLogging\SecuritySignals\Exception\SecuritySignalsStorageException;
use Maatify\EventLogging\SecuritySignals\Factory\SecuritySignalsFactory;
use Maatify\EventLogging\SecuritySignals\Service\SecuritySignalsReader;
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
 * @phpstan-type Filters array{actorType?: string, actorId?: string, signalType?: string, severity?: string, requestId?: string, correlationId?: string}
 */
#[CoversClass(EventTables::class)]
final class SecuritySignalsArchiveReadTest extends TestCase
{
    private const string EVENTS = 'maa_event_logging_security_signals';
    private const string ARCHIVE = 'maa_event_logging_security_signals_archive';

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
            $this->pdo->prepare('INSERT INTO ' . self::EVENTS . ' (id, event_id, actor_type, actor_id, signal_type, severity, ip_address,'
                . ' request_id, correlation_id, metadata, occurred_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')->execute([
                    $id, "event-$id", $i % 2 === 0 ? 'user' : 'admin', $i % 7 === 0 ? null : $i % 3, 'signal' . $i % 4, 'severity' . $i % 3,
                    $i % 5 === 0 ? null : '10.0.0.' . $i % 5, 'req' . $i % 6, 'corr' . $i % 5, "{\"i\": $i}", sprintf('2025-01-%02d 10:00:00', 1 + $i % 10),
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
                $requests[] = new SecuritySignalsAdminQueryRequestDTO(...$filters, page: $page, perPage: $perPage, sortDirection: $direction);
            }
        }
        $read = static fn(SecuritySignalsReader $reader): array => array_map($reader->paginate(...), $requests);

        $this->assertTheArchiveChangesNothing($read);
    }

    /** @param Filters $filters */
    #[DataProvider('filters')]
    public function testCursorReadsAreTheSameAsBeforeArchiving(array $filters): void
    {
        $this->assertTheArchiveChangesNothing(static function (SecuritySignalsReader $reader) use ($filters): array {
            $found = [];
            $last = null;
            do {
                $events = $reader->find(new SecuritySignalsQueryDTO(...$filters, cursorOccurredAt: $last?->occurredAt, cursorId: $last?->id, limit: 7));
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
        $request = new SecuritySignalsAdminQueryRequestDTO(...$filters, after: new DateTimeImmutable('2025-01-02T10:00Z'), before: new DateTimeImmutable('2025-01-09T10:00Z'));

        $this->assertTheArchiveChangesNothing(static fn(SecuritySignalsReader $reader): array => [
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
        yield 'signal' => [['signalType' => 'signal1']];
        yield 'severity' => [['severity' => 'severity1']];
        yield 'request and correlation' => [['requestId' => 'req1', 'correlationId' => 'corr1']];
    }

    public function testDatesFilterBothTables(): void
    {
        $dates = ['after' => new DateTimeImmutable('2025-01-03T10:00Z'), 'before' => new DateTimeImmutable('2025-01-06T10:00Z')];

        $this->assertTheArchiveChangesNothing(static fn(SecuritySignalsReader $reader): array => [
            $reader->paginate(new SecuritySignalsAdminQueryRequestDTO(...$dates, perPage: 5)),
            ...$reader->find(new SecuritySignalsQueryDTO(...$dates)),
        ]);
    }

    public function testReadingForwardIsTheSameAsBeforeArchiving(): void
    {
        $this->assertTheArchiveChangesNothing(static function (SecuritySignalsReader $reader): array {
            $found = [];
            $cursor = null;
            do {
                $events = [...$reader->read($cursor, 7)];
                array_push($found, ...$events);
                $last = $events === [] ? null : $events[count($events) - 1];
                $cursor = $last === null ? null : new SecuritySignalsCursorDTO($last->occurredAt, $last->id);
            } while ($cursor !== null);
            self::assertCount(60, $found);

            return $found;
        });
    }

    public function testAReaderDoesNotIncludeTheArchiveByDefault(): void
    {
        $this->archive();
        $request = new SecuritySignalsAdminQueryRequestDTO(after: new DateTimeImmutable('2025-01-01T00:00Z'), before: new DateTimeImmutable('2025-02-01T00:00Z'));
        $counts = static fn(SecuritySignalsReader $reader): array => [
            $reader->paginate($request)->total,
            $reader->paginate($request)->filtered,
            count($reader->find(new SecuritySignalsQueryDTO(limit: 100))),
            count([...$reader->read()]),
            $reader->summarize($request)->events,
        ];

        $this->assertSame([30, 30, 30, 30, 30], $counts(SecuritySignalsFactory::createReader($this->pdo)));
        $this->assertSame([60, 60, 60, 60, 60], $counts(SecuritySignalsFactory::createReader($this->pdo, includeArchive: true)));

        $this->pdo->exec('DROP TABLE ' . self::ARCHIVE);
        $this->assertSame([30, 30, 30, 30, 30], $counts(SecuritySignalsFactory::createReader($this->pdo)));
        $this->expectException(SecuritySignalsStorageException::class);
        $counts(SecuritySignalsFactory::createReader($this->pdo, includeArchive: true));
    }

    /** @param callable(SecuritySignalsReader): array<mixed> $read */
    private function assertTheArchiveChangesNothing(callable $read): void
    {
        $expected = $read(SecuritySignalsFactory::createReader($this->pdo));
        $this->assertNotEmpty($expected);
        $this->archive();

        foreach ([[], [PDO::ATTR_EMULATE_PREPARES => true], [PDO::ATTR_STRINGIFY_FETCHES => true]] as $options) {
            $this->assertEquals($expected, $read(SecuritySignalsFactory::createReader(MysqlTestDatabase::connect($options), includeArchive: true)));
        }
    }

    /** Moves half of the events, from every part of the range. */
    private function archive(): void
    {
        $this->pdo->exec('INSERT INTO ' . self::ARCHIVE . ' SELECT * FROM ' . self::EVENTS . ' WHERE id % 4 IN (1, 2)');
        $this->pdo->exec('DELETE FROM ' . self::EVENTS . ' WHERE id % 4 IN (1, 2)');
    }
}
