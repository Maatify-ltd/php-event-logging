<?php

declare(strict_types=1);

namespace Maatify\EventLogging\DeliveryOperations\DTO;

use DateTimeImmutable;
use Maatify\EventLogging\Common\DateTimeFormat;
use Maatify\EventLogging\DeliveryOperations\Enum\DeliveryStatusEnum;

/** What to record after a failed attempt. */
final readonly class DeliveryOperationsRetryDTO implements \JsonSerializable
{
    /**
     * @param DeliveryStatusEnum $status `RETRYING`, or `FAILED_PERMANENT` when no attempt is left.
     * @param DateTimeImmutable|null $scheduledAt Time of the next attempt. Null when no attempt is left.
     */
    public function __construct(
        public DeliveryStatusEnum $status,
        public ?DateTimeImmutable $scheduledAt,
    ) {}

    /**
     * Dates use ISO 8601 with microseconds and offset.
     *
     * @return array<string, mixed>
     */
    public function jsonSerialize(): mixed
    {
        return [
            'status' => $this->status->value,
            'scheduledAt' => $this->scheduledAt?->format(DateTimeFormat::SERIALIZED),
        ];
    }
}
