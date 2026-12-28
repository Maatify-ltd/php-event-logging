<?php

declare(strict_types=1);

namespace Maatify\EventLogging\AuthoritativeAudit\Repository\Mysql;

use DateTimeImmutable;
use Maatify\EventLogging\AuthoritativeAudit\Exception\AuthoritativeAuditStorageException;
use Maatify\EventLogging\AuthoritativeAudit\Repository\AuthoritativeAuditArchiveInterface;
use Maatify\EventLogging\Common\DTO\RetentionRunResultDTO;
use Maatify\EventLogging\Common\Repository\Mysql\EventArchive;
use Maatify\EventLogging\Exception\ArchiveTableException;
use Maatify\EventLogging\Exception\RowHydrationException;
use Maatify\PhpPersistence\Transaction\Exception\TransactionExecutionException;
use PDO;
use PDOException;

/**
 * Uses the tables `maa_event_logging_authoritative_audit_log` and
 * `maa_event_logging_authoritative_audit_log_archive`.
 *
 * @internal
 */
final readonly class AuthoritativeAuditArchiveMysqlRepository implements AuthoritativeAuditArchiveInterface
{
    private EventArchive $events;

    public function __construct(PDO $pdo)
    {
        $this->events = new EventArchive($pdo, 'maa_event_logging_authoritative_audit_log', 'idx_auth_audit_log_time');
    }

    /** The outbox worker can copy an event again after it was moved. The archive then keeps the row that it has. */
    public function move(DateTimeImmutable $before, int $limit): RetentionRunResultDTO
    {
        try {
            return $this->events->move($before, $limit, keepArchived: true);
        } catch (PDOException|RowHydrationException|TransactionExecutionException|ArchiveTableException $e) {
            throw new AuthoritativeAuditStorageException('Failed to move old authoritative audit events: ' . $e->getMessage(), 0, $e);
        }
    }
}
