<?php

declare(strict_types=1);

namespace Maatify\EventLogging\Tests\Regression;

use Maatify\EventLogging\Tests\Support\UpgradeGuide;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use ReflectionParameter;

/** Checks the names in the upgrade guide against `maatify/event-logging` 1.0.0. The fixtures list its types with their new names, and its arguments. */
final class UpgradeGuideTest extends TestCase
{
    private const string NAMESPACE = 'Maatify\EventLogging\\';

    public function testTheGuideLeadsFromEveryOldTypeToItsNewName(): void
    {
        $lines = $this->fixture('types.txt');
        $this->assertCount(101, $lines);

        $used = [];
        foreach ($lines as $line) {
            $expected = explode(' ', $line);
            $type = array_shift($expected);
            [$row, $names] = $this->newNames($type);
            $used[$row] = true;

            $this->assertSame(array_map($this->fullName(...), $expected), $names, $type);
            foreach ($names as $name) {
                $this->assertTrue($this->exists($name), "$type leads to $name, which does not exist.");
            }
            $this->assertSame($row === -1, $this->exists(self::NAMESPACE . $type), $type);
        }
        unset($used[-1]);
        $this->assertCount(count(UpgradeGuide::names()), $used, 'A row of the guide fits no old type.');
    }

    /** The guide advises named arguments, so no argument may have lost its name. */
    public function testEveryOldArgumentKeepsItsName(): void
    {
        $lines = $this->fixture('arguments.txt');
        $this->assertCount(20, $lines);

        foreach ($lines as $line) {
            $old = explode(' ', $line);
            [$type, $method] = array_splice($old, 0, 2);
            $class = $this->newNames($type)[1][0];
            $this->assertTrue(method_exists($class, $method));
            $new = array_map(
                static fn(ReflectionParameter $parameter): string => $parameter->getName(),
                new ReflectionMethod($class, $method)->getParameters(),
            );
            $this->assertSame([], array_values(array_diff($old, $new)), "$type::$method()");
        }
    }

    /** @return list<string> */
    private function fixture(string $name): array
    {
        $lines = file(__DIR__ . '/../Fixtures/EventLogging100/' . $name, FILE_IGNORE_NEW_LINES);
        $this->assertNotFalse($lines);

        return $lines;
    }

    private function fullName(string $name): string
    {
        return str_starts_with($name, '\\') ? substr($name, 1) : self::NAMESPACE . $name;
    }

    /** @return array{int, list<string>} The number of the row, or -1 if no row fits, and the new names. */
    private function newNames(string $type): array
    {
        foreach (UpgradeGuide::names() as $number => [$old, $new]) {
            $pattern = str_replace(['\{Domain\}', '\*'], ['{Domain}', '(?<rest>\w+)'], preg_quote(trim($old, '`'), '~'));
            $pattern = preg_replace('/\{Domain\}/', '(?<domain>[A-Z][A-Za-z]+)', $pattern, 1) ?? '';
            $pattern = str_replace('{Domain}', '\k<domain>', $pattern);
            if (preg_match("~^$pattern$~", $type, $match) !== 1) {
                continue;
            }

            preg_match_all('/`([^`]+)`/', $new, $names);
            $names = array_map(
                fn(string $name): string => $this->fullName(str_replace(['{Domain}', '*'], [$match['domain'] ?? '', $match['rest'] ?? ''], $name)),
                $names[1],
            );

            return [$number, $names];
        }

        return [-1, [self::NAMESPACE . $type]];
    }

    private function exists(string $name): bool
    {
        return class_exists($name) || interface_exists($name);
    }
}
