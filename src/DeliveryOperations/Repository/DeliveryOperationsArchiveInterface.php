<?php

declare(strict_types=1);

namespace Maatify\EventLogging\DeliveryOperations\Repository;

use DateTimeImmutable;
use Maatify\EventLogging\DeliveryOperations\Exception\DeliveryOperationsStorageException;
use Maatify\EventLogging\Common\DTO\RetentionRunResultDTO;

/**
 * Moves and deletes old delivery operations. Each method takes the oldest events first, and only those before the date.
 *
 * @internal
 */
interface DeliveryOperationsArchiveInterface
{
    /** @throws DeliveryOperationsStorageException */
    public function move(DateTimeImmutable $before, int $limit): RetentionRunResultDTO;

    /** @throws DeliveryOperationsStorageException */
    public function delete(DateTimeImmutable $before, int $limit): RetentionRunResultDTO;

    /** @throws DeliveryOperationsStorageException */
    public function deleteArchived(DateTimeImmutable $before, int $limit): RetentionRunResultDTO;
}
