<?php

declare(strict_types=1);

namespace Maatify\EventLogging\Common;

use JsonException;

/** Redacts metadata values by the name of their key. */
final class MetadataSanitizer
{
    /**
     * Replaces values with `[redacted]` when their array key is sensitive, including keys of nested arrays.
     *
     * By default, a key is sensitive when it contains `password`, `token`, `secret`, `key`, `authorization` or
     * `cookie`, or when it names a one-time code or a session secret, such as `otp` or `session_id`, and the value is
     * not a boolean or null.
     *
     * The given array and the variables it refers to are not changed. Other values are not inspected. Objects are
     * left unchanged, although JSON encoding can include their properties, so the host must not pass secrets.
     *
     * @template TKey of array-key
     * @param array<TKey, mixed> $metadata
     * @param list<string>|null $sensitiveKeys Parts of key names, matched in any letter case. They replace all default
     *     rules. Null uses the default rules.
     * @return array<TKey, mixed>
     * @throws JsonException When the arrays have more than 31 nested levels, as an array that contains itself always
     *     has, or more than 100,000 values. The values of a redacted key do not count.
     */
    public static function sanitize(array $metadata, ?array $sensitiveKeys = null): array
    {
        return MetadataRedactor::redact($metadata, $sensitiveKeys);
    }
}
