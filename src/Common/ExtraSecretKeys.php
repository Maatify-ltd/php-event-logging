<?php

declare(strict_types=1);

namespace Maatify\EventLogging\Common;

/**
 * Names of secrets that the host adds to those that the package recognizes itself.
 *
 * A key matches when it contains a name, in any letter case and without regard to separators: `national_id` matches
 * `nationalId` and `customer-national-id`.
 *
 * @internal
 */
final readonly class ExtraSecretKeys
{
    /** What a valid list looks like, for the messages of the recorders. */
    public const string RULE = 'Every extra secret key must be text with at least one letter or digit.';

    /** @param list<string> $names Without separators and letter case. */
    private function __construct(private array $names) {}

    /**
     * Returns null when a name is no text or would match every key.
     *
     * @param array<mixed> $names
     */
    public static function from(array $names): ?self
    {
        $normalized = [];
        foreach ($names as $name) {
            $name = is_string($name) ? self::normalize($name) : '';
            if ($name === '') {
                return null;
            }
            $normalized[] = $name;
        }

        return new self($normalized);
    }

    public function isEmpty(): bool
    {
        return $this->names === [];
    }

    /** A flag or null cannot hold a secret, so `iban_verified => true` is no secret. */
    public function holdsSecret(int|string $key, mixed $value): bool
    {
        return $value !== null && ! is_bool($value) && $this->matches((string) $key);
    }

    /** Redacts the segment after each segment that contains a name, such as `123` in `/national-id/123`. */
    public function redactPath(string $path): string
    {
        $segments = explode('/', $path);
        foreach ($segments as $index => $segment) {
            if (($segments[$index + 1] ?? '') !== '' && $this->matches(rawurldecode($segment))) {
                $segments[$index + 1] = '[redacted]';
            }
        }

        return implode('/', $segments);
    }

    private function matches(string $key): bool
    {
        if ($this->isEmpty()) {
            return false;
        }
        $key = self::normalize($key);

        return array_any($this->names, static fn(string $name): bool => str_contains($key, $name));
    }

    /** Keeps only letters and digits, of any script. */
    private static function normalize(string $name): string
    {
        $name = (string) preg_replace('/[^\p{L}\p{Nd}]+/u', '', mb_scrub($name, 'UTF-8'));

        return mb_convert_case($name, MB_CASE_FOLD_SIMPLE, 'UTF-8');
    }
}
