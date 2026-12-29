<?php

declare(strict_types=1);

namespace Maatify\EventLogging\AuthoritativeAudit\Repository;

use DateTimeImmutable;
use Maatify\EventLogging\AuthoritativeAudit\Exception\AuthoritativeAuditStorageException;
use Maatify\EventLogging\Common\DTO\RetentionRunResultDTO;

/**
 * Moves old authoritative audit events of the log. It deletes no event and never touches the outbox.
 *
 * @internal
 */
interface AuthoritativeAuditArchiveInterface
{
    /**
     * Moves events of the log to its archive table, the oldest first, and only those before the date.
     *
     * @param int $limit Most events to move. A limit below 1 is raised to 1.
     *
     * @throws AuthoritativeAuditStorageException
     */
    public function move(DateTimeImmutable $before, int $limit): RetentionRunResultDTO;
}
