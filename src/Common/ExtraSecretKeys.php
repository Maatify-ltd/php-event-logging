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

    /**
     * Returns what {@see UrlSanitizer::sanitizePath()} returns, and also redacts the segment after each segment that
     * contains a name, such as `123` in `/national-id/123`.
     *
     * Looks for the names in the path before segments were redacted, because the sanitizer can have redacted one that is a
     * name. Names inside credentials do not count.
     */
    public function sanitizePath(string $url): string
    {
        $segments = explode('/', UrlSanitizer::sanitizePath($url));
        foreach (explode('/', UrlParts::parse($url)['path'] ?? '') as $index => $segment) {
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

    /**
     * Keeps only letters and digits, of any script, without their case.
     *
     * Folding comes first, because it can split a letter: `İ` becomes `i` and a separate dot. It keeps `ı` apart from
     * `I`, its own capital letter.
     */
    private static function normalize(string $name): string
    {
        $name = str_replace('ı', 'i', mb_convert_case(mb_scrub($name, 'UTF-8'), MB_CASE_FOLD, 'UTF-8'));

        return (string) preg_replace('/[^\p{L}\p{Nd}]+/u', '', $name);
    }
}
