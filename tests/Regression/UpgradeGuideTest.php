<?php

declare(strict_types=1);

namespace Maatify\EventLogging\Tests\Regression;

use Maatify\EventLogging\Tests\Support\UpgradeGuide;
use PHPUnit\Framework\TestCase;

/** Checks the names in the upgrade guide against every type of `maatify/event-logging` 1.0.0. */
final class UpgradeGuideTest extends TestCase
{
    private const string NAMESPACE = 'Maatify\EventLogging\\';

    public function testTheGuideLeadsFromEveryOldTypeToAnExistingOne(): void
    {
        $types = file(__DIR__ . '/../Fixtures/EventLogging100/types.txt', FILE_IGNORE_NEW_LINES);
        $this->assertNotFalse($types);
        $this->assertCount(101, $types);

        $used = [];
        foreach ($types as $type) {
            [$row, $names] = $this->newNames($type);
            $used[$row] = true;
            if ($row >= 0) {
                $this->assertFalse($this->exists(self::NAMESPACE . $type), "$type has not changed.");
            }
            $this->assertNotSame([], $names, $type);
            foreach ($names as $name) {
                $this->assertTrue($this->exists($name), "$type leads to $name, which does not exist.");
            }
        }
        unset($used[-1]);
        $this->assertCount(count(UpgradeGuide::names()), $used, 'A row of the guide fits no old type.');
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
            $names = array_map(static function (string $name) use ($match): string {
                $name = str_replace(['{Domain}', '*'], [$match['domain'] ?? '', $match['rest'] ?? ''], $name);

                return str_starts_with($name, '\\') ? substr($name, 1) : self::NAMESPACE . $name;
            }, $names[1]);

            return [$number, $names];
        }

        return [-1, [self::NAMESPACE . $type]];
    }

    private function exists(string $name): bool
    {
        return class_exists($name) || interface_exists($name);
    }
}
