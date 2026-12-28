<?php

declare(strict_types=1);

namespace Maatify\EventLogging\Common;

/**
 * Identifier of an actor, entity, subject, target or delivery, which the host owns and the package stores as text.
 *
 * @internal
 */
final class HostId
{
    /** What a valid identifier looks like, for the messages of the commands and cursor queries. */
    public const string RULE = 'must be a positive integer or 1 to 64 visible ASCII characters when provided.';

    /**
     * Tells whether the column can hold the identifier unchanged. An integer below 1 is not an identifier.
     *
     * Neither is a float or a bool. Every signature that takes an ID names these types, because PHP would otherwise
     * turn `true` and `1.0` into 1, and `1.5` into text, for a caller without `strict_types`.
     */
    public static function isValid(int|string|float|bool $id): bool
    {
        return match (true) {
            is_int($id) => $id >= 1,
            is_string($id) => preg_match('/\A[\x21-\x7E]{1,64}\z/', $id) === 1,
            default => false,
        };
    }

    /** Writes a valid identifier as text. Text is not changed. */
    public static function toText(int|string|float|bool|null $id): ?string
    {
        return $id === null ? null : (string) $id;
    }

    /** Trims the text of an Admin Query filter. Blank text means no filter. */
    public static function trim(int|string|float|bool|null $id): int|string|float|bool|null
    {
        if (! is_string($id)) {
            return $id;
        }
        $id = trim($id);

        return $id === '' ? null : $id;
    }
}
