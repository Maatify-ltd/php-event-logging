<?php

declare(strict_types=1);

namespace Maatify\EventLogging\Common;

use JsonException;

/**
 * Redacts metadata for {@see MetadataSanitizer}, which describes the rules, and for the recorders, which add the extra
 * secret keys of the host.
 *
 * @internal
 */
final class MetadataRedactor
{
    private const array DEFAULT_PARTS = ['password', 'token', 'secret', 'key', 'authorization', 'cookie'];

    /** Nested levels that the JSON columns of all supported databases accept. MariaDB 11.4 has the lowest limit. */
    private const int MAX_DEPTH = 31;

    /** Limits the work when the same array occurs in many places. */
    private const int MAX_VALUES = 100_000;

    /**
     * @template TKey of array-key
     * @param array<TKey, mixed> $metadata
     * @param list<string>|null $sensitiveKeys Null uses the default rules.
     * @return array<TKey, mixed>
     * @throws JsonException When a limit is exceeded. The values of a redacted key do not count.
     */
    public static function redact(array $metadata, ?array $sensitiveKeys = null, ?ExtraSecretKeys $extra = null): array
    {
        $values = 0;

        return self::walk($metadata, $sensitiveKeys, $extra, 1, $values);
    }

    /**
     * @template TKey of array-key
     * @param array<TKey, mixed> $metadata
     * @param list<string>|null $sensitiveKeys
     * @param int $values Values that were copied so far, across all arrays.
     * @return array<TKey, mixed>
     * @throws JsonException When a limit is exceeded.
     */
    private static function walk(array $metadata, ?array $sensitiveKeys, ?ExtraSecretKeys $extra, int $depth, int &$values): array
    {
        if ($depth > self::MAX_DEPTH) {
            throw new JsonException('Metadata has more than 31 nested levels or contains itself');
        }

        $result = [];
        foreach ($metadata as $key => $value) {
            if (++$values > self::MAX_VALUES) {
                throw new JsonException('Metadata has more than 100,000 values');
            }
            if (self::isSensitive((string) $key, $value, $sensitiveKeys) || $extra?->holdsSecret($key, $value)) {
                $result[$key] = '[redacted]';
            } elseif (is_array($value)) {
                $result[$key] = self::walk($value, $sensitiveKeys, $extra, $depth + 1, $values);
            } else {
                $result[$key] = $value;
            }
        }

        return $result;
    }

    /** @param list<string>|null $sensitiveKeys */
    private static function isSensitive(string $key, mixed $value, ?array $sensitiveKeys): bool
    {
        foreach ($sensitiveKeys ?? self::DEFAULT_PARTS as $sensitiveKey) {
            if (stripos($key, $sensitiveKey) !== false) {
                return true;
            }
        }

        return $sensitiveKeys === null && SecretKeyName::holdsSecret($key, $value);
    }
}
