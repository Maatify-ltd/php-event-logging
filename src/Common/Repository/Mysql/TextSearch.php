<?php

declare(strict_types=1);

namespace Maatify\EventLogging\Common\Repository\Mysql;

/**
 * Builds the text conditions of Admin Query: `search` over every text field of a domain, and `contains` per field.
 *
 * Text is matched as a part of the value, as the Package Reference describes. Dates have their own range filters.
 * The DeliveryOperations filter `errorMessageLike` uses the same {@see self::pattern()}.
 *
 * @internal
 */
final class TextSearch
{
    /** Longest accepted text of `search` and of one `contains` entry, in characters. */
    public const int MAX_LENGTH = 255;

    /** Columns that hold JSON. MariaDB keeps the escaped text that was written, and MySQL does not. */
    private const array JSON_COLUMNS = ['metadata', 'changes'];

    /**
     * @param list<string> $fields Trusted field names. A column has the same name in snake case.
     * @param array<string, string>|null $contains Field to text, with fields from `$fields` only.
     * @param string|null $largeColumn A column that needs {@see EventTables::largeColumnCondition()}.
     *
     * @return array{list<string>, array<string, string>} Conditions to combine with AND, and their parameters.
     */
    public static function build(
        array $fields,
        ?string $search,
        ?array $contains,
        EventTables $tables,
        ?string $largeColumn = null,
    ): array {
        $conditions = [];
        $params = [];

        foreach ($contains ?? [] as $field => $term) {
            $column = self::column($field);
            $conditions[] = self::match($column, 'contains_' . $column, $term, $params, $tables, $largeColumn);
        }

        if ($search !== null) {
            $any = [];
            foreach ($fields as $field) {
                $column = self::column($field);
                $any[] = self::match($column, 'search_' . $column, $search, $params, $tables, $largeColumn);
            }
            $conditions[] = '(' . implode(' OR ', $any) . ')';
        }

        return [$conditions, $params];
    }

    private static function column(string $field): string
    {
        return strtolower((string) preg_replace('/[A-Z]/', '_$0', $field));
    }

    /**
     * Returns the condition that finds `$term` in one column, and adds its parameters to `$params`.
     *
     * A JSON column has two parameters, one for each form in which a database keeps the term.
     *
     * @param string $name Name of the parameter in `$params`.
     * @param array<string, string> $params
     */
    private static function match(
        string $column,
        string $name,
        string $term,
        array &$params,
        EventTables $tables,
        ?string $largeColumn,
    ): string {
        $value = "CONVERT($column USING utf8mb4) COLLATE utf8mb4_unicode_ci";
        $condition = "$value LIKE :$name ESCAPE '!'";
        if (in_array($column, self::JSON_COLUMNS, true)) {
            // The text in JSON has escapes. MySQL returns only the needed ones, and MariaDB keeps those of PHP.
            $params[$name] = self::pattern(self::inJson($term, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_LINE_TERMINATORS));
            $condition = "($condition OR $value LIKE :{$name}_written ESCAPE '!')";
            $params[$name . '_written'] = self::pattern(self::inJson($term, 0));
        } else {
            $params[$name] = self::pattern($term);
        }

        return $column === $largeColumn ? $tables->largeColumnCondition($condition) : $condition;
    }

    private static function inJson(string $term, int $flags): string
    {
        // Without JSON_THROW_ON_ERROR no PHP exception leaves the package, and the substitute keeps the result a string.
        // The request objects accept only valid UTF-8, so nothing is substituted.
        return substr((string) json_encode($term, $flags | JSON_INVALID_UTF8_SUBSTITUTE), 1, -1);
    }

    /**
     * Returns the `LIKE` pattern that finds `$term` as a part of a value, for a condition with `ESCAPE '!'`.
     *
     * `%` and `_` have no special meaning. The escape character `!` works in every SQL mode, unlike a backslash.
     */
    public static function pattern(string $term): string
    {
        return '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $term) . '%';
    }
}
