<?php

declare(strict_types=1);

namespace Maatify\EventLogging\Tests\Support;

use RuntimeException;

/** Reads the statements and the names from docs/guides/UPGRADE_FROM_EVENT_LOGGING_1.0.md, so that the tests check the guide itself. */
final class UpgradeGuide
{
    /** Returns one SQL block of the guide: 0 keeps the old tables, 1 copies the events, 2 compares the counts, 3 goes back. */
    public static function sql(int $number): string
    {
        preg_match_all('/^```sql\n(.*?)^```$/ms', self::text(), $blocks);
        if (count($blocks[1]) !== 4) {
            throw new RuntimeException('The guide must have four SQL blocks.');
        }

        return $blocks[1][$number] ?? throw new RuntimeException("There is no SQL block $number.");
    }

    /**
     * Splits SQL at each line that ends with a semicolon, and leaves out lines that are only a comment.
     *
     * @return list<string>
     */
    public static function statements(string $sql): array
    {
        $sql = preg_replace('/^\s*--.*$/m', '', $sql) ?? '';

        return array_values(array_filter(array_map(trim(...), preg_split('/;\s*$/m', $sql) ?: []), static fn(string $part): bool => $part !== ''));
    }

    /** @return list<array{string, string}> The old and the new cell of each row of the table of names. */
    public static function names(): array
    {
        preg_match_all('/^\| (`[^|]+) \| ([^|]+) \|$/m', self::text(), $rows, PREG_SET_ORDER);

        return array_map(static fn(array $row): array => [$row[1], $row[2]], $rows);
    }

    private static function text(): string
    {
        $text = file_get_contents(__DIR__ . '/../../docs/guides/UPGRADE_FROM_EVENT_LOGGING_1.0.md');

        return $text === false ? throw new RuntimeException('The guide cannot be read.') : $text;
    }
}
