<?php

declare(strict_types=1);

namespace Maatify\EventLogging\Common\Repository\Mysql;

use Maatify\PhpPersistence\Pagination\Enum\SortDirectionEnum;

/**
 * Builds the reads of one event table, alone or together with its archive table.
 *
 * All arguments are trusted SQL. Conditions contain values only as named parameters, which must differ for each table,
 * because a native prepared statement cannot use a name twice.
 *
 * @internal
 */
final readonly class EventTables
{
    public const string ARCHIVE_SUFFIX = '_archive';
    public const int DEFAULT_PER_PAGE = 20;
    public const int MAX_PER_PAGE = 200;

    /**
     * @param string|null $largeColumn A column whose values can be larger than the sort buffer of the server, 256 KB by
     *     default. `select()` and `page()` return it after the other columns, but keep it out of the sort. MySQL sorts with
     *     every other column that the query reads, and one such value would make the query fail for every event. A
     *     condition on this column must therefore come from `largeColumnCondition()`.
     */
    public function __construct(private string $table, private bool $includeArchive, private ?string $largeColumn = null) {}

    /**
     * Gives the direction of a page. The ID follows the direction of the time, because the index on both can only then
     * give the order. With two directions, the database would sort every row.
     *
     * @param string|null $direction Direction from the request object.
     */
    public static function direction(?string $direction): SortDirectionEnum
    {
        return $direction === 'ASC' ? SortDirectionEnum::Asc : SortDirectionEnum::Desc;
    }

    /**
     * Selects rows. With an archive, `$end` applies to each table first, so that the server merges only rows that the
     * result can contain.
     *
     * @param string $where Empty, or conditions that start with ` WHERE `.
     * @param array<string, int|string> $params
     * @param string $end Order and limit, which must start with a space and name selected columns.
     *
     * @return array{string, array<string, int|string>}
     */
    public function select(string $columns, string $where, array $params, string $end = ''): array
    {
        if (! $this->includeArchive) {
            return ["SELECT $columns{$this->largeColumnSql()} FROM {$this->table}$where$end", $params];
        }

        [$sql, $params] = $this->both($columns, $where, $params, $end);

        return [$this->largeColumn === null ? $sql : "SELECT $columns{$this->largeColumnSql()} FROM ($sql) AS all_events$end", $params];
    }

    /**
     * @param array<string, int|string> $params
     *
     * @return array{string, array<string, int|string>} The rows of both tables without the large column.
     */
    private function both(string $columns, string $where, array $params, string $end = ''): array
    {
        return [
            "(SELECT $columns FROM {$this->table}$where$end) UNION ALL (SELECT $columns FROM " . $this->table . self::ARCHIVE_SUFFIX . $this->forArchive($where) . "$end)$end",
            self::forBoth($params),
        ];
    }

    /**
     * Counts rows.
     *
     * @param string $where Empty, or conditions that start with ` WHERE `.
     * @param array<string, int|string> $params
     *
     * @return array{string, array<string, int|string>}
     */
    public function count(string $where, array $params): array
    {
        $sql = "SELECT COUNT(*) FROM {$this->table}$where";
        if (! $this->includeArchive) {
            return [$sql, $params];
        }

        return [
            "SELECT ($sql) + (SELECT COUNT(*) FROM " . $this->table . self::ARCHIVE_SUFFIX . $this->forArchive($where) . ')',
            self::forBoth($params),
        ];
    }

    /**
     * Calculates totals or groups over all rows.
     *
     * @param string $select The result.
     * @param string $columns Every column that `$select` and `$end` use.
     * @param string $where Empty, or conditions that start with ` WHERE `.
     * @param array<string, int|string> $params
     * @param string $end Grouping, order and limit, which must start with a space.
     *
     * @return array{string, array<string, int|string>}
     */
    public function aggregate(string $select, string $columns, string $where, array $params, string $end = ''): array
    {
        if (! $this->includeArchive) {
            return ["SELECT $select FROM {$this->table}$where$end", $params];
        }

        [$rows, $params] = $this->both($columns, $where, $params);

        return ["SELECT $select FROM ($rows) AS all_events$end", $params];
    }

    /**
     * Selects the rows that a page of the pagination library needs. The library adds its own order, limit and offset.
     *
     * With an archive, the rows taken from each table are limited. The limit is always high enough for the page. It can be
     * higher than necessary, because a page size below the default counts as the default here, and because the library
     * replaces a page that is too high.
     *
     * @param string $where Empty, or conditions that start with ` WHERE `.
     * @param array<string, int|string> $params
     * @param string|null $direction Direction from the request object, which replaces an invalid one by itself.
     *
     * @return array{string, array<string, int|string>}
     */
    public function page(string $columns, string $where, array $params, int|string|null $page, int|string|null $perPage, ?string $direction): array
    {
        if (! $this->includeArchive) {
            return $this->select($columns, $where, $params);
        }

        $rows = min(self::MAX_PER_PAGE, max(self::DEFAULT_PER_PAGE, (int) trim((string) $perPage)));
        $last = $rows * min(intdiv(PHP_INT_MAX, $rows), max(1, (int) trim((string) $page)));
        $order = self::direction($direction)->value;
        [$sql, $params] = $this->both($columns, $where, $params, " ORDER BY occurred_at $order, id $order LIMIT $last");

        return ["SELECT $columns{$this->largeColumnSql()} FROM ($sql) AS all_events", $params];
    }

    /**
     * Checks a condition on the large column in a lookup of its own, which keeps the column out of the sort.
     *
     * @param string $condition Condition that names no column except the large one.
     */
    public function largeColumnCondition(string $condition): string
    {
        return "(SELECT $condition FROM {$this->table} large WHERE large.id = {$this->table}.id) = 1";
    }

    /** Looks the value up for each row of the result. With the archive, the event ID finds it in the table that has it. */
    private function largeColumnSql(): string
    {
        if ($this->largeColumn === null) {
            return '';
        }

        $value = "SELECT large.{$this->largeColumn} FROM {$this->table}";
        if (! $this->includeArchive) {
            return ", ($value large WHERE large.id = {$this->table}.id) AS {$this->largeColumn}";
        }

        $sameEvent = 'large WHERE large.event_id = all_events.event_id';

        return ", COALESCE(($value $sameEvent), ($value" . self::ARCHIVE_SUFFIX . " $sameEvent)) AS {$this->largeColumn}";
    }

    /** The conditions with the table and the parameters of the archive. */
    private function forArchive(string $where): string
    {
        return (string) preg_replace("/:\w+|\b{$this->table}\b/", '$0' . self::ARCHIVE_SUFFIX, $where);
    }

    /**
     * Adds each parameter a second time, under the name that {@see self::forArchive()} gives it.
     *
     * @param array<string, int|string> $params
     *
     * @return array<string, int|string>
     */
    private static function forBoth(array $params): array
    {
        foreach ($params as $name => $value) {
            $params[$name . self::ARCHIVE_SUFFIX] = $value;
        }

        return $params;
    }
}
