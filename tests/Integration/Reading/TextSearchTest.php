<?php

declare(strict_types=1);

namespace Maatify\EventLogging\Tests\Integration\Reading;

use DateTimeImmutable;
use Maatify\EventLogging\Common\DTO\TrendPointDTO;
use Maatify\EventLogging\Common\Enum\TrendIntervalEnum;
use Maatify\EventLogging\Tests\Integration\Support\EventRows;
use Maatify\EventLogging\Tests\Integration\Support\MysqlTestDatabase;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/** Checks `search` and `contains` on a real database: every searchable field of all six domains, with and without the archive. */
final class TextSearchTest extends TestCase
{
    use EventRows;

    private const array NUMBERS = ['id', 'attemptNo', 'durationMs'];
    private const array JSON_FIELDS = ['metadata', 'changes'];

    #[DataProvider('fields')]
    public function testSearchAndContainsFindAPartOfEveryField(string $domain, string $field): void
    {
        $number = in_array($field, self::NUMBERS, true);
        $json = in_array($field, self::JSON_FIELDS, true);
        $value = $number ? 7_654_321 : ($json ? '{"key":"xxNeedlexx"}' : 'xxNeedlexx');
        $term = $number ? '5432' : 'nEEDLe';

        foreach ([false, true] as $archive) {
            $this->start($domain);
            $this->insert($domain, $archive, ['id' => 5, 'event_id' => 'match', self::column($field) => $value]);
            $this->insert($domain, false, ['id' => 6, 'event_id' => 'other']);
            $expected = $field === 'eventId' ? [$value] : ['match'];

            $this->assertSame($expected, $this->ids($domain, ['contains' => [$field => $term]], $archive));
            $this->assertSame($expected, $this->ids($domain, ['search' => $term], $archive));
            MysqlTestDatabase::dropTables($this->connection());
            $this->pdo = null;
        }
    }

    /** @return iterable<string, array{string, string}> */
    public static function fields(): iterable
    {
        foreach (array_keys(self::DOMAINS) as $domain) {
            $fields = self::criteria($domain)->getConstant('SEARCHABLE_FIELDS');
            self::assertIsArray($fields);
            foreach ($fields as $field) {
                self::assertIsString($field);
                yield "$domain $field" => [$domain, $field];
            }
        }
    }

    #[DataProvider('domains')]
    public function testWildcardsAreOrdinaryCharacters(string $domain): void
    {
        $this->start($domain);
        $this->insert($domain, false, ['id' => 5, 'event_id' => 'match', 'user_agent_or_type' => 'a_%\\b']);
        $this->insert($domain, false, ['id' => 6, 'event_id' => 'other', 'user_agent_or_type' => 'aXYZb']);

        $this->assertSame(['match'], $this->ids($domain, ['search' => '_%\\']));
    }

    /** A backslash escapes nothing in this SQL mode, so no condition may rely on it. */
    #[DataProvider('domains')]
    public function testTextFiltersWorkWhenABackslashEscapesNothing(string $domain): void
    {
        $this->start($domain);
        $this->connection()->exec("SET SESSION sql_mode = CONCAT(@@sql_mode, ',NO_BACKSLASH_ESCAPES')");
        $values = ['id' => 5, 'event_id' => 'match', 'user_agent_or_type' => 'a!_%\\b'];
        if ($domain === 'DeliveryOperations') {
            $values['error_message'] = 'a!_%\\b';
        }
        $this->insert($domain, false, $values);
        $this->insert($domain, false, ['id' => 6, 'event_id' => 'other', 'user_agent_or_type' => 'aXYZb']);

        $this->assertSame(['match'], $this->ids($domain, ['search' => '!_%\\']));
        if ($domain === 'DeliveryOperations') {
            $this->assertSame(['match'], $this->ids($domain, ['errorMessageLike' => '!_%\\']));
        }
    }

    /** MariaDB keeps the escapes that JSON was written with, and MySQL does not. */
    #[DataProvider('jsonDomains')]
    public function testTextInJsonIsFoundAsTheHostWroteIt(string $domain, string $column): void
    {
        $this->start($domain);
        $this->insert($domain, false, ['id' => 5, 'event_id' => 'match', $column => json_encode(['name' => 'محمد "a/b"'], JSON_THROW_ON_ERROR)]);
        $this->insert($domain, false, ['id' => 6, 'event_id' => 'other']);

        foreach (['حم', '"a/b"'] as $term) {
            $this->assertSame(['match'], $this->ids($domain, ['search' => $term]), $term);
        }
    }

    /** @return iterable<string, array{string, string}> */
    public static function jsonDomains(): iterable
    {
        foreach (array_keys(self::DOMAINS) as $domain) {
            yield $domain => [$domain, $domain === 'AuthoritativeAudit' ? 'changes' : 'metadata'];
        }
    }

    #[DataProvider('domains')]
    public function testEveryContainsEntryAndTheOtherFiltersMustMatch(string $domain): void
    {
        $this->start($domain);
        $first = $domain === 'DeliveryOperations' ? 'operationType' : 'actorType';
        $column = self::column($first);
        $this->insert($domain, false, ['id' => 5, 'event_id' => 'both', $column => 'xx-left', 'correlation_id' => 'xx-right']);
        $this->insert($domain, false, ['id' => 6, 'event_id' => 'one', $column => 'xx-left', 'correlation_id' => 'none']);
        $this->insert($domain, false, ['id' => 7, 'event_id' => 'swapped', $column => 'xx-right', 'correlation_id' => 'xx-left']);

        $contains = [$first => 'left', 'correlationId' => 'right'];
        $this->assertSame(['both'], $this->ids($domain, ['contains' => $contains]));
        $this->assertSame(['one', 'both'], $this->ids($domain, ['contains' => [$first => 'left']]));
        $this->assertSame(['both'], $this->ids($domain, ['search' => 'right', 'contains' => [$first => 'left']]));
        $this->assertSame(['one'], $this->ids($domain, ['search' => 'left', 'correlationId' => 'none']));
        $this->assertSame([], $this->ids($domain, ['search' => 'right', 'correlationId' => 'none']));
    }

