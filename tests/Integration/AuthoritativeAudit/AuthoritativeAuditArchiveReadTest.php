<?php

declare(strict_types=1);

namespace Maatify\EventLogging\Tests\Integration\AuthoritativeAudit;

use DateTimeImmutable;
use DateTimeZone;
use Maatify\EventLogging\AuthoritativeAudit\Criteria\AuthoritativeAuditAdminQueryRequestDTO;
use Maatify\EventLogging\AuthoritativeAudit\Criteria\AuthoritativeAuditCursorDTO;
use Maatify\EventLogging\AuthoritativeAudit\Criteria\AuthoritativeAuditQueryDTO;
use Maatify\EventLogging\AuthoritativeAudit\DTO\AuthoritativeAuditViewDTO;
use Maatify\EventLogging\AuthoritativeAudit\Exception\AuthoritativeAuditStorageException;
use Maatify\EventLogging\AuthoritativeAudit\Factory\AuthoritativeAuditFactory;
use Maatify\EventLogging\AuthoritativeAudit\Service\AuthoritativeAuditReader;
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
 * @phpstan-type Filters array{actorType?: string, actorId?: string, action?: string, targetType?: string, targetId?: string, correlationId?: string}
 */
#[CoversClass(EventTables::class)]
final class AuthoritativeAuditArchiveReadTest extends TestCase
{
    private const string EVENTS = 'maa_event_logging_authoritative_audit_log';
    private const string ARCHIVE = 'maa_event_logging_authoritative_audit_log_archive';

    private PDO $pdo;

