<?php

declare(strict_types=1);

namespace Maatify\EventLogging\Common\Repository\Mysql;

use DateTimeImmutable;
use Maatify\EventLogging\Common\DateTimeFormat;
use Maatify\EventLogging\Common\DTO\RetentionRunResultDTO;
use Maatify\EventLogging\Exception\ArchiveTableException;
use Maatify\EventLogging\Exception\RowHydrationException;
use Maatify\PhpPersistence\Transaction\Exception\TransactionExecutionException;
use PDO;
use PDOException;

/**
 * Moves old rows of one event table to its archive table, and deletes old rows of either.
 *
 * Every batch has its own transaction, so a failure leaves each event in exactly one table. Several runs can work at the
 * same time, because each one skips the rows that another holds.
 *
 * @internal
 */
final readonly class EventArchive
{
    private const int BATCH = 1000;

    /**
     * @param string $table Trusted name of the event table.
     * @param string $timeIndex Trusted name of its index on `occurred_at` and `id`. It ends in `_time`, and the index of the
     *     archive table in `_archive_time`.
     * @param string $condition Trusted SQL condition on `event`. A row leaves the event table only when it is true.
     */
    public function __construct(private PDO $pdo, private string $table, private string $timeIndex, private string $condition = '') {}

    /**
     * Moves events to the archive table.
     *
     * @param bool $keepArchived Whether a row whose event the archive already has only leaves the event table. Otherwise
     *     such a row makes the run fail.
     *
     * @throws PDOException|RowHydrationException|TransactionExecutionException|ArchiveTableException
     */
    public function move(DateTimeImmutable $before, int $limit, bool $keepArchived = false): RetentionRunResultDTO
    {
        return $this->run($this->table, $before, $limit, $this->table . EventTables::ARCHIVE_SUFFIX, $keepArchived);
    }

    /**
     * Permanently deletes events of the event table, without archiving them.
     *
     * @throws PDOException|RowHydrationException|TransactionExecutionException
     */
    public function delete(DateTimeImmutable $before, int $limit): RetentionRunResultDTO
    {
        return $this->run($this->table, $before, $limit);
    }

    /**
     * Permanently deletes events of the archive table.
     *
     * @throws PDOException|RowHydrationException|TransactionExecutionException
     */
    public function deleteArchived(DateTimeImmutable $before, int $limit): RetentionRunResultDTO
    {
        return $this->run($this->table . EventTables::ARCHIVE_SUFFIX, $before, $limit);
    }

    /**
     * @param string|null $target Table that keeps the rows, or null to delete them.
     *
     * @throws PDOException|RowHydrationException|TransactionExecutionException|ArchiveTableException
     */
    private function run(string $source, DateTimeImmutable $before, int $limit, ?string $target = null, bool $keepArchived = false): RetentionRunResultDTO
    {
        OwnTransaction::assertPossible($this->pdo, 'Moving or deleting old events');

        $columns = $target === null ? '' : $this->sharedColumns($source, $target);
        $params = [':before' => DateTimeFormat::toUtcStorage($before)];
        $limit = max(1, $limit);
        $events = 0;

        do {
            // The default level of the database would also lock the gaps between the rows, and a recorder could wait for them.
            $size = min(self::BATCH, $limit - $events);
            $count = OwnTransaction::run($this->pdo, fn(): int => $this->batch($source, $params, $size, $target, $columns, $keepArchived), readCommitted: true);
            $events += $count;
        } while ($count > 0 && $events < $limit);

        return new RetentionRunResultDTO($events, $this->rows("SELECT 1 FROM $source WHERE occurred_at < :before LIMIT 1", $params) !== []);
    }

    /**
     * Moves or deletes the oldest rows that no other run holds. It must run inside a transaction.
     *
     * @param array<string, string> $params
     * @param string|null $target Table that keeps the rows, or null to delete them.
     *
     * @return int Rows that left $source. 0 ends the run.
     *
     * @throws PDOException|RowHydrationException
     */
    private function batch(string $source, array $params, int $size, ?string $target, string $columns, bool $keepArchived): int
    {
        $ids = $this->condition === '' || $source !== $this->table
            ? $this->lockOldest($source, $params, $size)
            : $this->lockOldestWithCondition($params, $size);
        if ($ids === []) {
            return 0;
        }

        $list = implode(', ', $ids);
        if ($target !== null) {
            $new = $keepArchived ? " AND NOT EXISTS (SELECT 1 FROM $target AS kept WHERE kept.event_id = $source.event_id)" : '';
            StatementExecutor::execute($this->pdo, "INSERT INTO $target ($columns) SELECT $columns FROM $source WHERE id IN ($list)$new", []);
        }

        return StatementExecutor::execute($this->pdo, 'DELETE event FROM ' . self::chosen($list, $source), [])->rowCount();
    }

    /**
     * Without FORCE INDEX, the database can choose another index and sort the rows. It would then lock every old row, and not
     * only the chosen ones.
     *
     * @param array<string, string> $params
     *
     * @return list<int>
     *
     * @throws PDOException|RowHydrationException
     */
    private function lockOldest(string $source, array $params, int $size): array
    {
        $index = $source === $this->table ? $this->timeIndex : preg_replace('/_time$/', EventTables::ARCHIVE_SUFFIX . '$0', $this->timeIndex);

        return $this->ids("SELECT id FROM $source FORCE INDEX ($index) WHERE occurred_at < :before ORDER BY occurred_at, id LIMIT $size FOR UPDATE SKIP LOCKED", $params);
    }

    /**
     * MariaDB also locks the rows for which the condition is false. So this method finds the rows without a lock, and then
     * locks only these. It checks the condition again, because it can have changed in between.
     *
     * @param array<string, string> $params
     *
     * @return list<int>
     *
     * @throws PDOException|RowHydrationException
     */
    private function lockOldestWithCondition(array $params, int $size): array
    {
        $after = '';
        do {
            $found = $this->rows(
                "SELECT event.id, event.occurred_at FROM $this->table event FORCE INDEX ($this->timeIndex)"
                . " WHERE event.occurred_at < :before$after AND $this->condition ORDER BY event.occurred_at, event.id LIMIT $size",
                $params,
            );
            if ($found === []) {
                return [];
            }
            $ids = $this->ids(
                'SELECT event.id FROM ' . self::chosen(implode(', ', array_map(self::id(...), $found)), $this->table)
                . " WHERE $this->condition FOR UPDATE SKIP LOCKED",
                [],
            );
            // Another run can hold all of these rows. The next ones are then free.
            $last = $found[count($found) - 1];
            $params[':last_at'] = $params[':same_at'] = (new RowReader($last))->requiredString('occurred_at');
            $params[':last_id'] = (string) self::id($last);
            $after = ' AND (event.occurred_at > :last_at OR event.occurred_at = :same_at AND event.id > :last_id)';
        } while ($ids === []);

        return $ids;
    }

    /**
     * The rows of $table with these IDs, as `event`, so that a query looks up each ID and locks no other row.
     *
     * With `WHERE id IN (...)`, the database can scan the table, even with FORCE INDEX. It would then wait for rows that
     * others hold, and two runs could block each other. Without STRAIGHT_JOIN and FORCE INDEX, a join can scan it as well.
     * MySQL cannot lock rows in a query that names JSON_TABLE directly, but it can when a derived table does.
     */
    private static function chosen(string $list, string $table): string
    {
        return "(SELECT id FROM JSON_TABLE('[$list]', '$[*]' COLUMNS (id BIGINT UNSIGNED PATH '$')) AS ids) AS chosen"
            . " STRAIGHT_JOIN $table AS event FORCE INDEX (PRIMARY) ON event.id = chosen.id";
    }

    /**
     * @param array<string, string> $params
     *
     * @return list<int>
     *
     * @throws PDOException|RowHydrationException
     */
    private function ids(string $sql, array $params): array
    {
        return array_map(self::id(...), $this->rows($sql, $params));
    }

    /**
     * @param array<string, mixed> $row
     *
     * @throws RowHydrationException
     */
    private static function id(array $row): int
    {
        return (new RowReader($row))->requiredInt('id');
    }

    /**
     * Without strict mode, the database would change a value that the archive cannot hold, and a column that the archive does not
     * have would be lost with the original row.
     *
     * @return string The columns of both tables.
     *
     * @throws PDOException|RowHydrationException|ArchiveTableException
     */
    private function sharedColumns(string $source, string $target): string
    {
        $columns = [$source => [], $target => []];
        $rows = $this->rows(
            'SELECT TABLE_NAME AS table_name, COLUMN_NAME AS column_name, CONCAT_WS(\' \', COLUMN_TYPE, COLLATION_NAME, IS_NULLABLE) AS definition'
            . ' FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN (:source, :target) ORDER BY COLUMN_NAME',
            [':source' => $source, ':target' => $target],
        );
        foreach ($rows as $row) {
            $reader = new RowReader($row);
            $columns[$reader->requiredString('table_name')][$reader->requiredString('column_name')] = $reader->requiredString('definition');
        }
        if ($columns[$source] === [] || $columns[$source] !== $columns[$target]) {
            throw ArchiveTableException::differentColumns($target, $source);
        }

        return implode(', ', array_map(static fn(string $name): string => '`' . str_replace('`', '``', $name) . '`', array_keys($columns[$source])));
    }

    /**
     * @param array<string, string> $params
     *
     * @return list<array<string, mixed>>
     *
     * @throws PDOException
     */
    private function rows(string $sql, array $params): array
    {
        return StatementExecutor::fetchAll(StatementExecutor::execute($this->pdo, $sql, $params));
    }
}