    /** A report counts the events of a page, also with the archive and with text in a large column. */
    #[DataProvider('jsonDomains')]
    public function testReportsCountWhatAPageFinds(string $domain, string $column): void
    {
        $this->start($domain);
        $this->insert($domain, true, ['id' => 5, 'event_id' => 'old', $column => '{"k":"needle"}']);
        $this->insert($domain, false, ['id' => 6, 'event_id' => 'new', $column => '{"k":"needle"}']);
        $this->insert($domain, false, ['id' => 7, 'event_id' => 'other']);
        $range = ['after' => new DateTimeImmutable('2024-01-01 00:00+00:00'), 'before' => new DateTimeImmutable('2024-01-02 00:00+00:00')];

        foreach ([['search' => 'needle'], ['contains' => [$column => 'needle']]] as $filter) {
            $this->assertCount(2, $this->ids($domain, $filter + $range, true));
            $reports = self::reflect("$domain\\Repository\\Mysql\\{$domain}ReportMysqlRepository")->newInstance($this->pdo, true);
            $this->assertTrue(method_exists($reports, 'summarize'));
            $summary = $reports->summarize(self::criteria($domain)->newInstanceArgs($filter + $range));
            $this->assertIsObject($summary);
            $this->assertSame(2, get_object_vars($summary)['events']);
        }
    }

    /** The one documented difference between the databases. */
    #[DataProvider('jsonDomains')]
    public function testOnlyMySqlIgnoresAccentsOfEscapedLettersInJson(string $domain, string $column): void
    {
        $this->start($domain);
        $this->insert($domain, false, ['id' => 5, 'event_id' => 'match', $column => json_encode(['name' => 'café'], JSON_THROW_ON_ERROR)]);

        $expected = MysqlTestDatabase::isMariaDb($this->connection()) ? [] : ['match'];
        $this->assertSame($expected, $this->ids($domain, ['search' => 'cafe']));
        $this->assertSame(['match'], $this->ids($domain, ['search' => 'café']));
    }

    /** The host gives the range in its own time zone, and the reports count the same events as a page. */
    #[DataProvider('domains')]
    public function testSearchCombinesWithADateRangeOfAnyTimeZone(string $domain): void
    {
        $this->start($domain);
        $this->insert($domain, false, ['id' => 5, 'event_id' => 'needle in', 'occurred_at' => '2024-01-01 12:00:00.000000']);
        $this->insert($domain, false, ['id' => 6, 'event_id' => 'needle out', 'occurred_at' => '2024-01-01 14:00:00.000000']);
        $this->insert($domain, false, ['id' => 7, 'event_id' => 'other', 'occurred_at' => '2024-01-01 12:00:00.000000']);

        foreach (['+03:00' => ['15:00', '16:00'], '-05:00' => ['07:00', '08:00'], '+00:00' => ['12:00', '13:00']] as $zone => [$from, $to]) {
            $criteria = [
                'search' => 'needle',
                'after' => new DateTimeImmutable("2024-01-01 $from$zone"),
                'before' => new DateTimeImmutable("2024-01-01 $to$zone"),
            ];
            $this->assertSame(['needle in'], $this->ids($domain, $criteria), $zone);

            $reports = self::reflect("$domain\\Repository\\Mysql\\{$domain}ReportMysqlRepository")->newInstance($this->pdo);
            $this->assertTrue(method_exists($reports, 'trend'));
            $trend = $reports->trend(
                self::criteria($domain)->newInstanceArgs($criteria),
                TrendIntervalEnum::DAY,
                new \DateTimeZone($zone),
            );
            $this->assertIsArray($trend);
            $count = 0;
            foreach ($trend as $point) {
                $this->assertInstanceOf(TrendPointDTO::class, $point);
                $count += $point->events;
            }
            $this->assertSame(1, $count, $zone);
        }
    }

    /** @return iterable<string, array{string}> */
    public static function domains(): iterable
    {
        foreach (array_keys(self::DOMAINS) as $domain) {
            yield $domain => [$domain];
        }
    }

    /**
     * @param array<string, mixed> $criteria
     * @return list<string>
     */
    private function ids(string $domain, array $criteria, bool $archive = false): array
    {
        $repository = self::reflect("$domain\\Repository\\Mysql\\{$domain}AdminQueryMysqlRepository")->newInstance($this->pdo, $archive);
        $this->assertTrue(method_exists($repository, 'paginate'));
        $page = $repository->paginate(self::criteria($domain)->newInstanceArgs($criteria));
        $this->assertIsObject($page);
        ['items' => $items, 'filtered' => $filtered] = get_object_vars($page);
        $this->assertIsArray($items);
        $this->assertSame(count($items), $filtered);

        $ids = [];
        foreach ($items as $item) {
            $this->assertIsObject($item);
            $id = get_object_vars($item)['eventId'];
            $this->assertIsString($id);
            $ids[] = $id;
        }

        return $ids;
    }

    /** @return ReflectionClass<object> */
    private static function criteria(string $domain): ReflectionClass
    {
        return self::reflect("$domain\\Criteria\\{$domain}AdminQueryRequestDTO");
    }

    /** @return ReflectionClass<object> */
    private static function reflect(string $class): ReflectionClass
    {
        $class = "Maatify\\EventLogging\\$class";
        self::assertTrue(class_exists($class));

        return new ReflectionClass($class);
    }
}
