<?php

declare(strict_types=1);

namespace Maatify\EventLogging\DeliveryOperations\Repository\Mysql;

use DateTimeImmutable;
use Maatify\EventLogging\DeliveryOperations\Exception\DeliveryOperationsStorageException;
use Maatify\EventLogging\DeliveryOperations\Repository\DeliveryOperationsArchiveInterface;
use Maatify\EventLogging\Common\DTO\RetentionRunResultDTO;
use Maatify\EventLogging\Common\Repository\Mysql\EventArchive;
use Maatify\EventLogging\Exception\ArchiveTableException;
use Maatify\EventLogging\Exception\RowHydrationException;
use Maatify\PhpPersistence\Transaction\Exception\TransactionExecutionException;
use PDO;
use PDOException;

/**
 * Uses the tables `maa_event_logging_delivery_operations` and `maa_event_logging_delivery_operations_archive`.
 *
 * @internal
 */
final readonly class DeliveryOperationsArchiveMysqlRepository implements DeliveryOperationsArchiveInterface
{
    private const string TABLE = 'maa_event_logging_delivery_operations';
    /**
     * Some events of a delivery wait for others, because without them the retries would see another state than before. The
     * host would then send a delivery again that is already finished, or find it among the permanent failures.
     *
     * - A result waits for all `RETRYING` and `SENDING` events, and for an earlier `FAILED_PERMANENT`.
     * - A `RETRYING` or `SENDING` event waits for the later ones with a lower attempt number. These are late results that
     *   count for nothing only because of it.
     *
     * MySQL would lock events that have to wait if the condition had no `OR` around `NOT EXISTS`. Without FORCE INDEX, the
     * database can read the whole table for each event while its statistics are old, such as after many events were added at
     * once.
     */
    private const string CONDITION = '(event.delivery_id IS NULL OR NOT EXISTS (SELECT 1 FROM ' . self::TABLE . ' other FORCE INDEX (idx_delivery_ops_delivery) WHERE other.delivery_id = event.delivery_id AND'
        . " IF(event.status IN ('RETRYING', 'SENDING'),"
        . " other.status IN ('RETRYING', 'SENDING') AND other.id > event.id AND other.attempt_no < event.attempt_no,"
        . " other.status IN ('RETRYING', 'SENDING') OR other.status = 'FAILED_PERMANENT' AND other.id < event.id)))";

    private EventArchive $events;

    public function __construct(PDO $pdo)
    {
        $this->events = new EventArchive($pdo, self::TABLE, 'idx_delivery_ops_time', self::CONDITION);
    }

    public function move(DateTimeImmutable $before, int $limit): RetentionRunResultDTO
    {
        return $this->guard(fn(): RetentionRunResultDTO => $this->events->move($before, $limit));
    }

    public function delete(DateTimeImmutable $before, int $limit): RetentionRunResultDTO
    {
        return $this->guard(fn(): RetentionRunResultDTO => $this->events->delete($before, $limit));
    }

    public function deleteArchived(DateTimeImmutable $before, int $limit): RetentionRunResultDTO
    {
        return $this->guard(fn(): RetentionRunResultDTO => $this->events->deleteArchived($before, $limit));
    }

    /**
     * @param callable(): RetentionRunResultDTO $work
     *
     * @throws DeliveryOperationsStorageException
     */
    private function guard(callable $work): RetentionRunResultDTO
    {
        try {
            return $work();
        } catch (PDOException|RowHydrationException|TransactionExecutionException|ArchiveTableException $e) {
            throw new DeliveryOperationsStorageException('Failed to move or delete old delivery operations: ' . $e->getMessage(), 0, $e);
        }
    }
}
