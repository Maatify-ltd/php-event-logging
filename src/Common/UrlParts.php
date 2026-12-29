<?php

declare(strict_types=1);

namespace Maatify\EventLogging\Common;

/**
 * Splits a URL like `parse_url()`, on every system, and ignores what {@see self::trim()} removes.
 *
 * @internal
 */
final class UrlParts
{
    /**
     * On some systems, such as macOS, `parse_url()` replaces bytes of letters outside ASCII with `_`. It therefore gets
     * them percent-encoded. A `%` of the URL is encoded too, so that decoding brings back exactly what was there.
     *
     * @return array{scheme?: string, host?: string, port?: int, user?: string, pass?: string, path?: string, query?: string, fragment?: string}|false
     *     False when PHP cannot parse the URL.
     */
    public static function parse(string $url): array|false
    {
        $encoded = preg_replace_callback('/[%\x80-\xFF]+/', static fn(array $match): string => rawurlencode($match[0]), self::trim($url));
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

    /** Removes blanks and control characters around the URL, as a browser does. With one in front, all of it would be a path. */
    public static function trim(string $url): string
    {
        return trim($url, "\x00..\x20");
    }
}
