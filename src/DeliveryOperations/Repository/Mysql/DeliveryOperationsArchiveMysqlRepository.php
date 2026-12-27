<?php

declare(strict_types=1);

namespace Maatify\EventLogging\DeliveryOperations\Repository\Mysql;

use DateTimeImmutable;
use Maatify\EventLogging\DeliveryOperations\Exception\DeliveryOperationsStorageException;
use Maatify\EventLogging\DeliveryOperations\Repository\DeliveryOperationsArchiveInterface;
use Maatify\EventLogging\Common\DTO\RetentionRunResultDTO;
use Maatify\EventLogging\Common\Repository\Mysql\EventArchive;
use Maatify\EventLogging\Exception\RowHydrationException;
use PDO;
use PDOException;

/**
 * Uses the MySQL tables `maa_event_logging_delivery_operations` and `maa_event_logging_delivery_operations_archive`.
 *
 * @internal
 */
final readonly class DeliveryOperationsArchiveMysqlRepository implements DeliveryOperationsArchiveInterface
{
    private const string TABLE = 'maa_event_logging_delivery_operations';
    /**
     * The result of a delivery leaves the table after the events that wait for one. Otherwise the retries would find an
     * event such as `SENDING` without its result, and the host would send the delivery again.
     */
    private const string CONDITION = "(event.status IN ('RETRYING', 'SENDING') OR NOT EXISTS (SELECT 1 FROM " . self::TABLE
        . " open WHERE open.delivery_id = event.delivery_id AND open.status IN ('RETRYING', 'SENDING')))";

    private EventArchive $events;

    public function __construct(PDO $pdo)
    {
        $this->events = new EventArchive($pdo, self::TABLE, self::CONDITION, 'ORDER_INDEX(event idx_delivery_ops_time)');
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
        } catch (PDOException|RowHydrationException $e) {
            throw new DeliveryOperationsStorageException('Failed to move or delete old delivery operations: ' . $e->getMessage(), 0, $e);
        }
    }
}
