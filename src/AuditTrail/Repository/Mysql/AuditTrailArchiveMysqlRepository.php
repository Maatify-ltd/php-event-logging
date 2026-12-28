<?php

declare(strict_types=1);

namespace Maatify\EventLogging\AuditTrail\Repository\Mysql;

use DateTimeImmutable;
use Maatify\EventLogging\AuditTrail\Exception\AuditTrailStorageException;
use Maatify\EventLogging\AuditTrail\Repository\AuditTrailArchiveInterface;
use Maatify\EventLogging\Common\DTO\RetentionRunResultDTO;
use Maatify\EventLogging\Common\Repository\Mysql\EventArchive;
use Maatify\EventLogging\Exception\ArchiveTableException;
use Maatify\EventLogging\Exception\RowHydrationException;
use Maatify\PhpPersistence\Transaction\Exception\TransactionExecutionException;
use PDO;
use PDOException;

/**
 * Uses the tables `maa_event_logging_audit_trail` and `maa_event_logging_audit_trail_archive`.
 *
 * @internal
 */
final readonly class AuditTrailArchiveMysqlRepository implements AuditTrailArchiveInterface
{
    private EventArchive $events;

    public function __construct(PDO $pdo)
    {
        $this->events = new EventArchive($pdo, 'maa_event_logging_audit_trail', 'idx_el_audit_trail_time');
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
     * @throws AuditTrailStorageException
     */
    private function guard(callable $work): RetentionRunResultDTO
    {
        try {
            return $work();
        } catch (PDOException|RowHydrationException|TransactionExecutionException|ArchiveTableException $e) {
            throw new AuditTrailStorageException('Failed to move or delete old audit trail events: ' . $e->getMessage(), 0, $e);
        }
    }
}
