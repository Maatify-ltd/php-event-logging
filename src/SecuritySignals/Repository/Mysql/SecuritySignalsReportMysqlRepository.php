<?php

declare(strict_types=1);

namespace Maatify\EventLogging\SecuritySignals\Repository\Mysql;

use DateTimeZone;
use Maatify\EventLogging\SecuritySignals\Builder\SecuritySignalsAdminQueryDescriptorBuilder;
use Maatify\EventLogging\SecuritySignals\Criteria\SecuritySignalsAdminQueryRequestDTO;
use Maatify\EventLogging\SecuritySignals\DTO\SecuritySignalsSummaryDTO;
use Maatify\EventLogging\SecuritySignals\Exception\SecuritySignalsAdminQueryInvalidArgumentException;
use Maatify\EventLogging\SecuritySignals\Exception\SecuritySignalsStorageException;
use Maatify\EventLogging\SecuritySignals\Repository\SecuritySignalsReportInterface;
use Maatify\EventLogging\Common\DTO\ActorCountDTO;
use Maatify\EventLogging\Common\DTO\ValueCountDTO;
use Maatify\EventLogging\Common\Enum\TrendIntervalEnum;
use Maatify\EventLogging\Common\Repository\Mysql\EventTables;
use Maatify\EventLogging\Common\Repository\Mysql\RowReader;
use Maatify\EventLogging\Common\Repository\Mysql\StatementExecutor;
use Maatify\EventLogging\Common\TrendPeriods;
use Maatify\EventLogging\Exception\RowHydrationException;
use PDO;
use PDOException;

/**
 * Counts the events of the table `maa_event_logging_security_signals`, and of its archive table if the host wants it.
 * It never starts or ends a transaction.
 */
final class SecuritySignalsReportMysqlRepository implements SecuritySignalsReportInterface
{
    private const string COLUMNS = 'signal_type, severity, actor_type, actor_id, ip_address, occurred_at';
    private const int MAX_TOP = 100;

    private SecuritySignalsAdminQueryDescriptorBuilder $filters;
    private EventTables $tables;

    /** @param bool $includeArchive Whether to count the archive table as well, which must then exist. */
    public function __construct(private PDO $pdo, bool $includeArchive = false)
    {
        $this->tables = new EventTables('maa_event_logging_security_signals', $includeArchive);
        $this->filters = new SecuritySignalsAdminQueryDescriptorBuilder();
    }

    public function summarize(SecuritySignalsAdminQueryRequestDTO $request, int $top = 10): SecuritySignalsSummaryDTO
    {
        if ($request->after === null || $request->before === null) {
            throw SecuritySignalsAdminQueryInvalidArgumentException::missingDateRange();
        }
        if ($top < 1 || $top > self::MAX_TOP) {
            throw SecuritySignalsAdminQueryInvalidArgumentException::invalidTop(self::MAX_TOP);
        }

        try {
            // COUNT(DISTINCT) skips a row with a null, so a space stands for a missing ID: MariaDB can read '' as null, and an ID
            // is never blank.
            $totals = new RowReader($this->rows(
                "COUNT(*) AS events, COUNT(DISTINCT actor_type, COALESCE(actor_id, ' ')) AS actors",
                $request,
            )[0] ?? []);

            return new SecuritySignalsSummaryDTO(
                events: $totals->requiredInt('events'),
                actors: $totals->requiredInt('actors'),
                topSignalTypes: $this->topValues('signal_type', $request, $top),
                topSeverities: $this->topValues('severity', $request, $top),
                topActors: array_map(
                    static function (array $row): ActorCountDTO {
                        $reader = new RowReader($row);

                        return new ActorCountDTO($reader->requiredString('actor_type'), $reader->nullableId('actor_id'), $reader->requiredInt('events'));
                    },
                    $this->topRows('actor_type, actor_id', $request, $top),
                ),
                topIpAddresses: $this->topValues('ip_address', $request, $top),
            );
        } catch (PDOException|RowHydrationException $e) {
            throw self::storageFailure($e);
        }
    }

    public function trend(SecuritySignalsAdminQueryRequestDTO $request, TrendIntervalEnum $interval, DateTimeZone $timeZone): array
    {
        if ($request->after === null || $request->before === null) {
            throw SecuritySignalsAdminQueryInvalidArgumentException::missingDateRange();
        }

        $periods = TrendPeriods::between($request->after, $request->before, $interval, $timeZone)
            ?? throw SecuritySignalsAdminQueryInvalidArgumentException::tooManyPeriods(TrendPeriods::MAX);

        try {
            return $periods->points($this->rows(
                $periods->numberSql('occurred_at') . ' AS period, COUNT(*) AS events',
                $request,
                ' GROUP BY period',
            ));
        } catch (PDOException|RowHydrationException $e) {
            throw self::storageFailure($e);
        }
    }

    /**
     * @return list<ValueCountDTO>
     *
     * @throws PDOException
     * @throws RowHydrationException
     */
    private function topValues(string $column, SecuritySignalsAdminQueryRequestDTO $request, int $top): array
    {
        return array_map(
            static function (array $row) use ($column): ValueCountDTO {
                $reader = new RowReader($row);
                // Only the IP address is optional.
                $value = $column === 'ip_address' ? $reader->nullableString($column) : $reader->requiredString($column);

                return new ValueCountDTO($value, $reader->requiredInt('events'));
            },
            $this->topRows($column, $request, $top),
        );
    }

    /**
     * @param string $columns Trusted column names to group by.
     *
     * @return list<array<string, mixed>>
     *
     * @throws PDOException
     */
    private function topRows(string $columns, SecuritySignalsAdminQueryRequestDTO $request, int $top): array
    {
        return $this->rows("$columns, COUNT(*) AS events", $request, " GROUP BY $columns ORDER BY events DESC, $columns LIMIT $top");
    }

    /**
     * @param string $select Trusted SQL.
     * @param string $end Trusted SQL that follows the filters.
     *
     * @return list<array<string, mixed>>
     *
     * @throws PDOException
     */
    private function rows(string $select, SecuritySignalsAdminQueryRequestDTO $request, string $end = ''): array
    {
        $filtered = $this->filters->buildFilteredWhereAndParams($request);

        [$sql, $params] = $this->tables->aggregate($select, self::COLUMNS, $filtered['whereSql'], $filtered['params'], $end);

        return StatementExecutor::fetchAll(StatementExecutor::execute($this->pdo, $sql, $params));
    }

    private static function storageFailure(PDOException|RowHydrationException $e): SecuritySignalsStorageException
    {
        return new SecuritySignalsStorageException(
            message: ($e instanceof PDOException ? 'Failed to query SecuritySignals records: ' : 'Failed to map SecuritySignals row: ') . $e->getMessage(),
            previous: $e,
        );
    }
}
