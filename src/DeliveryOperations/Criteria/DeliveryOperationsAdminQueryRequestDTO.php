<?php

declare(strict_types=1);

namespace Maatify\EventLogging\DeliveryOperations\Criteria;

use Maatify\EventLogging\Common\Repository\Mysql\TextSearch;
use Maatify\EventLogging\Common\DateTimeFormat;
use Maatify\EventLogging\Common\HostId;
use Maatify\EventLogging\DeliveryOperations\Exception\DeliveryOperationsAdminQueryInvalidArgumentException;

/**
 * Filters, page and sort order of one admin page of delivery operations.
 *
 * Text is trimmed, and blank text means no filter. Text that is longer than its column or not
 * valid UTF-8 is rejected. The sort fields have their own limits. `search` and `contains` have their own limit of
 * 255 characters, whatever the length of the column, and `errorMessageLike` has a limit of 128.
 *
 * The sort key and direction fall back separately: an unsupported key becomes `occurred_at` and an unsupported
 * direction becomes `DESC`. An unsupported key with `ASC` therefore returns the oldest events first.
 *
 * An ID of the host is an integer from 1, or text of 1 to 64 visible ASCII characters. It is held as text.
 */
final readonly class DeliveryOperationsAdminQueryRequestDTO implements \JsonSerializable
{
    /** Fields that `search` reads and `contains` accepts: every field of an event except its times. */
    public const array SEARCHABLE_FIELDS = [
        'id',
        'eventId',
        'channel',
        'operationType',
        'actorType',
        'actorId',
        'targetType',
        'targetId',
        'status',
        'attemptNo',
        'deliveryId',
        'correlationId',
        'requestId',
        'provider',
        'providerMessageId',
        'errorCode',
        'errorMessage',
        'metadata',
    ];

    public readonly int|string|null $page;
    public readonly int|string|null $perPage;
    public readonly ?string $sortBy;
    public readonly ?string $sortDirection;
    public readonly ?int $id;
    public readonly ?string $eventId;
    public readonly ?string $channel;
    public readonly ?string $operationType;
    public readonly ?string $actorType;
    public readonly ?string $actorId;
    public readonly ?string $targetType;
    public readonly ?string $targetId;
    public readonly ?string $status;
    public readonly ?int $attemptNoMin;
    public readonly ?int $attemptNoMax;
    public readonly ?string $deliveryId;
    public readonly ?string $correlationId;
    public readonly ?string $requestId;
    public readonly ?string $provider;
    public readonly ?string $providerMessageId;
    public readonly ?string $errorCode;
    public readonly ?string $errorMessageLike;
    /** @var array<string, string|int|float|bool|null>|null */
    public readonly ?array $metadataFilters;
    public readonly ?\DateTimeImmutable $scheduledAfter;
    public readonly ?\DateTimeImmutable $scheduledBefore;
    public readonly ?\DateTimeImmutable $completedAfter;
    public readonly ?\DateTimeImmutable $completedBefore;
    public readonly ?\DateTimeImmutable $after;
    public readonly ?\DateTimeImmutable $before;
    /** @var array<string, bool>|null */
    public readonly ?array $nullStateFilters;
    public readonly ?string $search;
    /** @var array<string, string>|null Field to text that it contains. */
    public readonly ?array $contains;

    /**
     * @param int|string|null $page Page number, starting at 1. The repository normalizes it.
     * @param int|string|null $perPage Events per page. The repository normalizes it.
     * @param string|null $sortBy Only `occurred_at` is supported; another key of up to 64 characters is replaced by
     *     it.
     * @param string|null $sortDirection `ASC` or `DESC`, in any letter case; another value of up to 4 characters
     *     means `DESC`.
     * @param int|null $id Row ID of the event. A float or a bool is not valid.
     * @param int|string|null $actorId ID of the actor. A float or a bool is not valid.
     * @param int|string|null $targetId ID of the target. A float or a bool is not valid.
     * @param int|null $attemptNoMin Lowest attempt number, inclusive.
     * @param int|null $attemptNoMax Highest attempt number, inclusive.
     * @param int|string|null $deliveryId ID of the delivery. A float or a bool is not valid.
     * @param string|null $errorMessageLike Text of up to 128 characters that the error message contains. `%` and `_`
     *     have no special meaning.
     * @param array<string, string|int|float|bool|null>|null $metadataFilters Up to five JSON paths with the value to
     *     match. A path is `$` followed by one to five keys, such as `$.order.id`. A key has only ASCII letters, digits
     *     and `_`, and the whole path has at most 64 bytes. The path must exist. Its value must equal the given one,
     *     letter case included, or be an array that has it as an element. Text never equals a number. Null matches a
     *     stored JSON null.
     * @param \DateTimeImmutable|null $scheduledAfter Earliest scheduled time, inclusive.
     * @param \DateTimeImmutable|null $scheduledBefore Latest scheduled time, inclusive.
     * @param \DateTimeImmutable|null $completedAfter Earliest completion time, inclusive.
     * @param \DateTimeImmutable|null $completedBefore Latest completion time, inclusive.
     * @param \DateTimeImmutable|null $after Earliest event time, inclusive.
     * @param \DateTimeImmutable|null $before Latest event time, inclusive.
     * @param array<string, bool>|null $nullStateFilters Field name with true to require null, or false to require a
     *     value. The fields are `actorType`, `actorId`, `targetType`, `targetId`, `deliveryId`, `scheduledAt`,
     *     `completedAt`, `correlationId`, `requestId`, `provider`, `providerMessageId`, `errorCode` and `errorMessage`.
     * @param string|null $search Text that any of {@see self::SEARCHABLE_FIELDS} contains.
     * @param array<array-key, mixed>|null $contains Field of {@see self::SEARCHABLE_FIELDS} to text that it contains.
     * @throws DeliveryOperationsAdminQueryInvalidArgumentException When text is too long or not valid UTF-8, an ID is
     *     not valid, the UTC year of a date is not from 0 to 9999, an attempt number is negative, a range is reversed,
     *     or a metadata or null-state filter is not supported.
     *     It is also thrown when `$contains` has an unknown field, or a value that is neither text nor null.
     */
    public function __construct(
        int|string|null $page = null,
        int|string|null $perPage = null,
        ?string $sortBy = null,
        ?string $sortDirection = null,
        int|float|bool|null $id = null,
        ?string $eventId = null,
        ?string $channel = null,
        ?string $operationType = null,
        ?string $actorType = null,
        int|string|float|bool|null $actorId = null,
        ?string $targetType = null,
        int|string|float|bool|null $targetId = null,
        ?string $status = null,
        ?int $attemptNoMin = null,
        ?int $attemptNoMax = null,
        int|string|float|bool|null $deliveryId = null,
        ?string $correlationId = null,
        ?string $requestId = null,
        ?string $provider = null,
        ?string $providerMessageId = null,
        ?string $errorCode = null,
        ?string $errorMessageLike = null,
        ?array $metadataFilters = null,
        ?\DateTimeImmutable $scheduledAfter = null,
        ?\DateTimeImmutable $scheduledBefore = null,
        ?\DateTimeImmutable $completedAfter = null,
        ?\DateTimeImmutable $completedBefore = null,
        ?\DateTimeImmutable $after = null,
        ?\DateTimeImmutable $before = null,
        ?array $nullStateFilters = null,
        ?string $search = null,
        ?array $contains = null,
    ) {
        $this->page = $page;
        $this->perPage = $perPage;

        $normSortBy = is_string($sortBy) ? trim($sortBy) : null;
        if ($normSortBy === '') {
            $normSortBy = null;
        }
        if ($normSortBy !== null && !preg_match('/./us', $normSortBy)) {
            throw DeliveryOperationsAdminQueryInvalidArgumentException::invalidEncoding('sortBy');
        }
        if ($normSortBy !== null && preg_match_all('/./us', $normSortBy) > 64) {
            throw DeliveryOperationsAdminQueryInvalidArgumentException::invalidLength('sortBy');
        }
        $this->sortBy = $normSortBy === 'occurred_at' ? 'occurred_at' : null;

        $normSortDir = is_string($sortDirection) ? trim($sortDirection) : null;
        if ($normSortDir === '') {
            $normSortDir = null;
        }
        if ($normSortDir !== null && !preg_match('/./us', $normSortDir)) {
            throw DeliveryOperationsAdminQueryInvalidArgumentException::invalidEncoding('sortDirection');
        }
        if ($normSortDir !== null && preg_match_all('/./us', $normSortDir) > 4) {
            throw DeliveryOperationsAdminQueryInvalidArgumentException::invalidLength('sortDirection');
        }
        if ($normSortDir !== null) {
            $normSortDir = strtoupper($normSortDir);
            $normSortDir = in_array($normSortDir, ['ASC', 'DESC'], true) ? $normSortDir : null;
        }
        $this->sortDirection = $normSortDir;

        if ($id !== null && (! is_int($id) || $id <= 0)) {
            throw DeliveryOperationsAdminQueryInvalidArgumentException::invalidId('id');
        }
        $this->id = $id;

        $this->eventId = self::normalizeString($eventId, 'eventId', 36);
        $this->channel = self::normalizeString($channel, 'channel', 32);
        $this->operationType = self::normalizeString($operationType, 'operationType', 64);
        $this->actorType = self::normalizeString($actorType, 'actorType', 32);

        $this->actorId = self::normalizeNullableId($actorId, 'actorId');

        $this->targetType = self::normalizeString($targetType, 'targetType', 64);

        $this->targetId = self::normalizeNullableId($targetId, 'targetId');

        $this->status = self::normalizeString($status, 'status', 32);

        if ($attemptNoMin !== null && $attemptNoMin < 0) {
            throw DeliveryOperationsAdminQueryInvalidArgumentException::invalidRetryValue('attemptNoMin');
        }
        if ($attemptNoMax !== null && $attemptNoMax < 0) {
            throw DeliveryOperationsAdminQueryInvalidArgumentException::invalidRetryValue('attemptNoMax');
        }
        if ($attemptNoMin !== null && $attemptNoMax !== null && $attemptNoMin > $attemptNoMax) {
            throw DeliveryOperationsAdminQueryInvalidArgumentException::invalidRetryRange();
        }
        $this->attemptNoMin = $attemptNoMin;
        $this->attemptNoMax = $attemptNoMax;
        $this->deliveryId = self::normalizeNullableId($deliveryId, 'deliveryId');

        $this->correlationId = self::normalizeString($correlationId, 'correlationId', 36);
        $this->requestId = self::normalizeString($requestId, 'requestId', 64);
        $this->provider = self::normalizeString($provider, 'provider', 64);
        $this->providerMessageId = self::normalizeString($providerMessageId, 'providerMessageId', 128);
        $this->errorCode = self::normalizeString($errorCode, 'errorCode', 64);
        $this->errorMessageLike = self::normalizeString($errorMessageLike, 'errorMessageLike', 128);

        self::validateMetadataFilters($metadataFilters ?? []);
        $this->metadataFilters = $metadataFilters;

        foreach ([
            'scheduledAfter' => $scheduledAfter,
            'scheduledBefore' => $scheduledBefore,
            'completedAfter' => $completedAfter,
            'completedBefore' => $completedBefore,
            'after' => $after,
            'before' => $before,
        ] as $field => $date) {
            if ($date !== null && !DateTimeFormat::fitsStorage($date)) {
                throw DeliveryOperationsAdminQueryInvalidArgumentException::dateOutOfRange($field);
            }
        }
        if ($scheduledAfter && $scheduledBefore && $scheduledAfter > $scheduledBefore) {
            throw DeliveryOperationsAdminQueryInvalidArgumentException::invalidDateRange('scheduled_at');
        }
        $this->scheduledAfter = $scheduledAfter;
        $this->scheduledBefore = $scheduledBefore;

        if ($completedAfter && $completedBefore && $completedAfter > $completedBefore) {
            throw DeliveryOperationsAdminQueryInvalidArgumentException::invalidDateRange('completed_at');
        }
        $this->completedAfter = $completedAfter;
        $this->completedBefore = $completedBefore;

        if ($after && $before && $after > $before) {
            throw DeliveryOperationsAdminQueryInvalidArgumentException::invalidDateRange('occurred_at');
        }
        $this->after = $after;
        $this->before = $before;

        self::validateNullStateFilters($nullStateFilters ?? []);
        $this->nullStateFilters = $nullStateFilters;

        $this->search = self::normalizeString(value: $search, field: 'search', maxLength: TextSearch::MAX_LENGTH);
        $terms = [];
        foreach ($contains ?? [] as $field => $term) {
            if (!in_array($field, self::SEARCHABLE_FIELDS, true) || ($term !== null && !is_string($term))) {
                throw DeliveryOperationsAdminQueryInvalidArgumentException::invalidContainsFilter();
            }
            $term = self::normalizeString(value: $term, field: 'contains.' . $field, maxLength: TextSearch::MAX_LENGTH);
            if ($term !== null) {
                $terms[$field] = $term;
            }
        }
        $this->contains = $terms === [] ? null : $terms;
    }

    /**
     * @param array<mixed> $filters
     * @throws DeliveryOperationsAdminQueryInvalidArgumentException When there are too many filters, or a path or value
     *     is not supported.
     */
    private static function validateMetadataFilters(array $filters): void
    {
        if (count($filters) > 5) {
            throw DeliveryOperationsAdminQueryInvalidArgumentException::invalidMetadataCount();
        }

        foreach ($filters as $path => $value) {
            if (!is_string($path) || strlen($path) > 64 || !preg_match('/^\$\.[A-Za-z0-9_]+(\.[A-Za-z0-9_]+){0,4}$/D', $path)) {
                throw DeliveryOperationsAdminQueryInvalidArgumentException::invalidMetadataPath();
            }
            if ($value !== null && !is_scalar($value)) {
                throw DeliveryOperationsAdminQueryInvalidArgumentException::invalidMetadataValue();
            }
            try {
                json_encode($value, \JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                throw DeliveryOperationsAdminQueryInvalidArgumentException::invalidMetadataValue();
            }
        }
    }

    /**
     * @param array<mixed> $filters
     * @throws DeliveryOperationsAdminQueryInvalidArgumentException When a field or its value is not supported.
     */
    private static function validateNullStateFilters(array $filters): void
    {
        $allowed = [
            'actorType', 'actorId', 'targetType', 'targetId',
            'deliveryId', 'scheduledAt', 'completedAt', 'correlationId', 'requestId',
            'provider', 'providerMessageId', 'errorCode', 'errorMessage',
        ];
        foreach ($filters as $field => $isNull) {
            if (!in_array($field, $allowed, true) || !is_bool($isNull)) {
                throw DeliveryOperationsAdminQueryInvalidArgumentException::invalidNullState((string) $field);
            }
        }
    }

    /**
     * Trims the value and returns null when nothing is left.
     *
     * @param int $maxLength Longest accepted text, in characters.
     * @throws DeliveryOperationsAdminQueryInvalidArgumentException When the text is too long or not valid UTF-8.
     */
    private static function normalizeString(?string $value, string $field, int $maxLength): ?string
    {
        $val = is_string($value) ? trim($value) : null;
        if ($val === '') {
            return null;
        }
        if ($val !== null && !preg_match('/./us', $val)) {
            throw DeliveryOperationsAdminQueryInvalidArgumentException::invalidEncoding($field);
        }
        if ($val !== null && preg_match_all('/./us', $val) > $maxLength) {
            throw DeliveryOperationsAdminQueryInvalidArgumentException::invalidLength($field);
        }
        return $val;
    }

    /**
     * Dates use ISO 8601 with microseconds and offset.
     *
     * @return array{
     *     page: int|string|null,
     *     perPage: int|string|null,
     *     sortBy: ?string,
     *     sortDirection: ?string,
     *     id: ?int,
     *     eventId: ?string,
     *     channel: ?string,
     *     operationType: ?string,
     *     actorType: ?string,
     *     actorId: ?string,
     *     targetType: ?string,
     *     targetId: ?string,
     *     status: ?string,
     *     attemptNoMin: ?int,
     *     attemptNoMax: ?int,
     *     deliveryId: ?string,
     *     correlationId: ?string,
     *     requestId: ?string,
     *     provider: ?string,
     *     providerMessageId: ?string,
     *     errorCode: ?string,
     *     errorMessageLike: ?string,
     *     metadataFilters: array<string, string|int|float|bool|null>|null,
     *     scheduledAfter: ?string,
     *     scheduledBefore: ?string,
     *     completedAfter: ?string,
     *     completedBefore: ?string,
     *     after: ?string,
     *     before: ?string,
     *     nullStateFilters: array<string, bool>|null
     * }
     */
    public function jsonSerialize(): array
    {
        return [
            'page' => $this->page,
            'perPage' => $this->perPage,
            'sortBy' => $this->sortBy,
            'sortDirection' => $this->sortDirection,
            'id' => $this->id,
            'eventId' => $this->eventId,
            'channel' => $this->channel,
            'operationType' => $this->operationType,
            'actorType' => $this->actorType,
            'actorId' => $this->actorId,
            'targetType' => $this->targetType,
            'targetId' => $this->targetId,
            'status' => $this->status,
            'attemptNoMin' => $this->attemptNoMin,
            'attemptNoMax' => $this->attemptNoMax,
            'deliveryId' => $this->deliveryId,
            'correlationId' => $this->correlationId,
            'requestId' => $this->requestId,
            'provider' => $this->provider,
            'providerMessageId' => $this->providerMessageId,
            'errorCode' => $this->errorCode,
            'errorMessageLike' => $this->errorMessageLike,
            'metadataFilters' => $this->metadataFilters,
            'scheduledAfter' => $this->scheduledAfter?->format(DateTimeFormat::SERIALIZED),
            'scheduledBefore' => $this->scheduledBefore?->format(DateTimeFormat::SERIALIZED),
            'completedAfter' => $this->completedAfter?->format(DateTimeFormat::SERIALIZED),
            'completedBefore' => $this->completedBefore?->format(DateTimeFormat::SERIALIZED),
            'after' => $this->after?->format(DateTimeFormat::SERIALIZED),
            'before' => $this->before?->format(DateTimeFormat::SERIALIZED),
            'nullStateFilters' => $this->nullStateFilters,
            'search' => $this->search,
            'contains' => $this->contains,
        ];
    }

    /**
     * Trims text and returns null when nothing is left.
     *
     * @throws DeliveryOperationsAdminQueryInvalidArgumentException When the ID is not valid.
     */
    private static function normalizeNullableId(int|string|float|bool|null $id, string $field): ?string
    {
        $id = HostId::trim($id);
        if ($id !== null && ! HostId::isValid($id)) {
            throw DeliveryOperationsAdminQueryInvalidArgumentException::invalidId($field);
        }

        return HostId::toText($id);
    }
}
