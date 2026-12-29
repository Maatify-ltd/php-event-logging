<?php

declare(strict_types=1);

namespace Maatify\EventLogging\Common;

/** Removes credentials and sensitive values from URLs before they are logged. */
final class UrlSanitizer
{
    private const array DEFAULT_PARTS = ['token', 'secret', 'password', 'key', 'signature'];

    /**
     * Redacts credentials and sensitive query values, including nested ones, and drops the fragment.
     *
     * Credentials are the text between `://` and the last `@` before the next `/`, `?` or `#`. They and this `@` become
     * `[redacted]@`. The URL can follow other text, or be in the path or the query of another one. In text such as
     * `https://h or a@b`, all of `h or a` is therefore redacted. Without a scheme, `//` counts only at the start of the URL,
     * or of the name or value of a parameter, also after blanks.
     *
     * All these characters can be percent-encoded, but the two slashes in the same way. A `/`, `?` or `#` that is encoded more
     * often than these slashes is part of a password. Names inside credentials do not redact the value or segment after them.
     * Parameters are searched as they are written and again after decoding, so there the slashes can differ. Blanks and
     * control characters around the URL are removed.
     *
     * Parameters end at `&` and at the characters of PHP's `arg_separator.input`. The other parameters keep their
     * names, order and repetitions. A URL that cannot be parsed is redacted completely, because its secrets cannot be
     * located.
     *
     * @param list<string>|null $sensitiveKeys Case-insensitive parts of the query keys to redact. Null uses `token`,
     *     `secret`, `password`, `key` and `signature`, and the names of one-time codes and session secrets.
     */
    public static function sanitize(string $url, ?array $sensitiveKeys = null): string
    {
        $parts = UrlParts::parse($url);
        if ($parts === false) {
            return '[redacted]';
        }

        $base = UrlParts::beforeQuery($url);
        if (! isset($parts['query'])) {
            return $base;
        }

        // `parse_str()` would rename keys and drop repeated or numerous parameters.
        $separators = preg_quote('&' . ini_get('arg_separator.input'), '/');
        $parameters = [];
        foreach (preg_split("/[$separators]/", $parts['query'], -1, PREG_SPLIT_NO_EMPTY) ?: [] as $parameter) {
            [$key, $value] = array_map(
                static fn(string $part): string => UrlParts::withoutCredentials(urldecode($part)),
                explode('=', UrlParts::withoutCredentials($parameter), 2),
            ) + [1 => ''];
            $parameters[] = urlencode($key) . '=' . urlencode(self::isSensitiveKey($key, $sensitiveKeys) ? '[redacted]' : $value);
        }

        return $parameters === [] ? $base : $base . '?' . implode('&', $parameters);
    }

    /**
     * Returns only the path, and redacts the segment after a sensitive marker, such as `abc` in `/reset-token/abc`.
     *
     * Credentials of a URL inside the path are redacted as in {@see self::sanitize()}. Text in front of a URL can make all of
     * it a path, and its host then stays. Blanks and control characters around the URL are removed. A URL that cannot be
     * parsed is redacted completely.
     *
     * @param list<string>|null $sensitiveKeys Markers, matched in any letter case as whole words of a segment. Null uses
     *     the same defaults as {@see self::sanitize()}.
     */
    public static function sanitizePath(string $url, ?array $sensitiveKeys = null): string
    {
        $parts = UrlParts::parse($url);
        if ($parts === false) {
            return '[redacted]';
        }

        $segments = explode('/', $parts['path'] ?? '');

        foreach ($segments as $index => $segment) {
            if (! self::isSensitiveMarker($segment, $sensitiveKeys)) {
                continue;
            }

            $valueIndex = $index + 1;
            if (isset($segments[$valueIndex]) && $segments[$valueIndex] !== '') {
                $segments[$valueIndex] = '[redacted]';
            }
        }

        return implode('/', $segments);
    }

    /**
     * Matches the key as it is written, and with `_` in place of every dot, space and `[`, which PHP can turn into it.
     *
     * @param list<string>|null $sensitiveKeys
     */
    private static function isSensitiveKey(string $key, ?array $sensitiveKeys): bool
    {
        foreach ($sensitiveKeys ?? self::DEFAULT_PARTS as $sensitiveKey) {
            if (stripos($key, $sensitiveKey) !== false || stripos(strtr($key, '. [', '___'), $sensitiveKey) !== false) {
                return true;
            }
        }

        // In `user[otp][value]`, each part after a bracket is a name, and `]` ends a word.
        return $sensitiveKeys === null && array_any(explode('[', $key), SecretKeyName::matches(...));
    }

    /**
     * Matches a marker only as a whole word between `-`, `_`, `.` or the ends of the segment.
     *
     * @param list<string>|null $sensitiveKeys
     */
    private static function isSensitiveMarker(string $segment, ?array $sensitiveKeys): bool
    {
        $decodedSegment = rawurldecode($segment);

        foreach ($sensitiveKeys ?? self::DEFAULT_PARTS as $sensitiveKey) {
            $marker = trim($sensitiveKey);
            if ($marker === '') {
                continue;
            }

            $pattern = '/(?:^|[-_.])' . preg_quote($marker, '/') . '(?=$|[-_.])/i';
            if (preg_match($pattern, $decodedSegment) === 1) {
                return true;
            }
        }

        return $sensitiveKeys === null && SecretKeyName::matches($decodedSegment);
    }
}
