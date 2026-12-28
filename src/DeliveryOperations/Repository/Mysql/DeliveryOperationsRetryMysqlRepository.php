<?php

declare(strict_types=1);

namespace Maatify\EventLogging\DeliveryOperations\Repository\Mysql;

use DateTimeImmutable;
use Maatify\EventLogging\Common\DateTimeFormat;
use Maatify\EventLogging\Common\Repository\Mysql\EventTables;
use Maatify\EventLogging\Common\Repository\Mysql\OwnTransaction;
use Maatify\EventLogging\Common\Repository\Mysql\RowReader;
use Maatify\EventLogging\Common\Repository\Mysql\StatementExecutor;
use Maatify\EventLogging\DeliveryOperations\Criteria\DeliveryOperationsCursorDTO;
use Maatify\EventLogging\DeliveryOperations\DTO\DeliveryOperationsViewDTO;
use Maatify\EventLogging\DeliveryOperations\Enum\DeliveryStatusEnum;
use Maatify\EventLogging\DeliveryOperations\Exception\DeliveryOperationsStorageException;
use Maatify\EventLogging\DeliveryOperations\Mapper\DeliveryOperationsRowMapper;
use Maatify\EventLogging\DeliveryOperations\Repository\DeliveryOperationsRetryInterface;
use Maatify\EventLogging\Exception\RowHydrationException;
use PDO;
use PDOException;
use Ramsey\Uuid\Uuid;

/**
 * Uses the table `maa_event_logging_delivery_operations`. It only adds events and changes none.
 *
 * @internal
 */
