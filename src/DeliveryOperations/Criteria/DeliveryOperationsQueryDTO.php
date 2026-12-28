<?php

declare(strict_types=1);

namespace Maatify\EventLogging\DeliveryOperations\Criteria;

use Maatify\EventLogging\Common\DateTimeFormat;
use Maatify\EventLogging\Common\HostId;
use Maatify\EventLogging\DeliveryOperations\Exception\DeliveryOperationsInvalidArgumentException;

/**
 * Filters and position of one page of delivery operations, newest first.
 *
 * Filters compare the whole value and are combined; an omitted filter matches everything. The collation of the shipped
 * tables treats some different texts as equal, such as those that differ only in letter case, accents or emoji.
 * IDs are compared exactly. To continue after a page, pass the time and ID of its last event as the cursor.
 */
final readonly class DeliveryOperationsQueryDTO implements \JsonSerializable
{
    public ?string $actorId;
    public ?string $targetId;
    public ?string $deliveryId;

    /**
     * @param \DateTimeImmutable|null $after Earliest event time, inclusive.
     * @param \DateTimeImmutable|null $before Latest event time, inclusive.
     * @param int|string|null $actorId ID of the actor. A float or a bool is not valid.
     * @param int|string|null $targetId ID of the target. A float or a bool is not valid.
     * @param int|string|null $deliveryId ID of the delivery. A float or a bool is not valid.
     * @param \DateTimeImmutable|null $cursorOccurredAt Time of the last event already read. Needs `$cursorId`.
     * @param int|null $cursorId ID of the last event already read. Needs `$cursorOccurredAt`.
     * @param int $limit Page size; the reader of the package raises values below 1 to 1.
     * @throws DeliveryOperationsInvalidArgumentException When an ID is not valid, only one of the two cursor
     *     values is given, or the UTC year of a date is not from 0 to 9999.
     */
    public function __construct(
        public ?\DateTimeImmutable $after = null,
        public ?\DateTimeImmutable $before = null,
        public ?string $actorType = null,
        int|string|float|bool|null $actorId = null,
        public ?string $targetType = null,
        int|string|float|bool|null $targetId = null,
        public ?string $channel = null,
        public ?string $operationType = null,
        public ?string $status = null,
        int|string|float|bool|null $deliveryId = null,
        public ?string $requestId = null,
        public ?string $correlationId = null,
        public ?\DateTimeImmutable $cursorOccurredAt = null,
        public ?int $cursorId = null,
        public int $limit = 50,
    ) {
        foreach (['actorId' => $actorId, 'targetId' => $targetId, 'deliveryId' => $deliveryId] as $field => $id) {
            if ($id !== null && ! HostId::isValid($id)) {
                throw DeliveryOperationsInvalidArgumentException::invalidId($field);
            }
        }
        $this->actorId = HostId::toText($actorId);
        $this->targetId = HostId::toText($targetId);
        $this->deliveryId = HostId::toText($deliveryId);
        if (($this->cursorOccurredAt === null) !== ($this->cursorId === null)) {
            throw DeliveryOperationsInvalidArgumentException::incompleteCursor();
        }
        foreach (['after' => $this->after, 'before' => $this->before, 'cursorOccurredAt' => $this->cursorOccurredAt] as $field => $date) {
            if ($date !== null && !DateTimeFormat::fitsStorage($date)) {
                throw DeliveryOperationsInvalidArgumentException::dateOutOfRange($field);
            }
        }
    }


    /**
     * Dates use ISO 8601 with microseconds and offset.
     *
     * @return array<string, mixed>
     */
    public function jsonSerialize(): mixed
    {
        return [
            'after' => $this->after?->format(DateTimeFormat::SERIALIZED),
            'before' => $this->before?->format(DateTimeFormat::SERIALIZED),
            'actorType' => $this->actorType,
            'actorId' => $this->actorId,
            'targetType' => $this->targetType,
            'targetId' => $this->targetId,
            'channel' => $this->channel,
            'operationType' => $this->operationType,
            'status' => $this->status,
            'deliveryId' => $this->deliveryId,
            'requestId' => $this->requestId,
            'correlationId' => $this->correlationId,
            'cursorOccurredAt' => $this->cursorOccurredAt?->format(DateTimeFormat::SERIALIZED),
            'cursorId' => $this->cursorId,
            'limit' => $this->limit,
        ];
    }
}
