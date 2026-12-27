<?php

declare(strict_types=1);

namespace Maatify\EventLogging\Tests\Unit\Common\Repository\Mysql;

use Maatify\EventLogging\Common\Repository\Mysql\EventTables;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Checks the SQL. The integration tests of the domains check the results. */
#[CoversClass(EventTables::class)]
final class EventTablesTest extends TestCase
{
    private const array PARAMS = [':a' => 1, 'b' => 'x'];
    private const string WHERE = ' WHERE a > :a AND b = :b';

    public function testOneTableIsReadWithoutAChange(): void
    {
        $tables = new EventTables('events', false);

        $this->assertSame(['SELECT id FROM events' . self::WHERE . ' LIMIT 5', self::PARAMS], $tables->select('id', self::WHERE, self::PARAMS, ' LIMIT 5'));
        $this->assertSame(['SELECT COUNT(*) FROM events' . self::WHERE, self::PARAMS], $tables->count(self::WHERE, self::PARAMS));
        $this->assertSame(['SELECT SUM(id) FROM events' . self::WHERE . ' GROUP BY a', self::PARAMS], $tables->aggregate('SUM(id)', 'id, a', self::WHERE, self::PARAMS, ' GROUP BY a'));
        $this->assertSame(['SELECT id FROM events' . self::WHERE, self::PARAMS], $tables->page('id', self::WHERE, self::PARAMS, 3, 50, 'ASC'));
    }

    public function testBothTablesAreLimitedBeforeTheyAreJoined(): void
    {
        $tables = new EventTables('events', true);
        $both = [':a' => 1, 'b' => 'x', ':a_archive' => 1, 'b_archive' => 'x'];
        $archived = ' WHERE a > :a_archive AND b = :b_archive';

        $this->assertSame([
            '(SELECT id FROM events' . self::WHERE . ' LIMIT 5) UNION ALL (SELECT id FROM events_archive' . $archived . ' LIMIT 5) LIMIT 5', $both,
        ], $tables->select('id', self::WHERE, self::PARAMS, ' LIMIT 5'));
        $this->assertSame([
            'SELECT (SELECT COUNT(*) FROM events' . self::WHERE . ') + (SELECT COUNT(*) FROM events_archive' . $archived . ')', $both,
        ], $tables->count(self::WHERE, self::PARAMS));
        $this->assertSame([
            'SELECT SUM(id) FROM ((SELECT id, a FROM events' . self::WHERE . ') UNION ALL (SELECT id, a FROM events_archive' . $archived . ')) AS all_events GROUP BY a', $both,
        ], $tables->aggregate('SUM(id)', 'id, a', self::WHERE, self::PARAMS, ' GROUP BY a'));
    }

    public function testALargeColumnIsLookedUpAfterTheSort(): void
    {
        $one = new EventTables('events', false, 'data');
        $oneSql = 'SELECT id, (SELECT large.data FROM events large WHERE large.id = events.id) AS data FROM events';
        $this->assertSame([$oneSql . ' LIMIT 5', []], $one->select('id', '', [], ' LIMIT 5'));
        $this->assertSame([$oneSql, []], $one->page('id', '', [], 3, 50, 'ASC'));

        $both = new EventTables('events', true, 'data');
        $start = 'SELECT id, COALESCE((SELECT large.data FROM events large WHERE large.event_id = all_events.event_id),'
            . ' (SELECT large.data FROM events_archive large WHERE large.event_id = all_events.event_id)) AS data FROM (';
        $end = ' ORDER BY occurred_at DESC, id DESC LIMIT 20';
        $this->assertSame([
            $start . '(SELECT id FROM events LIMIT 5) UNION ALL (SELECT id FROM events_archive LIMIT 5) LIMIT 5) AS all_events LIMIT 5', [],
        ], $both->select('id', '', [], ' LIMIT 5'));
        $this->assertSame([
            $start . "(SELECT id FROM events$end) UNION ALL (SELECT id FROM events_archive$end)$end) AS all_events", [],
        ], $both->page('id', '', [], null, null, null));
        $this->assertSame([
            'SELECT COUNT(*) FROM ((SELECT id FROM events) UNION ALL (SELECT id FROM events_archive)) AS all_events', [],
        ], $both->aggregate('COUNT(*)', 'id', '', []));
    }

    public function testAConditionOnTheLargeColumnLooksItUpInTheSameTable(): void
    {
        $both = new EventTables('events', true, 'data');
        $condition = $both->largeColumnCondition('data = :events');
        $this->assertSame('(SELECT data = :events FROM events large WHERE large.id = events.id) = 1', $condition);

        $archived = '(SELECT data = :events_archive FROM events_archive large WHERE large.id = events_archive.id) = 1';
        $params = ['events' => 1, 'events_archive' => 1];
        $this->assertSame(
            ["SELECT (SELECT COUNT(*) FROM events WHERE $condition) + (SELECT COUNT(*) FROM events_archive WHERE $archived)", $params],
            $both->count(" WHERE $condition", ['events' => 1]),
        );
        $this->assertSame(
            ["SELECT n FROM ((SELECT id FROM events WHERE $condition) UNION ALL (SELECT id FROM events_archive WHERE $archived)) AS all_events", $params],
            $both->aggregate('n', 'id', " WHERE $condition", ['events' => 1]),
        );
    }

    #[DataProvider('pages')]
    public function testAPageReadsEachTableUpToItsEnd(int|string|null $page, int|string|null $perPage, ?string $direction, string $order, int $limit): void
    {
        $end = " ORDER BY occurred_at $order, id DESC LIMIT $limit";

        $this->assertSame(
            ["SELECT id FROM ((SELECT id FROM events$end) UNION ALL (SELECT id FROM events_archive$end)$end) AS all_events", []],
            (new EventTables('events', true))->page('id', '', [], $page, $perPage, $direction),
        );
    }

    /** @return iterable<string, array{int|string|null, int|string|null, string|null, string, int}> */
    public static function pages(): iterable
    {
        yield 'defaults' => [null, null, null, 'DESC', 20];
        yield 'later page' => [3, 50, 'ASC', 'ASC', 150];
        yield 'text' => ["\0 3", "\0 50\n", 'DESC', 'DESC', 150];
        yield 'fewer than the default' => [2, 5, null, 'DESC', 40];
        yield 'more than the maximum' => [2, 999, null, 'DESC', 400];
        yield 'invalid' => [-4, 'x', null, 'DESC', 20];
        yield 'larger than any table' => [PHP_INT_MAX, 200, null, 'DESC', intdiv(PHP_INT_MAX, 200) * 200];
    }
}
