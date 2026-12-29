<?php

declare(strict_types=1);

namespace Maatify\EventLogging\Tests\Regression;

use PHPUnit\Framework\TestCase;

/** The tables of the Package Reference that repeat names of the code have the same names in the same order. */
final class PackageReferenceTest extends TestCase
{
    private const array DOMAINS = ['AuthoritativeAudit', 'AuditTrail', 'SecuritySignals', 'BehaviorTrace', 'DiagnosticsTelemetry', 'DeliveryOperations'];

    public function testTheArgumentsOfRecord(): void
    {
        $expected = [];
        foreach (self::DOMAINS as $domain) {
            $required = $optional = [];
            foreach ((new \ReflectionMethod(self::type("{$domain}\\Service\\{$domain}Recorder"), 'record'))->getParameters() as $parameter) {
                if ($parameter->isOptional()) {
                    $optional[] = $parameter->getName();
                } else {
                    $required[] = $parameter->getName();
                }
            }
            $expected[$domain] = [$required, $optional];
        }

        $this->assertSame($expected, self::table('Arguments of `record()`'));
    }

    public function testTheFieldsOfTheEvents(): void
    {
        $expected = [];
        foreach (self::DOMAINS as $domain) {
            $expected["{$domain}ViewDTO"] = [self::fields("{$domain}\\DTO\\{$domain}ViewDTO")];
        }
        $expected['AuthoritativeAuditOutboxWriteDTO'] = [self::fields('AuthoritativeAudit\\DTO\\AuthoritativeAuditOutboxWriteDTO')];

        $this->assertSame($expected, self::table('Fields of an event'));
    }

    /** The Reference describes these types only as a view without its ID. */
    public function testARecordHasTheFieldsOfItsViewWithoutTheId(): void
    {
        $records = [
            'AuditTrail\\DTO\\AuditTrailRecordDTO' => 'AuditTrail\\DTO\\AuditTrailViewDTO',
            'SecuritySignals\\DTO\\SecuritySignalRecordDTO' => 'SecuritySignals\\DTO\\SecuritySignalsViewDTO',
            'BehaviorTrace\\DTO\\BehaviorTraceRecordDTO' => 'BehaviorTrace\\DTO\\BehaviorTraceViewDTO',
            'DiagnosticsTelemetry\\DTO\\DiagnosticsTelemetryRecordDTO' => 'DiagnosticsTelemetry\\DTO\\DiagnosticsTelemetryViewDTO',
            'DeliveryOperations\\DTO\\DeliveryOperationRecordDTO' => 'DeliveryOperations\\DTO\\DeliveryOperationsViewDTO',
        ];
        foreach ($records as $record => $view) {
            $this->assertSame(self::fields($view), ['id', ...self::fields($record)], $record);
        }
    }

    public function testTheValuesOfTheEnums(): void
    {
        $expected = [];
        foreach (glob(dirname(__DIR__, 2) . '/src/*/Enum/*Enum.php') ?: [] as $file) {
            $class = 'Maatify\\EventLogging\\' . basename(dirname($file, 2)) . '\\Enum\\' . basename($file, '.php');
            if (is_subclass_of($class, \BackedEnum::class)) {
                $expected[basename($file, '.php')] = [array_map(static fn(\BackedEnum $case): string => (string) $case->value, $class::cases())];
            }
        }
        $listed = self::table('Enum values');
        ksort($expected);
        ksort($listed);

        $this->assertSame($expected, $listed);
    }

    /** An index that a query names must keep its name. The archive table has its own, which only `deleteArchived()` needs. */
    public function testTheRequiredIndexes(): void
    {
        $expected = [];
        foreach (self::DOMAINS as $domain) {
            $code = implode('', array_map(file_get_contents(...), glob(dirname(__DIR__, 2) . "/src/{$domain}/Repository/Mysql/*.php") ?: []));
            preg_match_all('/\bidx_\w+/', $code, $matches);
            $indexes = array_values(array_unique($matches[0]));
            sort($indexes);
            $archive = [];
            foreach ($indexes as $index) {
                if (str_ends_with($index, '_time') && method_exists(self::type("{$domain}\\Service\\{$domain}Archiver"), 'deleteArchived')) {
                    $archive[] = substr($index, 0, -strlen('_time')) . '_archive_time';
                }
            }
            $expected[$domain] = [$indexes, $archive];
        }

        $this->assertSame($expected, self::table('Required indexes'));
    }

    /** @return class-string */
    private static function type(string $name): string
    {
        $class = "Maatify\\EventLogging\\{$name}";
        self::assertTrue(class_exists($class), $class);

        return $class;
    }

    /** @return list<string> */
    private static function fields(string $name): array
    {
        $constructor = (new \ReflectionClass(self::type($name)))->getConstructor();
        self::assertNotNull($constructor);

        return array_map(static fn(\ReflectionParameter $parameter): string => $parameter->getName(), $constructor->getParameters());
    }

    /**
     * Reads the first table under a heading.
     *
     * @return array<string, list<list<string>>> The names of every cell after the first, by the name in the first one.
     */
    private static function table(string $heading): array
    {
        $text = (string) file_get_contents(dirname(__DIR__, 2) . '/EVENT_LOGGING_PACKAGE_REFERENCE.md');
        if (preg_match('/^#+ ' . preg_quote($heading, '/') . '\n(.*?)(?=^#|\z)/ms', $text, $section) !== 1
            || preg_match('/^\|[-|]+\|\n((?:^\|.*\n)+)/m', $section[1], $rows) !== 1) {
            self::fail("No table under the heading {$heading}");
        }

        $table = [];
        foreach (explode("\n", trim($rows[1])) as $row) {
            $cells = explode(' | ', trim($row, '| '));
            $name = trim((string) array_shift($cells), '`');
            $table[$name] = array_map(static function (string $cell): array {
                preg_match_all('/`(\w+)`/', $cell, $names);

                return $names[1];
            }, $cells);
        }

        return $table;
    }
}