    protected function setUp(): void
    {
        parent::setUp();
        $this->pdo = MysqlTestDatabase::connect();
        MysqlTestDatabase::dropTables($this->pdo);
        foreach (['maa_event_logging_authoritative_audit', self::ARCHIVE] as $schema) {
            $this->pdo->exec((string) file_get_contents(__DIR__ . "/../../../schema/schema.$schema.sql"));
        }

        // Several events share a time, and the archived ones lie between the others. Each event has a twin that differs only
        // in its IDs, and one of the two is archived.
        for ($id = 1; $id <= 60; ++$id) {
            $i = $id % 30;
            $this->pdo->prepare('INSERT INTO ' . self::EVENTS . ' (id, event_id, actor_type, actor_id, action, target_type, target_id,'
                . ' risk_level, correlation_id, changes, occurred_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')->execute([
                    $id, "event-$id", $i % 2 === 0 ? 'user' : 'admin', $i % 7 === 0 ? null : $i % 3, 'action' . $i % 4, 'type' . $i % 5,
                    $i % 5 === 0 ? null : $i % 3, 'risk' . $i % 3, 'corr' . $i % 5, $i % 6 === 0 ? null : "{\"i\": $id}", sprintf('2025-01-%02d 10:00:00', 1 + $i % 10),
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
                $requests[] = new AuthoritativeAuditAdminQueryRequestDTO(...$filters, page: $page, perPage: $perPage, sortDirection: $direction);
            }
        }
        $read = static fn(AuthoritativeAuditReader $reader): array => array_map($reader->paginate(...), $requests);

        $this->assertTheArchiveChangesNothing($read);
    }

    /** @param Filters $filters */
    #[DataProvider('filters')]
    public function testCursorReadsAreTheSameAsBeforeArchiving(array $filters): void
    {
        $this->assertTheArchiveChangesNothing(static function (AuthoritativeAuditReader $reader) use ($filters): array {
            $found = [];
            $last = null;
            do {
                $events = $reader->find(new AuthoritativeAuditQueryDTO(...$filters, cursorOccurredAt: $last?->occurredAt, cursorId: $last?->id, limit: 7));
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
        $request = new AuthoritativeAuditAdminQueryRequestDTO(...$filters, after: new DateTimeImmutable('2025-01-02T10:00Z'), before: new DateTimeImmutable('2025-01-09T10:00Z'));

        $this->assertTheArchiveChangesNothing(static fn(AuthoritativeAuditReader $reader): array => [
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
        yield 'action' => [['action' => 'action1']];
        yield 'target' => [['targetType' => 'type1', 'targetId' => '1']];
        yield 'correlation' => [['correlationId' => 'corr1']];
    }

    public function testDatesFilterBothTables(): void
    {
        $dates = ['after' => new DateTimeImmutable('2025-01-03T10:00Z'), 'before' => new DateTimeImmutable('2025-01-06T10:00Z')];

        $this->assertTheArchiveChangesNothing(static fn(AuthoritativeAuditReader $reader): array => [
            $reader->paginate(new AuthoritativeAuditAdminQueryRequestDTO(...$dates, perPage: 5)),
            ...$reader->find(new AuthoritativeAuditQueryDTO(...$dates)),
        ]);
    }

    public function testTheEventIdFiltersBothTables(): void
    {
        $this->assertTheArchiveChangesNothing(static function (AuthoritativeAuditReader $reader): array {
            $pages = array_map(static fn(int $id) => $reader->paginate(new AuthoritativeAuditAdminQueryRequestDTO(eventId: "event-$id")), [1, 3]);
            self::assertSame([1, 1], array_column($pages, 'filtered'));

            return $pages;
        });
    }

    public function testEveryStoredValueIsReadFromBothTables(): void
    {
        $this->pdo->exec('UPDATE ' . self::EVENTS . " SET actor_id = 'Ab', correlation_id = 'corr', changes = '{\"a\": 1}',"
            . " ip_address = '::1', user_agent = 'agent' WHERE id IN (1, 60)");
        $this->archive();
        $columns = 'id, event_id, actor_type, actor_id, action, target_type, target_id, risk_level, ip_address, user_agent, correlation_id';
        $statement = $this->pdo->query("(SELECT $columns FROM " . self::EVENTS . ' WHERE id IN (1, 60)) UNION ALL'
            . " (SELECT $columns FROM " . self::ARCHIVE . ' WHERE id IN (1, 60)) ORDER BY id');
        $this->assertNotFalse($statement);
        $stored = $statement->fetchAll(PDO::FETCH_NUM);
        $this->assertCount(2, $stored);

        $read = [];
        foreach (AuthoritativeAuditFactory::createReader($this->pdo, includeArchive: true)->read() as $event) {
            if (in_array($event->id, [1, 60], true)) {
                $this->assertSame(['::1', 'agent', ['a' => 1]], [$event->ipAddress, $event->userAgent, $event->changes]);
                $read[$event->id] = [
                    $event->id, $event->eventId, $event->actorType, $event->actorId, $event->action, $event->targetType, $event->targetId,
                    $event->riskLevel, $event->ipAddress, $event->userAgent, $event->correlationId,
                ];
            }
        }
        ksort($read);
        $this->assertSame($stored, array_values($read));
    }

    public function testAPayloadThatIsLargerThanTheSortBufferDoesNotStopReading(): void
    {
        $buffer = $this->pdo->query('SELECT @@sort_buffer_size');
        $this->assertNotFalse($buffer);
        $size = $buffer->fetchColumn();
        $this->assertIsInt($size);
        foreach ([1, 3] as $id) {
            $this->pdo->exec('UPDATE ' . self::EVENTS . " SET changes = JSON_OBJECT('text', REPEAT('x', 2 * $size)) WHERE id = $id");
        }
        $this->archive();
        $reader = AuthoritativeAuditFactory::createReader($this->pdo, includeArchive: true);
        $lengths = static function (iterable $events): array {
            $lengths = [];
            foreach ($events as $event) {
                self::assertInstanceOf(AuthoritativeAuditViewDTO::class, $event);
                $text = $event->changes['text'] ?? '';
                self::assertIsString($text);
                $lengths[$event->id] = strlen($text);
            }
            ksort($lengths);

            return $lengths;
        };
        $expected = [1 => 2 * $size, 2 => 0, 3 => 2 * $size] + array_fill(4, 57, 0);

        $this->assertSame($expected, $lengths($reader->read()));
        $this->assertSame($expected, $lengths($reader->find(new AuthoritativeAuditQueryDTO(limit: 100))));
        $this->assertSame($expected, $lengths($reader->paginate(new AuthoritativeAuditAdminQueryRequestDTO(perPage: 100))->items));
    }

    public function testReadingForwardIsTheSameAsBeforeArchiving(): void
    {
        $this->assertTheArchiveChangesNothing(static function (AuthoritativeAuditReader $reader): array {
            $found = [];
            $cursor = null;
            do {
                $events = [...$reader->read($cursor, 7)];
                array_push($found, ...$events);
                $last = $events === [] ? null : $events[count($events) - 1];
                $cursor = $last === null ? null : new AuthoritativeAuditCursorDTO($last->occurredAt, $last->id);
            } while ($cursor !== null);
            self::assertCount(60, $found);

            return $found;
        });
    }

    public function testAReaderDoesNotIncludeTheArchiveByDefault(): void
    {
        $this->archive();
        $request = new AuthoritativeAuditAdminQueryRequestDTO(after: new DateTimeImmutable('2025-01-01T00:00Z'), before: new DateTimeImmutable('2025-02-01T00:00Z'));
        $counts = static fn(AuthoritativeAuditReader $reader): array => [
            $reader->paginate($request)->total,
            $reader->paginate($request)->filtered,
            count($reader->find(new AuthoritativeAuditQueryDTO(limit: 100))),
            count([...$reader->read()]),
            $reader->summarize($request)->events,
        ];

        $this->assertSame([30, 30, 30, 30, 30], $counts(AuthoritativeAuditFactory::createReader($this->pdo)));
        $this->assertSame([60, 60, 60, 60, 60], $counts(AuthoritativeAuditFactory::createReader($this->pdo, includeArchive: true)));

        $this->pdo->exec('DROP TABLE ' . self::ARCHIVE);
        $this->assertSame([30, 30, 30, 30, 30], $counts(AuthoritativeAuditFactory::createReader($this->pdo)));
        $this->expectException(AuthoritativeAuditStorageException::class);
        $counts(AuthoritativeAuditFactory::createReader($this->pdo, includeArchive: true));
    }

    /** @param callable(AuthoritativeAuditReader): array<mixed> $read */
    private function assertTheArchiveChangesNothing(callable $read): void
    {
        $expected = $read(AuthoritativeAuditFactory::createReader($this->pdo));
        $this->assertNotEmpty($expected);
        $this->archive();

        foreach ([[], [PDO::ATTR_EMULATE_PREPARES => true], [PDO::ATTR_STRINGIFY_FETCHES => true]] as $options) {
            $this->assertEquals($expected, $read(AuthoritativeAuditFactory::createReader(MysqlTestDatabase::connect($options), includeArchive: true)));
        }
    }

    /** Moves half of the events, from every part of the range. */
    private function archive(): void
    {
        $this->pdo->exec('INSERT INTO ' . self::ARCHIVE . ' SELECT * FROM ' . self::EVENTS . ' WHERE id % 4 IN (1, 2)');
        $this->pdo->exec('DELETE FROM ' . self::EVENTS . ' WHERE id % 4 IN (1, 2)');
    }
}
