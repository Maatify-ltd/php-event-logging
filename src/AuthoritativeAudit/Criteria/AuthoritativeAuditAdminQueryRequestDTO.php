<?php

declare(strict_types=1);

namespace Maatify\EventLogging\AuthoritativeAudit\Criteria;

use Maatify\EventLogging\Common\Repository\Mysql\TextSearch;
use DateTimeImmutable;
use JsonSerializable;
use Maatify\EventLogging\AuthoritativeAudit\Exception\AuthoritativeAuditAdminQueryInvalidArgumentException;
use Maatify\EventLogging\Common\DateTimeFormat;
use Maatify\EventLogging\Common\HostId;

/**
 * Filters, page and sort order of one admin page of authoritative audit events.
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
final readonly class AuthoritativeAuditAdminQueryRequestDTO implements JsonSerializable
{
    /** Fields that `search` reads and `contains` accepts: every field of an event except its times. */
    public const array SEARCHABLE_FIELDS = [
        'id',
        'eventId',
        'actorType',
        'actorId',
        'action',
        'targetType',
        'targetId',
        'riskLevel',
        'ipAddress',
        'userAgent',
        'correlationId',
        'changes',
    ];

    public ?string $eventId;
    public ?string $actorType;
    public ?string $actorId;
    public ?string $targetType;
    public ?string $targetId;
    public ?string $action;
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
     * @param int|string|null $targetId ID of the target. A float or a bool is not valid.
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
     * @throws AuthoritativeAuditAdminQueryInvalidArgumentException When text is too long or not valid UTF-8, an ID is
     *     not valid, the UTC year of a date is not from 0 to 9999, or `$after` is later than `$before`.
     *     It is also thrown when `$contains` has an unknown field, or a value that is neither text nor null.
     */
    public function __construct(
        ?string $eventId = null,
        ?string $actorType = null,
        int|string|float|bool|null $actorId = null,
        ?string $targetType = null,
        int|string|float|bool|null $targetId = null,
        ?string $action = null,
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
        $this->eventId = self::normalizeString($eventId, 36, 'eventId');
        $this->actorType = self::normalizeString($actorType, 32, 'actorType');
        $this->targetType = self::normalizeString($targetType, 64, 'targetType');
        $this->action = self::normalizeString($action, 128, 'action');
        $this->correlationId = self::normalizeString($correlationId, 36, 'correlationId');

        $this->sortBy = self::normalizeSortBy($sortBy);
        $this->sortDirection = self::normalizeSortDirection($sortDirection);

        $this->actorId = self::normalizeNullableId($actorId, 'actorId');

        $this->targetId = self::normalizeNullableId($targetId, 'targetId');

        foreach (['after' => $after, 'before' => $before] as $field => $date) {
            if ($date !== null && !DateTimeFormat::fitsStorage($date)) {
                throw AuthoritativeAuditAdminQueryInvalidArgumentException::dateOutOfRange($field);
            }
        }
        if ($after !== null && $before !== null && $after > $before) {
            throw AuthoritativeAuditAdminQueryInvalidArgumentException::invalidDateRange();
        }
        $this->after = $after;
        $this->before = $before;

        $this->page = $page;
        $this->perPage = $perPage;

        $this->search = self::normalizeString(value: $search, field: 'search', maxLength: TextSearch::MAX_LENGTH);
        $terms = [];
        foreach ($contains ?? [] as $field => $term) {
            if (!in_array($field, self::SEARCHABLE_FIELDS, true) || ($term !== null && !is_string($term))) {
                throw AuthoritativeAuditAdminQueryInvalidArgumentException::invalidContainsFilter();
            }
            $term = self::normalizeString(value: $term, field: 'contains.' . $field, maxLength: TextSearch::MAX_LENGTH);
            if ($term !== null) {
                $terms[$field] = $term;
            }
        }
        $this->contains = $terms === [] ? null : $terms;
    }

    /**
     * Trims the value and returns null when nothing is left.
     *
     * @param int $maxLength Longest accepted text, in characters.
     * @throws AuthoritativeAuditAdminQueryInvalidArgumentException When the text is too long or not valid UTF-8.
     */
    private static function normalizeString(?string $value, int $maxLength, string $field): ?string
    {
        if ($value === null) {
            return null;
        }

        $trimmed = trim($value);
        if ($trimmed === '') {
            return null;
        }

        $length = preg_match_all('/./us', $trimmed);
        if ($length === false || $length === 0) {
            throw AuthoritativeAuditAdminQueryInvalidArgumentException::invalidEncoding($field);
        }

        if ($length > $maxLength) {
            throw AuthoritativeAuditAdminQueryInvalidArgumentException::invalidLength($field);
        }

        return $trimmed;
    }

    /**
     * Returns null for an unsupported key, so the default key applies.
     *
     * @throws AuthoritativeAuditAdminQueryInvalidArgumentException When the text is too long or not valid UTF-8.
     */
    private static function normalizeSortBy(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $trimmed = trim($value);
        if ($trimmed === '') {
            return null;
        }

        $length = preg_match_all('/./us', $trimmed);
        if ($length === false || $length === 0) {
            throw AuthoritativeAuditAdminQueryInvalidArgumentException::invalidEncoding('sortBy');
        }

        if ($length > 64) {
            throw AuthoritativeAuditAdminQueryInvalidArgumentException::invalidLength('sortBy');
        }

        if ($trimmed === 'occurred_at') {
            return $trimmed;
        }

        return null;
    }

    /**
     * Returns null for an unsupported direction, so the default direction applies.
     *
     * @throws AuthoritativeAuditAdminQueryInvalidArgumentException When the text is too long or not valid UTF-8.
     */
    private static function normalizeSortDirection(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $trimmed = strtoupper(trim($value));
        if ($trimmed === '') {
            return null;
        }

        $length = preg_match_all('/./us', $trimmed);
        if ($length === false || $length === 0) {
            throw AuthoritativeAuditAdminQueryInvalidArgumentException::invalidEncoding('sortDirection');
        }

        if ($length > 4) {
            throw AuthoritativeAuditAdminQueryInvalidArgumentException::invalidLength('sortDirection');
        }

        if ($trimmed === 'ASC' || $trimmed === 'DESC') {
            return $trimmed;
        }

        return null;
    }

    /**
     * Dates use ISO 8601 with microseconds and offset.
     *
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return [
            'eventId' => $this->eventId,
            'actorType' => $this->actorType,
            'actorId' => $this->actorId,
            'targetType' => $this->targetType,
            'targetId' => $this->targetId,
            'action' => $this->action,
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

    /**
     * Trims text and returns null when nothing is left.
     *
     * @throws AuthoritativeAuditAdminQueryInvalidArgumentException When the ID is not valid.
     */
    private static function normalizeNullableId(int|string|float|bool|null $id, string $field): ?string
    {
        $id = HostId::trim($id);
        if ($id !== null && ! HostId::isValid($id)) {
            throw AuthoritativeAuditAdminQueryInvalidArgumentException::invalidId($field);
        }

        return HostId::toText($id);
    }
}
