<?php

declare(strict_types=1);

namespace Maatify\EventLogging\AuthoritativeAudit\Service;

use Maatify\EventLogging\Common\SecretKeyName;

/**
 * The rules of the default policy for a payload, with the reason of a rejection.
 *
 * @internal
 */
final class PayloadRules
{
    /** Nested levels that the JSON columns of all supported databases accept. MariaDB 11.4 has the lowest limit. */
    private const int MAX_DEPTH = 31;

    /**
     * Says why the payload is rejected, or returns null when it is accepted.
     *
     * The text never contains a value. It names the key only when that is a plain name, because a key that the host built
     * from data can contain anything.
     *
     * @param array<mixed> $payload
     */
    public static function problem(array $payload, int $depth = 1): ?string
    {
        if ($depth > self::MAX_DEPTH) {
            return 'it has more than 31 nested levels or contains itself.';
        }

        foreach ($payload as $key => $value) {
            if (is_string($key) && self::namesSecret($key, $value)) {
                $name = preg_match('/\A[A-Za-z0-9_.-]{1,64}\z/', $key) === 1 ? "the key \"{$key}\"" : 'one of its keys';

                return "{$name} looks like the name of a secret. Leave secrets out, and give other data another key.";
            }
            $problem = is_array($value) ? self::problem($value, $depth + 1) : null;
            if ($problem !== null) {
                return $problem;
            }
        }

        return null;
    }

    private static function namesSecret(string $key, mixed $value): bool
    {
        $lowerKey = strtolower($key);

        return str_contains($lowerKey, 'password')
            || str_contains($lowerKey, 'secret')
            || str_contains($lowerKey, 'token')
            || SecretKeyName::holdsSecret($key, $value);
    }
}