final readonly class DeliveryOperationsRetryMysqlRepository implements DeliveryOperationsRetryInterface
{
    private const string TABLE = 'maa_event_logging_delivery_operations';
    /** Statuses of a delivery that is not finished. It is due again when the scheduled time of the event has come. */
    private const string OPEN = "('RETRYING', 'SENDING')";
    /**
     * Condition for an open event that is the state of its delivery. The state is the last event, without the late results of
     * old attempts: open events with a lower attempt number than an earlier event. So no event has a higher number, and no
     * later one is a result or has the same number.
     * Without FORCE INDEX, the database can read the whole table for each event while its statistics are old, such as after
     * many events were added at once.
     */
    private const string IS_OPEN_STATE = 'NOT EXISTS (SELECT 1 FROM ' . self::TABLE . ' other FORCE INDEX (idx_delivery_ops_delivery) WHERE other.delivery_id = ' . self::TABLE . '.delivery_id'
        . ' AND (other.attempt_no > ' . self::TABLE . '.attempt_no OR other.id > ' . self::TABLE . '.id AND (other.status NOT IN ' . self::OPEN
        . ' OR other.attempt_no = ' . self::TABLE . '.attempt_no)))';
    /**
     * Condition for a result that is the state of its delivery: every later event is the late result of an old attempt. An
     * event with a higher number that comes even later is no late result itself, so its place does not matter.
     */
    private const string IS_FINAL_STATE = 'NOT EXISTS (SELECT 1 FROM ' . self::TABLE . ' later FORCE INDEX (idx_delivery_ops_delivery) WHERE later.delivery_id = ' . self::TABLE . '.delivery_id'
        . ' AND later.id > ' . self::TABLE . '.id AND (later.status NOT IN ' . self::OPEN . ' OR NOT EXISTS (SELECT 1 FROM ' . self::TABLE . ' higher FORCE INDEX (idx_delivery_ops_delivery)'
        . ' WHERE higher.delivery_id = later.delivery_id AND higher.attempt_no > later.attempt_no)))';

    private DeliveryOperationsRowMapper $mapper;
    private EventTables $tables;

    public function __construct(private PDO $pdo)
    {
        $this->mapper = new DeliveryOperationsRowMapper();
        $this->tables = new EventTables(self::TABLE, false, 'metadata');
    }

    public function due(DateTimeImmutable $now, int $limit): array
    {
        return $this->guard(function () use ($now, $limit): array {
            $this->requireOwnTransactions();
            $rows = $this->rows(
                'SELECT id FROM ' . self::TABLE . ' WHERE status IN ' . self::OPEN . ' AND scheduled_at <= :now AND delivery_id IS NOT NULL AND ' . self::IS_OPEN_STATE
                . ' ORDER BY scheduled_at, id LIMIT ' . max(1, $limit),
                [':now' => DateTimeFormat::toUtcStorage($now)],
            );

            return array_map(static fn(array $row): int => (new RowReader($row))->requiredInt('id'), $rows);
        });
    }

    public function claim(int $id, DateTimeImmutable $now, DateTimeImmutable $until, int $maxAttempts): ?DeliveryOperationsViewDTO
    {
        return $this->guard(function () use ($id, $now, $until, $maxAttempts): ?DeliveryOperationsViewDTO {
            $this->requireOwnTransactions();
            $eventId = Uuid::uuid4()->toString();
            // The default level of the database can also lock the gap after the last row, and a recorder could wait for it. With
            // `READ COMMITTED`, each query also sees what others have stored before it.
            if (! OwnTransaction::run($this->pdo, fn(): bool => $this->start($id, $eventId, $now, $until, $maxAttempts), readCommitted: true)) {
                return null;
            }

            return $this->events(' WHERE event_id = :event_id', [':event_id' => $eventId])[0]
                ?? throw new PDOException('The claimed delivery is no longer stored.');
        });
    }

    public function failedPermanently(int $limit, ?DeliveryOperationsCursorDTO $cursor): array
    {
        $where = ' WHERE status = :status AND ' . self::IS_FINAL_STATE;
        $params = [':status' => DeliveryStatusEnum::FAILED_PERMANENT->value];
        if ($cursor !== null) {
            $where .= ' AND (occurred_at < :before OR (occurred_at = :at AND id < :id))';
            $at = DateTimeFormat::toUtcStorage($cursor->lastOccurredAt);
            $params += [':before' => $at, ':at' => $at, ':id' => $cursor->lastId];
        }

        return $this->guard(fn(): array => $this->events($where, $params, ' ORDER BY occurred_at DESC, id DESC LIMIT ' . max(1, $limit)));
    }

    /**
     * @return bool Whether an attempt starts.
     *
     * @throws PDOException|RowHydrationException
     */
    private function start(int $id, string $eventId, DateTimeImmutable $now, DateTimeImmutable $until, int $maxAttempts): bool
    {
        // Two runs can work on one delivery, and see different events as its state when the host records one in between. The
        // events that they know always have at least one in common, so only a run that locks all of them goes on, and a later
        // run then finds the new event. Every run locks them in the same order and stops at the first one that another run
        // holds. Otherwise, each of two runs could hold an event that the other needs, and both would stop.
        $attempts = 0;
        foreach ($this->rows('SELECT id FROM ' . self::TABLE . ' WHERE delivery_id = (SELECT delivery_id FROM ' . self::TABLE . ' WHERE id = :id) ORDER BY id', [':id' => $id]) as $row) {
            $event = (new RowReader($row))->requiredInt('id');
            $locked = $this->rows('SELECT attempt_no FROM ' . self::TABLE . ' WHERE id = :id FOR UPDATE SKIP LOCKED', [':id' => $event]);
            if ($locked === []) {
                return false;
            }
            if ($event === $id) {
                $attempts = (new RowReader($locked[0]))->requiredInt('attempt_no');
            }
        }
        if ($this->rows('SELECT 1 FROM ' . self::TABLE . ' WHERE id = :id AND ' . self::IS_OPEN_STATE, [':id' => $id]) === []) {
            return false;
        }
        $starts = $attempts < $maxAttempts;

        $same = 'channel, operation_type, actor_type, actor_id, target_type, target_id, delivery_id, correlation_id, request_id, provider, metadata';
        $error = $starts ? 'NULL, NULL' : "error_code, IF(status = 'SENDING', COALESCE(error_message, 'No result of the last attempt was recorded.'), error_message)";
        StatementExecutor::execute(
            $this->pdo,
            'INSERT INTO ' . self::TABLE . " (event_id, status, attempt_no, scheduled_at, occurred_at, error_code, error_message, $same)"
            . " SELECT :event_id, :status, :attempt_no, :scheduled_at, :occurred_at, $error, $same FROM " . self::TABLE . ' WHERE id = :id',
            [
                ':event_id' => $eventId,
                ':status' => ($starts ? DeliveryStatusEnum::SENDING : DeliveryStatusEnum::FAILED_PERMANENT)->value,
                ':attempt_no' => $starts ? $attempts + 1 : $attempts,
                ':scheduled_at' => $starts ? DateTimeFormat::toUtcStorage($until) : null,
                ':occurred_at' => DateTimeFormat::toUtcStorage($now),
                ':id' => $id,
            ],
        );

        return $starts;
    }

    /** @throws PDOException|RowHydrationException */
    private function requireOwnTransactions(): void
    {
        if (! OwnTransaction::isPossible($this->pdo)) {
            throw new PDOException('Claiming deliveries needs a connection in autocommit mode without an open transaction.');
        }
    }

    /**
     * @param array<string, int|string> $params
     *
     * @return list<DeliveryOperationsViewDTO>
     *
     * @throws PDOException|RowHydrationException
     */
    private function events(string $where, array $params, string $end = ''): array
    {
        [$sql, $params] = $this->tables->select(DeliveryOperationsRowMapper::COLUMNS, $where, $params, $end);

        return array_map($this->mapper->map(...), $this->rows($sql, $params));
    }

    /**
     * @param array<string, int|string> $params
     *
     * @return list<array<string, mixed>>
     *
     * @throws PDOException
     */
    private function rows(string $sql, array $params): array
    {
        return StatementExecutor::fetchAll(StatementExecutor::execute($this->pdo, $sql, $params));
    }

    /**
     * @template T
     * @param callable(): T $work
     * @return T
     * @throws DeliveryOperationsStorageException
     */
    private function guard(callable $work): mixed
    {
        try {
            return $work();
        } catch (PDOException|RowHydrationException $e) {
            throw new DeliveryOperationsStorageException('Failed to find or claim deliveries: ' . $e->getMessage(), 0, $e);
        }
    }
}
