<?php

declare(strict_types=1);

namespace Maatify\EventLogging\DeliveryOperations\Service;

use DateTimeImmutable;
use DateTimeZone;
use Maatify\EventLogging\DeliveryOperations\Criteria\DeliveryOperationsCursorDTO;
use Maatify\EventLogging\DeliveryOperations\DTO\DeliveryOperationsRetryDTO;
use Maatify\EventLogging\DeliveryOperations\DTO\DeliveryOperationsViewDTO;
use Maatify\EventLogging\DeliveryOperations\Enum\DeliveryStatusEnum;
use Maatify\EventLogging\DeliveryOperations\Exception\DeliveryOperationsInvalidArgumentException;
use Maatify\EventLogging\DeliveryOperations\Exception\DeliveryOperationsStorageException;
use Maatify\EventLogging\DeliveryOperations\Factory\DeliveryOperationsFactory;
use Maatify\EventLogging\DeliveryOperations\Repository\DeliveryOperationsRetryInterface;
use Maatify\SharedCommon\Contracts\ClockInterface;

/**
 * Tells a host when to try a failed delivery again. The host sends.
 *
 * The last event of a delivery is its state, so record every event with the `deliveryId` of its delivery. Only a
 * `RETRYING` or `SENDING` event with a lower attempt number than an earlier event does not count, because it is the late
 * result of an old attempt. When an attempt fails, record what `afterFailure()` returns. Call `claimDue()` regularly, such
 * as every minute from cron, send each delivery that it returns, and record the result. The next attempt gets the details
 * of that event, such as its metadata.
 *
 * Create it with {@see DeliveryOperationsFactory::createRetries()}.
 */
final readonly class DeliveryOperationsRetries
{
    /** Seconds before the second attempt, the third and so on. */
    public const array DEFAULT_WAITS = [60, 300, 900, 3600];
    /** Longest wait and longest claim: 365 days. */
    private const int MAX_SECONDS = 31_536_000;
    /** @var list<int> */
    private array $waits;

    /**
     * @internal Use the factory, because the storage is not part of the public contract.
     *
     * @param array<mixed> $waits
     * @throws DeliveryOperationsInvalidArgumentException When a wait is not an integer from 1 to 31,536,000 (365 days in
     *     seconds), or not longer than the one before.
     */
    public function __construct(
        private DeliveryOperationsRetryInterface $deliveries,
        private ClockInterface $clock,
        array $waits = self::DEFAULT_WAITS,
    ) {
        $valid = [];
        $previous = 0;
        foreach ($waits as $wait) {
            // Text from a configuration would otherwise fail only when a delivery has failed and its result must be recorded.
            if (! is_int($wait) || $wait <= $previous || $wait > self::MAX_SECONDS) {
                throw DeliveryOperationsInvalidArgumentException::invalidWaits(self::MAX_SECONDS);
            }
            $valid[] = $previous = $wait;
        }
        $this->waits = $valid;
    }

    /**
     * Returns the status and the time to record after an attempt failed. It stores nothing.
     *
     * When another attempt makes no sense, such as for an address that does not exist, do not ask. Record
     * `FAILED_PERMANENT`.
     *
     * @param int $attemptNo Number of the attempt that failed. The first attempt is 1.
     * @throws DeliveryOperationsInvalidArgumentException When the number is below 1.
     */
    public function afterFailure(int $attemptNo): DeliveryOperationsRetryDTO
    {
        if ($attemptNo < 1) {
            throw DeliveryOperationsInvalidArgumentException::invalidAttempt();
        }
        $wait = $this->waits[$attemptNo - 1] ?? null;

        return $wait === null
            ? new DeliveryOperationsRetryDTO(DeliveryStatusEnum::FAILED_PERMANENT, null)
            : new DeliveryOperationsRetryDTO(DeliveryStatusEnum::RETRYING, self::later($this->clock->now(), $wait));
    }

    /**
     * Claims the deliveries that are due, one at a time while the result is iterated, and the longest waiting first.
     *
     * A delivery is due when the scheduled time of its last event has come and the status of that event is `RETRYING`, or
     * `SENDING` from an earlier claim. Before a delivery is returned, an event with the status `SENDING` is stored. It has
     * the number of the attempt to make now, and the channel, operation type, actor, target, delivery ID, correlation ID,
     * request ID, provider and metadata of the last event, but not its `providerMessageId`, error or `completedAt`. Several
     * runs can work at the same time, and only one of them gets a delivery while its claim lasts.
     *
     * When no attempt is left, an event with the status `FAILED_PERMANENT` is stored and the delivery is not returned. That
     * event also keeps the error code and message of the last one. After a claim without a result, its message says so.
     *
     * The result can be iterated only once. Nothing is claimed before that. Do not iterate it inside a transaction.
     *
     * @param int $limit Most deliveries to look at. A limit below 1 is raised to 1.
     * @param int $claimSeconds How long the host needs at most to send one delivery and record the result. After that time,
     *     a delivery without a result is due again, so choose it safely longer than your longest attempt.
     * @return iterable<DeliveryOperationsViewDTO>
     * @throws DeliveryOperationsInvalidArgumentException When $claimSeconds is not from 1 to 31,536,000 (365 days).
     * @throws DeliveryOperationsStorageException While the result is iterated, when the database fails, or the connection
     *     has an open transaction or no autocommit. The delivery must then not be sent.
     */
    public function claimDue(int $limit = 100, int $claimSeconds = 600): iterable
    {
        if ($claimSeconds < 1 || $claimSeconds > self::MAX_SECONDS) {
            throw DeliveryOperationsInvalidArgumentException::invalidClaim(self::MAX_SECONDS);
        }

        return $this->claims($limit, $claimSeconds);
    }

    /**
     * Returns the `FAILED_PERMANENT` events of the deliveries with this state, newest first. A delivery leaves the list when
     * a later event becomes its state, such as a recorded success. An event without a `deliveryId` stands for itself.
     *
     * @param int $limit Most events to return. A limit below 1 is raised to 1.
     * @param DeliveryOperationsCursorDTO|null $cursor Time and ID of the last event already read, to get older ones.
     * @return array<DeliveryOperationsViewDTO>
     * @throws DeliveryOperationsStorageException When the database fails or a stored row is invalid.
     */
    public function failedPermanently(int $limit = 100, ?DeliveryOperationsCursorDTO $cursor = null): array
    {
        return $this->deliveries->failedPermanently($limit, $cursor);
    }

    /** In another time zone than UTC, PHP adds an hour too much when the clocks go back. */
    private static function later(DateTimeImmutable $time, int $seconds): DateTimeImmutable
    {
        return $time->setTimezone(new DateTimeZone('UTC'))->modify("+{$seconds} seconds");
    }

    /**
     * Claims while it is iterated, so its failures appear there.
     *
     * @return iterable<DeliveryOperationsViewDTO>
     * @throws DeliveryOperationsStorageException When the database fails, or the connection has an open transaction or no
     *     autocommit.
     */
    private function claims(int $limit, int $claimSeconds): iterable
    {
        foreach ($this->deliveries->due($this->clock->now(), $limit) as $id) {
            $now = $this->clock->now();
            $delivery = $this->deliveries->claim($id, $now, self::later($now, $claimSeconds), count($this->waits) + 1);
            if ($delivery !== null) {
                yield $delivery;
            }
        }
    }
}
