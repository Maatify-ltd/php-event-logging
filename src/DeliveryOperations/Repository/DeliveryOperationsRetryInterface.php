<?php

declare(strict_types=1);

namespace Maatify\EventLogging\DeliveryOperations\Repository;

use DateTimeImmutable;
use Maatify\EventLogging\DeliveryOperations\Criteria\DeliveryOperationsCursorDTO;
use Maatify\EventLogging\DeliveryOperations\DTO\DeliveryOperationsViewDTO;
use Maatify\EventLogging\DeliveryOperations\Exception\DeliveryOperationsStorageException;

/**
 * Finds and claims deliveries by the event that is their state.
 *
 * @internal
 */
interface DeliveryOperationsRetryInterface
{
    /**
     * Returns the IDs of the events that are the state of the deliveries that are due, the longest waiting first.
     *
     * @param int $limit Most events to return. A limit below 1 is raised to 1.
     * @return list<int>
     * @throws DeliveryOperationsStorageException When the database fails, or the connection has an open transaction or no
     *     autocommit.
     */
    public function due(DateTimeImmutable $now, int $limit): array;

    /**
     * Stores the start of the next attempt, or the permanent failure when no attempt is left. Only the permanent failure
     * keeps the error of the last event.
     *
     * @param int $id Event that is the state of the delivery, as `due()` returned it.
     * @param DateTimeImmutable $until When the delivery is due again if no other event is recorded.
     * @return DeliveryOperationsViewDTO|null The start of the attempt. Null when no attempt is left, or the state of the
     *     delivery has changed or another run is claiming it.
     * @throws DeliveryOperationsStorageException When the database fails, or the connection has an open transaction or no
     *     autocommit.
     */
    public function claim(int $id, DateTimeImmutable $now, DateTimeImmutable $until, int $maxAttempts): ?DeliveryOperationsViewDTO;

    /**
     * Returns the `FAILED_PERMANENT` events that are the state of their delivery, newest first. An event without a `deliveryId`
     * stands for itself.
     *
     * @param int $limit Most events to return. A limit below 1 is raised to 1.
     * @param DeliveryOperationsCursorDTO|null $cursor Returns only events older than this position.
     * @return array<DeliveryOperationsViewDTO>
     * @throws DeliveryOperationsStorageException When the database fails or a stored row is invalid.
     */
    public function failedPermanently(int $limit, ?DeliveryOperationsCursorDTO $cursor): array;
}
