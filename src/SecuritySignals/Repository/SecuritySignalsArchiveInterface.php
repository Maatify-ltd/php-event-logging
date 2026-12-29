<?php

declare(strict_types=1);

namespace Maatify\EventLogging\SecuritySignals\Repository;

use DateTimeImmutable;
use Maatify\EventLogging\SecuritySignals\Exception\SecuritySignalsStorageException;
use Maatify\EventLogging\Common\DTO\RetentionRunResultDTO;

/**
 * Moves and deletes old security signals.
 *
 * Each method takes the oldest signals first, and only those before the date, up to the limit. A limit below 1 is raised to 1.
 *
 * @internal
 */
interface SecuritySignalsArchiveInterface
{
    /**
     * Moves signals to the archive table.
     *
     * @throws SecuritySignalsStorageException
     */
    public function move(DateTimeImmutable $before, int $limit): RetentionRunResultDTO;

    /**
     * Permanently deletes signals of the event table, without archiving them.
     *
     * @throws SecuritySignalsStorageException
     */
    public function delete(DateTimeImmutable $before, int $limit): RetentionRunResultDTO;

    /**
     * Permanently deletes signals of the archive table.
     *
     * @throws SecuritySignalsStorageException
     */
    public function deleteArchived(DateTimeImmutable $before, int $limit): RetentionRunResultDTO;
}
