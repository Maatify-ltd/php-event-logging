<?php

declare(strict_types=1);

namespace Maatify\EventLogging\AuditTrail\Repository;

use DateTimeImmutable;
use Maatify\EventLogging\AuditTrail\Exception\AuditTrailStorageException;
use Maatify\EventLogging\Common\DTO\RetentionRunResultDTO;

/**
 * Moves and deletes old audit trail events.
 *
 * Each method takes the oldest events first, and only those before the date, up to the limit. A limit below 1 is raised to 1.
 *
 * @internal
 */
interface AuditTrailArchiveInterface
{
    /**
     * Moves events to the archive table.
     *
     * @throws AuditTrailStorageException
     */
    public function move(DateTimeImmutable $before, int $limit): RetentionRunResultDTO;

    /**
     * Permanently deletes events of the event table, without archiving them.
     *
     * @throws AuditTrailStorageException
     */
    public function delete(DateTimeImmutable $before, int $limit): RetentionRunResultDTO;

    /**
     * Permanently deletes events of the archive table.
     *
     * @throws AuditTrailStorageException
     */
    public function deleteArchived(DateTimeImmutable $before, int $limit): RetentionRunResultDTO;
}
