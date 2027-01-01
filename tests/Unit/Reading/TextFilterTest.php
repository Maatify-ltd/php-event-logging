<?php

declare(strict_types=1);

namespace Maatify\EventLogging\Tests\Unit\Reading;

use Maatify\EventLogging\Exception\EventLoggingExceptionInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/** Checks the validation of `search` and `contains` and the SQL that they add, without a database, in all six domains. */
final class TextFilterTest extends TestCase
{
    private const array DOMAINS = [
        'AuthoritativeAudit', 'AuditTrail', 'SecuritySignals', 'BehaviorTrace', 'DiagnosticsTelemetry', 'DeliveryOperations',
    ];

    /** @return iterable<string, array{string, array<string, mixed>}> */
    public static function invalidFilters(): iterable
    {
        foreach (self::DOMAINS as $domain) {
            foreach ([
                'unknown field' => ['contains' => ['nope' => 'a']],
                'SQL as a field' => ['contains' => ['1=1 OR id' => 'a']],
                'time field' => ['contains' => ['occurredAt' => '2024']],
                'list' => ['contains' => ['a']],
                'number' => ['contains' => ['eventId' => 5]],
                'long entry' => ['contains' => ['eventId' => str_repeat('a', 256)]],
                'entry that is not UTF-8' => ['contains' => ['eventId' => "\xB1"]],
                'long search' => ['search' => str_repeat('a', 256)],
                'search that is not UTF-8' => ['search' => "\xB1"],
            ] as $name => $arguments) {
                yield "$domain $name" => [$domain, $arguments];
            }
        }
    }

    /** @param array<string, mixed> $arguments */
    #[DataProvider('invalidFilters')]
    public function testAnInvalidTextFilterIsRejected(string $domain, array $arguments): void
    {
        $this->expectException(EventLoggingExceptionInterface::class);

        self::request($domain, $arguments);
    }

    /** @return iterable<string, array{string}> */
    public static function domains(): iterable
    {
        foreach (self::DOMAINS as $domain) {
            yield $domain => [$domain];
        }
    }

    #[DataProvider('domains')]
    public function testTextIsTrimmedAndBlankTextIsNoFilter(string $domain): void
    {
        $blank = get_object_vars(self::request($domain, ['search' => ' ', 'contains' => ['eventId' => ' ', 'actorType' => null]]));
        $this->assertNull($blank['search']);
        $this->assertNull($blank['contains']);

        $text = str_repeat('ع', 255);
        $kept = get_object_vars(self::request($domain, ['search' => " $text ", 'contains' => ['eventId' => " $text "]]));
        $this->assertSame($text, $kept['search']);
        $this->assertSame(['eventId' => $text], $kept['contains']);
    }

    /** A new field of an event must be searchable too, so the list cannot fall behind the DTO. */
    #[DataProvider('domains')]
    public function testEveryFieldOfAnEventExceptItsTimesIsSearchable(string $domain): void
    {
        $fields = [];
        foreach (self::reflect("$domain\\DTO\\{$domain}ViewDTO")->getProperties() as $property) {
            if (! str_contains((string) $property->getType(), 'DateTime')) {
                $fields[] = $property->getName();
            }
        }

        $this->assertEqualsCanonicalizing($fields, self::reflect("$domain\\Criteria\\{$domain}AdminQueryRequestDTO")->getConstant('SEARCHABLE_FIELDS'));
    }

    #[DataProvider('domains')]
    public function testTextReachesTheSqlOnlyAsParameters(string $domain): void
    {
        $builder = self::reflect("$domain\\Builder\\{$domain}AdminQueryDescriptorBuilder")->newInstance();
        $this->assertTrue(method_exists($builder, 'buildFilteredWhereAndParams'));
        $filter = $builder->buildFilteredWhereAndParams(self::request($domain, ['contains' => ['eventId' => "a!%_'"]]));

        $this->assertSame(
            [
                'whereSql' => " WHERE CONVERT(event_id USING utf8mb4) COLLATE utf8mb4_unicode_ci LIKE :contains_event_id ESCAPE '!'",
                'params' => ['contains_event_id' => "%a!!!%!_'%"],
            ],
            $filter,
        );
    }

    /** @param array<string, mixed> $arguments */
    private static function request(string $domain, array $arguments): object
    {
        return self::reflect("$domain\\Criteria\\{$domain}AdminQueryRequestDTO")->newInstanceArgs($arguments);
    }

    /** @return ReflectionClass<object> */
    private static function reflect(string $class): ReflectionClass
    {
        $class = "Maatify\\EventLogging\\$class";
        self::assertTrue(class_exists($class));

        return new ReflectionClass($class);
    }
}
