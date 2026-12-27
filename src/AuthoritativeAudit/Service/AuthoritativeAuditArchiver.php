<?php

declare(strict_types=1);

namespace Maatify\EventLogging\AuthoritativeAudit\Service;

use DateTimeZone;
use Maatify\EventLogging\AuthoritativeAudit\Exception\AuthoritativeAuditInvalidArgumentException;
use Maatify\EventLogging\AuthoritativeAudit\Exception\AuthoritativeAuditStorageException;
use Maatify\EventLogging\AuthoritativeAudit\Factory\AuthoritativeAuditFactory;
use Maatify\EventLogging\AuthoritativeAudit\Repository\AuthoritativeAuditArchiveInterface;
use Maatify\EventLogging\Common\DTO\RetentionRunResultDTO;
use Maatify\SharedCommon\Contracts\ClockInterface;

/**
 * Moves old authoritative audit events from the log to its archive table.
 *
 * It cannot delete an event, and it never touches the outbox, which stays the authoritative record. Nothing happens until
 * the host calls `archive()`, such as once a day from cron. Create an archiver with
 * {@see AuthoritativeAuditFactory::createArchiver()}.
 */
final readonly class AuthoritativeAuditArchiver
{
    private const int MAX_DAYS = 36500;

    /** @internal Use the factory, because the storage is not part of the public contract. */
    public function __construct(
        private AuthoritativeAuditArchiveInterface $archive,
        private ClockInterface $clock,
    ) {}

    /**
     * Moves up to $limit events to the archive table, unchanged and with their IDs. An event that the archive already has
     * only leaves the log.
     *
     * It handles the oldest events first, in batches of up to 1000 that each have their own transaction. When a run fails,
     * the batches before the failure stay done and the next run continues.
     *
     * @param int $olderThanDays Days of 24 hours, from 1 to 36500.
     * @param int $limit A limit below 1 is raised to 1.
     *
     * @throws AuthoritativeAuditInvalidArgumentException When $olderThanDays is out of range.
     * @throws AuthoritativeAuditStorageException When the database fails, the archive table is missing or has other columns,
     *     or the connection has an open transaction or no autocommit.
     */
    public function archive(int $olderThanDays, int $limit = 10000): RetentionRunResultDTO
    {
        if ($olderThanDays < 1 || $olderThanDays > self::MAX_DAYS) {
            throw AuthoritativeAuditInvalidArgumentException::invalidAge(self::MAX_DAYS);
        }

        return $this->archive->move($this->clock->now()->setTimezone(new DateTimeZone('UTC'))->modify("-$olderThanDays days"), $limit);
    }
}
