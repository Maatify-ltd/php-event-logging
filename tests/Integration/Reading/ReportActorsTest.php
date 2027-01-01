<?php

declare(strict_types=1);

namespace Maatify\EventLogging\Tests\Integration\Reading;

use DateTimeImmutable;
use Maatify\EventLogging\Tests\Integration\Support\EventRows;
use Maatify\EventLogging\Tests\Integration\Support\MysqlTestDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/** Checks the number of actors of a report on a real database. */
final class ReportActorsTest extends TestCase
{
    use EventRows;

    /** MariaDB can read the literal `''` as NULL, so the count must not rely on it. MySQL has no such SQL mode. */
    #[DataProvider('domains')]
    public function testActorsWithoutAnIdAreCountedWhenAnEmptyStringIsNull(string $domain): void
    {
        $this->start($domain);
        $this->insert($domain, false, ['id' => 5, 'event_id' => 'one', 'actor_type' => 'system']);
        $this->insert($domain, false, ['id' => 6, 'event_id' => 'two', 'actor_type' => 'user', 'actor_id' => '7']);
        $actors = 2;
        if ($domain === 'DeliveryOperations') {
            $this->insert($domain, false, ['id' => 7, 'event_id' => 'id only', 'actor_id' => '9']);
            $this->insert($domain, false, ['id' => 8, 'event_id' => 'nobody']);
            $actors = 3;
        }
        if (MysqlTestDatabase::isMariaDb($this->connection())) {
            $this->connection()->exec("SET SESSION sql_mode = CONCAT(@@sql_mode, ',EMPTY_STRING_IS_NULL')");
        }

        $criteria = "Maatify\\EventLogging\\$domain\\Criteria\\{$domain}AdminQueryRequestDTO";
        $repository = "Maatify\\EventLogging\\$domain\\Repository\\Mysql\\{$domain}ReportMysqlRepository";
        $this->assertTrue(class_exists($criteria) && class_exists($repository));
        $reports = (new ReflectionClass($repository))->newInstance($this->connection());
        $this->assertTrue(method_exists($reports, 'summarize'));
        $summary = $reports->summarize((new ReflectionClass($criteria))->newInstanceArgs([
            'after' => new DateTimeImmutable('2024-01-01 00:00+00:00'),
            'before' => new DateTimeImmutable('2024-01-02 00:00+00:00'),
        ]));
        $this->assertIsObject($summary);
        $this->assertSame($actors, get_object_vars($summary)['actors']);
    }

    /** @return iterable<string, array{string}> */
    public static function domains(): iterable
    {
        foreach (array_keys(self::DOMAINS) as $domain) {
            yield $domain => [$domain];
        }
    }
}
