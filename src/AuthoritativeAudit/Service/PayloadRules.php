<?php

declare(strict_types=1);

namespace Maatify\EventLogging\AuthoritativeAudit\Service;

use Closure;
use Maatify\EventLogging\Common\ExtraSecretKeys;
use Maatify\EventLogging\Common\SecretKeyName;

/**
 * Finds what an authoritative audit payload must not contain, and says why it is rejected.
 *
 * @internal
 */
final class PayloadRules
{
    /** Nested levels that the JSON columns of all supported databases accept. MariaDB 11.4 has the lowest limit. */
    private const int MAX_DEPTH = 31;

    /**
     * Says why the default policy rejects the payload, or returns null when it accepts it.
     *
     * @param array<mixed> $payload
     */
    public static function problem(array $payload): ?string
    {
        return self::find($payload, self::namesSecret(...), 1);
    }

    /**
     * Says which extra secret key of the host the payload contains, or returns null when there is none.
     *
     * The nested levels are limited here too, because a policy of the host can accept an array that contains itself.
     *
     * @param array<mixed> $payload
     */
    public static function extraProblem(array $payload, ExtraSecretKeys $keys): ?string
    {
        return self::find($payload, $keys->holdsSecret(...), 1);
    }

    /**
     * The text never contains a value. It names the key only when that is a plain name, because a key that the host built
     * from data can contain anything.
     *
     * @param array<mixed> $payload
     * @param Closure(int|string, mixed): bool $isSecret
     */
    private static function find(array $payload, Closure $isSecret, int $depth): ?string
    {
        if ($depth > self::MAX_DEPTH) {
            return 'it has more than 31 nested levels or contains itself.';
        }

        foreach ($payload as $key => $value) {
            if ($isSecret($key, $value)) {
                $name = preg_match('/\A[A-Za-z0-9_.-]{1,64}\z/', (string) $key) === 1 ? "the key \"{$key}\"" : 'one of its keys';

                return "{$name} looks like the name of a secret. Leave secrets out, and give other data another key.";
            }
            $problem = is_array($value) ? self::find($value, $isSecret, $depth + 1) : null;
            if ($problem !== null) {
                return $problem;
            }
        }

        return null;
    }

    private static function namesSecret(int|string $key, mixed $value): bool
    {
        $lowerKey = strtolower((string) $key);

        return str_contains($lowerKey, 'password')
            || str_contains($lowerKey, 'secret')
            || str_contains($lowerKey, 'token')
            || SecretKeyName::holdsSecret((string) $key, $value);
    }
}
