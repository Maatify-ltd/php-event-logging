<?php

declare(strict_types=1);

namespace Maatify\EventLogging\DeliveryOperations\Repository;

use DateTimeImmutable;
use Maatify\EventLogging\DeliveryOperations\Exception\DeliveryOperationsStorageException;
use Maatify\EventLogging\Common\DTO\RetentionRunResultDTO;

/**
 * Moves and deletes old delivery operations.
 *
 * Each method takes the oldest events first, and only those before the date, up to the limit. A limit below 1 is raised to 1.
 *
 * @internal
 */
interface DeliveryOperationsArchiveInterface
{
    /**
     * Moves events to the archive table.
     *
     * @throws DeliveryOperationsStorageException
     */
    public function move(DateTimeImmutable $before, int $limit): RetentionRunResultDTO;

    /**
     * Permanently deletes events of the event table, without archiving them.
     *
     * @throws DeliveryOperationsStorageException
     */
    public function delete(DateTimeImmutable $before, int $limit): RetentionRunResultDTO;

    /**
     * Permanently deletes events of the archive table.
     *
     * @throws DeliveryOperationsStorageException
     */
    public function deleteArchived(DateTimeImmutable $before, int $limit): RetentionRunResultDTO;
}
