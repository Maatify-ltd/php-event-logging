<?php

declare(strict_types=1);

namespace Maatify\EventLogging\BehaviorTrace\Criteria;

use Maatify\EventLogging\Common\Repository\Mysql\TextSearch;
use DateTimeImmutable;
use JsonSerializable;
use Maatify\EventLogging\BehaviorTrace\Exception\BehaviorTraceAdminQueryInvalidArgumentException;
use Maatify\EventLogging\Common\DateTimeFormat;
use Maatify\EventLogging\Common\HostId;

/**
 * Filters, page and sort order of one admin page of behavior trace events.
 *
 * Text is trimmed, and blank text means no filter. Text that is longer than its column or not
 * valid UTF-8 is rejected. The sort fields have their own limits. `search` and `contains` have their own limit of
 * 255 characters, whatever the length of the column.
 *
 * The sort key and direction fall back separately: an unsupported key becomes `occurred_at` and an unsupported
 * direction becomes `DESC`. An unsupported key with `ASC` therefore returns the oldest events first.
 *
 * An ID of the host is an integer from 1, or text of 1 to 64 visible ASCII characters. It is held as text.
 */
final readonly class BehaviorTraceAdminQueryRequestDTO implements JsonSerializable
{
    /** Fields that `search` reads and `contains` accepts: every field of an event except its times. */
    public const array SEARCHABLE_FIELDS = [
        'id',
        'eventId',
        'action',
        'entityType',
        'entityId',
        'actorType',
        'actorId',
        'correlationId',
        'requestId',
        'routeName',
        'ipAddress',
        'userAgent',
        'metadata',
    ];

    public ?string $actorType;
    public ?string $actorId;
    public ?string $action;
    public ?string $entityType;
    public ?string $entityId;
    public ?string $requestId;
    public ?string $correlationId;
    public ?DateTimeImmutable $after;
    public ?DateTimeImmutable $before;
    public int|string|null $page;
    public int|string|null $perPage;
    public ?string $sortBy;
    public ?string $sortDirection;
    public ?string $search;
    /** @var array<string, string>|null Field to text that it contains. */
    public ?array $contains;

    /**
     * @param int|string|null $actorId ID of the actor. A float or a bool is not valid.
     * @param int|string|null $entityId ID of the entity. A float or a bool is not valid.
     * @param DateTimeImmutable|null $after Earliest event time, inclusive.
     * @param DateTimeImmutable|null $before Latest event time, inclusive.
     * @param int|string|null $page Page number, starting at 1. The repository normalizes it.
     * @param int|string|null $perPage Events per page. The repository normalizes it.
     * @param string|null $sortBy Only `occurred_at` is supported; another key of up to 64 characters is replaced by
     *     it.
     * @param string|null $sortDirection `ASC` or `DESC`, in any letter case; another value of up to 4 characters
     *     means `DESC`.
     * @param string|null $search Text that any of {@see self::SEARCHABLE_FIELDS} contains.
     * @param array<array-key, mixed>|null $contains Field of {@see self::SEARCHABLE_FIELDS} to text that it contains.
     * @throws BehaviorTraceAdminQueryInvalidArgumentException When text is too long or not valid UTF-8, an ID is not
     *     valid, the UTC year of a date is not from 0 to 9999, an ID is given without its type, or `$after` is later than
     *     `$before`.
     *     It is also thrown when `$contains` has an unknown field, or a value that is neither text nor null.
     */
    public function __construct(
        ?string $actorType = null,
        int|string|float|bool|null $actorId = null,
        ?string $action = null,
        ?string $entityType = null,
        int|string|float|bool|null $entityId = null,
        ?string $requestId = null,
        ?string $correlationId = null,
        ?DateTimeImmutable $after = null,
        ?DateTimeImmutable $before = null,
        int|string|null $page = null,
        int|string|null $perPage = null,
        ?string $sortBy = null,
        ?string $sortDirection = null,
        ?string $search = null,
        ?array $contains = null,
    ) {
        $this->actorType = self::normalizeNullableString($actorType, 'actorType', 32);
        $this->actorId = self::normalizeNullableId($actorId, 'actorId');

        $this->action = self::normalizeNullableString($action, 'action', 128);

        $this->entityType = self::normalizeNullableString($entityType, 'entityType', 64);
        $this->entityId = self::normalizeNullableId($entityId, 'entityId');

        $this->requestId = self::normalizeNullableString($requestId, 'requestId', 64);
        $this->correlationId = self::normalizeNullableString($correlationId, 'correlationId', 36);

        foreach (['after' => $after, 'before' => $before] as $field => $date) {
            if ($date !== null && !DateTimeFormat::fitsStorage($date)) {
                throw BehaviorTraceAdminQueryInvalidArgumentException::dateOutOfRange($field);
            }
        }
        if ($after !== null && $before !== null && $after > $before) {
            throw BehaviorTraceAdminQueryInvalidArgumentException::invalidDateRange();
        }
        $this->after = $after;
        $this->before = $before;

        $this->page = $page;
        $this->perPage = $perPage;

        $normalizedSortBy = self::normalizeNullableString($sortBy, 'sortBy', 64);
        $this->sortBy = $normalizedSortBy === 'occurred_at'
            ? 'occurred_at'
            : null;

        $normalizedSortDirection = self::normalizeNullableString(
            $sortDirection,
            'sortDirection',
            4,
        );

        $this->sortDirection = $normalizedSortDirection !== null
            && in_array(strtoupper($normalizedSortDirection), ['ASC', 'DESC'], true)
                ? strtoupper($normalizedSortDirection)
                : null;

        if ($this->actorId !== null && $this->actorType === null) {
            throw BehaviorTraceAdminQueryInvalidArgumentException::invalidId('actorId without actorType');
        }

        if ($this->entityId !== null && $this->entityType === null) {
            throw BehaviorTraceAdminQueryInvalidArgumentException::invalidId('entityId without entityType');
        }

        $this->search = self::normalizeNullableString(value: $search, field: 'search', maxLength: TextSearch::MAX_LENGTH);
        $terms = [];
        foreach ($contains ?? [] as $field => $term) {
            if (!in_array($field, self::SEARCHABLE_FIELDS, true) || ($term !== null && !is_string($term))) {
                throw BehaviorTraceAdminQueryInvalidArgumentException::invalidContainsFilter();
            }
            $term = self::normalizeNullableString(value: $term, field: 'contains.' . $field, maxLength: TextSearch::MAX_LENGTH);
            if ($term !== null) {
                $terms[$field] = $term;
            }
        }
        $this->contains = $terms === [] ? null : $terms;
    }

    /**
     * Counts characters, not bytes.
     *
     * @throws BehaviorTraceAdminQueryInvalidArgumentException When the text is not valid UTF-8.
     */
    private static function utf8Length(string $value, string $field): int
    {
        $length = preg_match_all('/./us', $value);

        if ($length === false) {
            throw BehaviorTraceAdminQueryInvalidArgumentException::invalidEncoding($field);
        }

        return $length;
    }

    /**
     * Trims the value and returns null when nothing is left.
     *
     * @param int $maxLength Longest accepted text, in characters.
     * @throws BehaviorTraceAdminQueryInvalidArgumentException When the text is too long or not valid UTF-8.
     */
    private static function normalizeNullableString(
        ?string $value,
        string $field,
        int $maxLength,
    ): ?string {
        if ($value === null) {
            return null;
        }

        $trimmed = trim($value);

        if ($trimmed === '') {
            return null;
        }

        if (self::utf8Length($trimmed, $field) > $maxLength) {
            throw BehaviorTraceAdminQueryInvalidArgumentException::invalidLength($field);
        }

        return $trimmed;
    }

    /**
     * Trims text and returns null when nothing is left.
     *
     * @throws BehaviorTraceAdminQueryInvalidArgumentException When the ID is not valid.
     */
    private static function normalizeNullableId(int|string|float|bool|null $id, string $field): ?string
    {
        $id = HostId::trim($id);
        if ($id !== null && ! HostId::isValid($id)) {
            throw BehaviorTraceAdminQueryInvalidArgumentException::invalidId($field);
        }

        return HostId::toText($id);
    }

    /**
     * Dates use ISO 8601 with microseconds and offset.
     *
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return [
            'actorType' => $this->actorType,
            'actorId' => $this->actorId,
            'action' => $this->action,
            'entityType' => $this->entityType,
            'entityId' => $this->entityId,
            'requestId' => $this->requestId,
            'correlationId' => $this->correlationId,
            'after' => $this->after?->format(DateTimeFormat::SERIALIZED),
            'before' => $this->before?->format(DateTimeFormat::SERIALIZED),
            'page' => $this->page,
            'perPage' => $this->perPage,
            'sortBy' => $this->sortBy,
            'sortDirection' => $this->sortDirection,
            'search' => $this->search,
            'contains' => $this->contains,
        ];
    }
}
