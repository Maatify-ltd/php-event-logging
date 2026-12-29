<?php

declare(strict_types=1);

namespace Maatify\EventLogging\Common;

/**
 * Splits a URL like `parse_url()`, on every system, after its credentials were redacted.
 *
 * @internal
 */
final class UrlParts
{
    /**
     * `://` or, at the start, `//`, followed by everything up to the last `@` before the next `/`, `?` or `#`.
     *
     * Each of these characters can be percent-encoded, also several times, but the two slashes in the same way. A `/`, `?` or
     * `#` that is encoded more often than these slashes is part of a password.
     */
    private const string CREDENTIALS = '~
        ( ^[\x00-\x20]*+ | : | %(?:25)*+3A )
        ( // | %((?:25)*+)2F%\g{3}2F )
        (?:
            (?: [^/?\#@%]++ | %(?! (?:25)*+40 | (?(3) (?!\g{3}25) | (?!) ) (?:25)*+(?:2F|3F|23) ) )*+
            (?: @ | %(?:25)*+40 )
        )++
        ~xi';

    /**
     * On some systems, such as macOS, `parse_url()` replaces bytes of letters outside ASCII with `_`. It therefore gets
     * them percent-encoded. A `%` of the URL is encoded too, so that decoding brings back exactly what was there.
     *
     * @return array{scheme?: string, host?: string, port?: int, user?: string, pass?: string, path?: string, query?: string, fragment?: string}|false
     *     The query and the fragment can still contain credentials. False when PHP cannot parse the URL.
     */
    public static function parse(string $url): array|false
    {
        $url = self::trim($url);
        $clean = self::beforeQuery($url) . substr($url, strcspn($url, '?#'));
        $encoded = preg_replace_callback('/[%\x80-\xFF]+/', static fn(array $match): string => rawurlencode($match[0]), $clean);
        $parts = $encoded === null ? false : parse_url($encoded);
        if ($parts === false) {
            return false;
        }

        foreach ($parts as $name => $part) {
            if ($name !== 'port') {
                $parts[$name] = rawurldecode((string) $part);
            }
        }

        return $parts;
    }

    /** Returns the URL without its credentials, query and fragment. */
    public static function beforeQuery(string $url): string
    {
        $url = self::trim($url);

        return self::withoutCredentials(substr($url, 0, strcspn($url, '?#')));
    }

    /** Redacts the credentials of every URL in the text. */
    public static function withoutCredentials(string $text): string
    {
        return (string) preg_replace(self::CREDENTIALS, '$1$2[redacted]@', $text);
    }

    /** Removes blanks and control characters, as a browser does. With one in front, PHP would take the whole URL for a path. */
    private static function trim(string $url): string
    {
        return trim($url, "\x00..\x20\x7F");
    }
}
