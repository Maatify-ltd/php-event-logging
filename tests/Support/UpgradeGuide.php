<?php

declare(strict_types=1);

namespace Maatify\EventLogging\Tests\Support;

use RuntimeException;

/** Reads the statements and the names from docs/guides/UPGRADE_FROM_EVENT_LOGGING_1.0.md, so that the tests check the guide itself. */
final class UpgradeGuide
{
    /**
     * Returns the SQL block that contains this text.
     *
     * @param string $text Text that only one block has.
     */
    public static function sql(string $text): string
    {
        return self::block('sql', $text);
    }

    /**
     * Runs a PHP example of the guide.
     *
     * @param string $text Text that only this example has.
     * @param array<string, mixed> $variables The variables that the example expects.
     */
    public static function runPhp(string $text, array $variables): void
    {
        $file = tempnam(sys_get_temp_dir(), 'guide');
        if ($file === false || file_put_contents($file, "<?php\n" . self::block('php', $text)) === false) {
            throw new RuntimeException('The example cannot be written.');
        }

        try {
            (static function (string $guideExample, array $guideVariables): void {
                extract($guideVariables);
                require $guideExample;
            })($file, $variables);
        } finally {
            unlink($file);
        }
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

    private static function block(string $language, string $text): string
    {
        preg_match_all('/^```' . $language . '\n(.*?)^```$/ms', self::text(), $blocks);
        $found = array_values(array_filter($blocks[1], static fn(string $block): bool => str_contains($block, $text)));

        return count($found) === 1 ? $found[0] : throw new RuntimeException(count($found) . " $language blocks contain: $text");
    }

    private static function text(): string
    {
        $text = file_get_contents(__DIR__ . '/../../docs/guides/UPGRADE_FROM_EVENT_LOGGING_1.0.md');

        return $text === false ? throw new RuntimeException('The guide cannot be read.') : $text;
    }
}
