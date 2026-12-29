<?php

declare(strict_types=1);

namespace Maatify\EventLogging\Tests\Unit\Common;

use Maatify\EventLogging\Common\UrlSanitizer;
use Maatify\EventLogging\Tests\Support\SecretKeys;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\DataProviderExternal;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

class UrlSanitizerTest extends TestCase
{
    public function testSanitizesSensitiveQueryString(): void
    {
        $url = 'https://example.com/api?user=john&token=secret123&signature=abc';
        $sanitized = UrlSanitizer::sanitize($url);

        $this->assertStringContainsString('user=john', $sanitized);
        $this->assertStringContainsString('token=%5Bredacted%5D', $sanitized);
        $this->assertStringContainsString('signature=%5Bredacted%5D', $sanitized);
    }

    public function testNoQueryString(): void
    {
        $url = 'https://example.com/api';
        $sanitized = UrlSanitizer::sanitize($url);

        $this->assertSame($url, $sanitized);
    }

    public function testCustomSensitiveKeys(): void
    {
        $url = 'https://example.com/api?token=secret123&custom_secret=hide_me';
        $sanitized = UrlSanitizer::sanitize($url, ['custom_secret']);

        $this->assertStringContainsString('token=secret123', $sanitized);
        $this->assertStringContainsString('custom_secret=%5Bredacted%5D', $sanitized);
    }

    public function testSanitizePathReturnsPathOnlyWithoutQueryOrFragment(): void
    {
        $sanitized = UrlSanitizer::sanitizePath(
            'https://example.com/reset/token/abc123?next=/dashboard#fragment',
        );

        $this->assertSame('/reset/token/[redacted]', $sanitized);
    }

    public function testSanitizePathPreservesPathOnlyInputAndMasksSensitiveValue(): void
    {
        $this->assertSame(
            '/account/password/[redacted]/profile',
            UrlSanitizer::sanitizePath('/account/password/s3cret/profile'),
        );
    }

    public function testSanitizePathMasksSensitiveMarkersCaseInsensitively(): void
    {
        $sanitized = UrlSanitizer::sanitizePath('/download/SIGNATURE/abc/Secret/value');

        $this->assertSame('/download/SIGNATURE/[redacted]/Secret/[redacted]', $sanitized);
    }

    public function testSanitizePathDoesNotCorruptNonSensitivePaths(): void
    {
        $this->assertSame('/public/keynote/abc123', UrlSanitizer::sanitizePath('/public/keynote/abc123'));
    }

    public function testSanitizePathFailsSafelyForMalformedInput(): void
    {
        $malformed = 'http://?password=leaked#fragment';
        $sanitized = UrlSanitizer::sanitizePath($malformed);

        $this->assertSame('[redacted]', $sanitized);
        $this->assertStringNotContainsString('leaked', $sanitized);
        $this->assertStringNotContainsString('?', $sanitized);
        $this->assertStringNotContainsString('#', $sanitized);
    }

    public function testSanitizeRedactsNestedKeysCredentialsAndFragments(): void
    {
        $this->assertSame(
            'https://[redacted]@host.test/p?a%5Btoken%5D=%5Bredacted%5D&b=1',
            UrlSanitizer::sanitize('https://user:pass@host.test/p?a[token]=abc&b=1#access=xyz'),
        );
        $this->assertSame('https://host.test/p', UrlSanitizer::sanitize('https://host.test/p#token=abc'));
    }

    public function testSanitizeRedactsAUrlThatCannotBeParsed(): void
    {
        $this->assertSame('[redacted]', UrlSanitizer::sanitize('http:///path?token=abc'));
    }

    public function testABlankCustomKeyMatchesNothing(): void
    {
        $this->assertSame('/reset/token-abc', UrlSanitizer::sanitizePath('/reset/token-abc', ['', ' ']));
    }

    #[DataProvider('sensitiveUrls')]
    public function testFindsASecretHoweverTheUrlIsWritten(string $url, string $expected): void
    {
        $this->assertSame($expected, UrlSanitizer::sanitize($url, ['token', 'api.pin', 'user_pin']));
    }

    /** @return iterable<string, array{string, string}> */
    public static function sensitiveUrls(): iterable
    {
        yield 'part with a dot' => ['https://h/?api.pin=1', 'https://h/?api.pin=%5Bredacted%5D'];
        yield 'key that PHP reads with an underscore' => ['https://h/?user.pin=1&user+pin=2&user[pin=3', 'https://h/?user.pin=%5Bredacted%5D&user+pin=%5Bredacted%5D&user%5Bpin=%5Bredacted%5D'];
        yield 'nested key that matches with an underscore' => ['https://h/?user[pin]=1', 'https://h/?user%5Bpin%5D=%5Bredacted%5D'];
        yield 'encoded key in other letter case' => ['https://h/?%54OKEN=1&API.PIN=2&USER.PIN=3', 'https://h/?TOKEN=%5Bredacted%5D&API.PIN=%5Bredacted%5D&USER.PIN=%5Bredacted%5D'];
        yield 'repeated key' => ['https://h/?token=1&token=2', 'https://h/?token=%5Bredacted%5D&token=%5Bredacted%5D'];
        yield 'value with an equals sign' => ['https://h/?token=1=2', 'https://h/?token=%5Bredacted%5D'];
        yield 'deep key' => ['https://h/?a' . str_repeat('[b]', 150) . '[token]=1', 'https://h/?a' . str_repeat('%5Bb%5D', 150) . '%5Btoken%5D=%5Bredacted%5D'];
        // On macOS, parse_url() of PHP damages such letters.
        yield 'letters outside ASCII' => ['https://h/عميل?الاسم=علي&token=1', 'https://h/عميل?' . urlencode('الاسم') . '=' . urlencode('علي') . '&token=%5Bredacted%5D'];
        yield 'encoded percent sign' => ['https://h/?q=%2541&token=1', 'https://h/?q=%2541&token=%5Bredacted%5D'];
        yield 'password with an at sign' => ['https://u:p@ss@h/', 'https://[redacted]@h/'];
        yield 'user without a password' => ['https://secret@h/', 'https://[redacted]@h/'];
    }

    public function testKeepsEveryOtherParameter(): void
    {
        $this->assertSame(
            'https://h/p?a.b=2&a_b=3&id=1&id=2&x%5B%5D=c%3Dd&empty=&bare=&s=1+2',
            UrlSanitizer::sanitize('https://h/p?a.b=2&a_b=3&id=1&id=2&&x[]=c=d&empty=&bare&s=1%202'),
        );
        $this->assertSame('https://h/p', UrlSanitizer::sanitize('https://h/p?'));

        $query = implode('&', array_map(static fn(int $number): string => "p$number=1", range(1, 1500)));
        $this->assertSame("https://h/?$query", UrlSanitizer::sanitize("https://h/?$query"));
    }

    #[DataProvider('separators')]
    public function testFindsASecretBehindEverySeparatorOfTheHost(string $separators): void
    {
        // `ini_set()` cannot change this setting.
        $this->assertSame(
            'https://h/?a=1&token=%5Bredacted%5D&b=3&token=%5Bredacted%5D',
            self::sanitizeInNewProcess(["arg_separator.input=\"$separators\""], 'https://h/?a=1;token=2&b=3&token=4'),
        );
    }

    /** @param list<string> $settings */
    private static function sanitizeInNewProcess(array $settings, string $url): string
    {
        $options = [];
        foreach ($settings as $setting) {
            array_push($options, '-d', $setting);
        }
        $script = 'require $argv[1]; echo ' . UrlSanitizer::class . '::sanitize($argv[2]);';
        $process = proc_open(
            [PHP_BINARY, ...$options, '-r', $script, dirname(__DIR__, 3) . '/vendor/autoload.php', $url],
            [1 => ['pipe', 'w']],
            $pipes,
        );
        self::assertIsResource($process);
        $output = stream_get_contents($pipes[1]);
        self::assertSame(0, proc_close($process));

        return (string) $output;
    }

    /** @return iterable<string, array{string}> */
    public static function separators(): iterable
    {
        yield 'semicolon and ampersand' => [';&'];
        yield 'only semicolon' => [';'];
        yield 'characters with a meaning in a pattern' => ['^]-/;'];
    }

    public function testSanitizePathFindsAnEncodedMarker(): void
    {
        $this->assertSame('/reset%2Dtoken/[redacted]', UrlSanitizer::sanitizePath('/reset%2Dtoken/abc'));
    }

    /** Each key contains only one of the default parts. In a path, the part must be a whole word. */
    #[TestWith(['access_tokens', 'access-token'])]
    #[TestWith(['clientSecrets', 'client.secret'])]
    #[TestWith(['userPasswords', 'user_password'])]
    #[TestWith(['monkey', 'api-key'])]
    #[TestWith(['signatures', 'x-signature'])]
    public function testEveryDefaultPartCountsInAQueryAndAsAWordInAPath(string $key, string $marker): void
    {
        $this->assertSame("https://h/?$key=%5Bredacted%5D", UrlSanitizer::sanitize("https://h/?$key=abc"));
        $this->assertSame("/$key/abc", UrlSanitizer::sanitizePath("/$key/abc"));
        $this->assertSame("/$marker/[redacted]", UrlSanitizer::sanitizePath("/$marker/abc"));
    }

    #[DataProviderExternal(SecretKeys::class, 'secret')]
    public function testRedactsOneTimeCodesAndSessionSecrets(string $key): void
    {
        $this->assertSame(
            'https://h/?a=1&' . urlencode($key) . '=%5Bredacted%5D&' . urlencode("user[$key][]") . '=%5Bredacted%5D',
            UrlSanitizer::sanitize("https://h/?a=1&$key=123456&user[$key][]=123456"),
        );
        $this->assertSame('https://h/?' . urlencode($key . '[value]') . '=%5Bredacted%5D', UrlSanitizer::sanitize("https://h/?{$key}[value]=1"));
        $this->assertSame("/a/$key/[redacted]/b", UrlSanitizer::sanitizePath("/a/$key/123456/b"));
        $this->assertSame('/a/' . urlencode("$key ") . '/[redacted]', UrlSanitizer::sanitizePath('/a/' . urlencode("$key ") . '/123456'));
    }

    #[DataProviderExternal(SecretKeys::class, 'harmless')]
    public function testKeepsNamesThatOnlyResembleASecret(string $key): void
    {
        $this->assertSame("https://h/?$key=123456", UrlSanitizer::sanitize("https://h/?$key=123456"));
        $this->assertSame("/$key/123456", UrlSanitizer::sanitizePath("/$key/123456"));
    }

    public function testFindsAnEncodedNameOfAOneTimeCodeInAPath(): void
    {
        $this->assertSame('/%6Ftp/[redacted]', UrlSanitizer::sanitizePath('/%6Ftp/123456'));
    }

    public function testACustomListReplacesEveryDefaultRule(): void
    {
        $this->assertSame('https://h/?otp=1&color=%5Bredacted%5D', UrlSanitizer::sanitize('https://h/?otp=1&color=red', ['color']));
        $this->assertSame('/otp/1/color/[redacted]', UrlSanitizer::sanitizePath('/otp/1/color/red', ['color']));
    }

    public function testOnlyTheUserOfTheHostIsRemoved(): void
    {
        $this->assertSame('https://[redacted]@h//x@y', UrlSanitizer::sanitize('https://user@h//x@y'));
    }

    #[TestWith(['https://u:p@h/a', 'https://[redacted]@h/a', '/a'])]
    #[TestWith(['//u:p@h/a', '//[redacted]@h/a', '/a'])]
    #[TestWith([" \t\r\n\0\x1F\x7Fhttps://u:p@h/a \n\x7F", 'https://[redacted]@h/a', '/a'])]
    #[TestWith([' //u:p@ss@h/a', '//[redacted]@h/a', '/a'])]
    #[TestWith(['from https://u:p@ss@h/a', 'from https://[redacted]@h/a', 'from https://[redacted]@h/a'])]
    #[TestWith(['/go/https://u@h/a/https://u@h', '/go/https://[redacted]@h/a/https://[redacted]@h', '/go/https://[redacted]@h/a/https://[redacted]@h'])]
    #[TestWith(['https://h/go/https://u:p@h/token/x', 'https://h/go/https://[redacted]@h/token/x', '/go/https://[redacted]@h/token/[redacted]'])]
    #[TestWith(['/a//b@c/https://h/x@y', '/a//b@c/https://h/x@y', '/a//b@c/https://h/x@y'])]
    #[TestWith(["\nhttps://u:p@h/a ?\t", 'https://[redacted]@h/a ', '/a '])]
    #[TestWith(['https://h//x@y', 'https://h//x@y', '//x@y'])]
    #[TestWith(['https://u:p@h//team@acme/a', 'https://[redacted]@h//team@acme/a', '//team@acme/a'])]
    #[TestWith(['from //u:p@h/a', 'from //u:p@h/a', 'from //u:p@h/a'])]
    #[TestWith(['Referer: https://u:p@h/a', 'Referer: https://[redacted]@h/a', ' https://[redacted]@h/a'])]
    #[TestWith(['https://u:p%2F%3F%23%40w@h/a', 'https://[redacted]@h/a', '/a'])]
    #[TestWith(['https://u:p%40h/a', 'https://[redacted]@h/a', '/a'])]
    #[TestWith(['https://h or a@b/c', 'https://[redacted]@b/c', '/c'])]
    #[TestWith(['/go/https%3A%2F%2Fu%3Ap%40h/x', '/go/https%3A%2F%2F[redacted]@h/x', '/go/https%3A%2F%2F[redacted]@h/x'])]
    #[TestWith(['/go/https:%2f%2Fu:p@h/x@y', '/go/https:%2f%2F[redacted]@h/x@y', '/go/https:%2f%2F[redacted]@h/x@y'])]
    #[TestWith(['/go/https%3A//u%3Ap%40h/x', '/go/https%3A//[redacted]@h/x', '/go/https%3A//[redacted]@h/x'])]
    #[TestWith(['/go/https%253A%252F%252Fu%253Ap%2540h/x', '/go/https%253A%252F%252F[redacted]@h/x', '/go/https%253A%252F%252F[redacted]@h/x'])]
    #[TestWith(['/go/https%3A%2F%2Fu%3Ap%252Fw%40h/x', '/go/https%3A%2F%2F[redacted]@h/x', '/go/https%3A%2F%2F[redacted]@h/x'])]
    #[TestWith(['/go/https%3A%2F%2Fh%2Fa%40b/x', '/go/https%3A%2F%2Fh%2Fa%40b/x', '/go/https%3A%2F%2Fh%2Fa%40b/x'])]
    #[TestWith(['/go/https%3A%2F%2Fh%3Fa%40b/x', '/go/https%3A%2F%2Fh%3Fa%40b/x', '/go/https%3A%2F%2Fh%3Fa%40b/x'])]
    #[TestWith(['/go/https%253A%252F%252Fh%23x@y/x', '/go/https%253A%252F%252Fh%23x@y/x', '/go/https%253A%252F%252Fh%23x@y/x'])]
    #[TestWith(['/go/https%253A%252F%252Fu%25252Fp@h/x', '/go/https%253A%252F%252F[redacted]@h/x', '/go/https%253A%252F%252F[redacted]@h/x'])]
    #[TestWith(['/go/https://token.a@h/abc', '/go/https://[redacted]@h/abc', '/go/https://[redacted]@h/abc'])]
    #[TestWith(['/go/https%3A%2F%2Fh%23a%40b/x', '/go/https%3A%2F%2Fh%23a%40b/x', '/go/https%3A%2F%2Fh%23a%40b/x'])]
    public function testCredentialsAreFoundWhereverAUrlStarts(string $url, string $sanitized, string $path): void
    {
        $this->assertSame($sanitized, UrlSanitizer::sanitize($url));
        $this->assertSame($path, UrlSanitizer::sanitizePath($url));
    }

    public function testCredentialsInTheUrlOfAParameterAreRedacted(): void
    {
        $this->assertSame(
            'https://h/?to=' . urlencode('https://[redacted]@h/?a=b@c') . '&mail=a%40b',
            UrlSanitizer::sanitize('https://h/?to=' . urlencode('https://u:p@h/?a=b@c') . '&mail=a@b'),
        );
        $this->assertSame('https://h/?' . urlencode('https://[redacted]@h') . '=', UrlSanitizer::sanitize('https://h/?https://u:p@h'));
        foreach (['https://h?mail=a@b', 'https://h#a@b', 'https://h/a@b'] as $withoutCredentials) {
            $this->assertSame('https://h/?to=' . urlencode($withoutCredentials), UrlSanitizer::sanitize('https://h/?to=' . urlencode($withoutCredentials)));
        }
    }

    #[TestWith(['https://h/?https://u:p=w@h', 'https://h/?', 'https://[redacted]@h', '='])]
    #[TestWith(['What? https://u:p=w@h/x', 'What?', ' https://[redacted]@h/x', '='])]
    #[TestWith(['https://h/?to=https://u:p=w@h', 'https://h/?to=', 'https://[redacted]@h', ''])]
    #[TestWith(['https://h/?to=%20//u:p@h', 'https://h/?to=', ' //[redacted]@h', ''])]
    #[TestWith(['https://h/?+//u:p@h', 'https://h/?', ' //[redacted]@h', '='])]
    #[TestWith(['https://h/?%20//u:p@h=1', 'https://h/?', ' //[redacted]@h', '=1'])]
    #[TestWith(['https://h/?+//u:token@k=abc', 'https://h/?', ' //[redacted]@k', '=abc'])]
    #[TestWith(['https://h/?https:/%2Fu:token@k=https:%2F/u:p@h', 'https://h/?', 'https://[redacted]@k', '=https%3A%2F%2F%5Bredacted%5D%40h'])]
    #[TestWith(['https://h/?https://u:token@k=abc', 'https://h/?', 'https://[redacted]@k', '=abc'])]
    #[TestWith(['https://h/?https://u:p@token=abc', 'https://h/?', 'https://[redacted]@token', '=%5Bredacted%5D'])]
    #[TestWith(['https://h/?to=https%3A%2F%2Fi%2F%3Fn%3Dhttps%253A%252F%252Fk%23x%40y', 'https://h/?to=', 'https://i/?n=https%3A%2F%2Fk#x@y', ''])]
    #[TestWith(['https://h/?to=%2F%2Fu%3Ap%40h', 'https://h/?to=', '//[redacted]@h', ''])]
    #[TestWith(['https://h/?to=/a//b@c', 'https://h/?to=', '/a//b@c', ''])]
    #[TestWith(['https://h/?to=https%3A%2F%2Fi%2F%3Fn%3Dhttps%253A%252F%252Fu%253Ap%2540h', 'https://h/?to=', 'https://i/?n=https%3A%2F%2F[redacted]@h', ''])]
    #[TestWith(['https://h/?to=https://i&mail=a@b', 'https://h/?to=', 'https://i', '&mail=a%40b'])]
    public function testCredentialsInAParameterAreFoundHoweverTheyAreWritten(string $url, string $before, string $encoded, string $after): void
    {
        $this->assertSame($before . urlencode($encoded) . $after, UrlSanitizer::sanitize($url));
    }

    public function testAUrlThatIsTooLongForTheLimitsOfTheHostIsDropped(): void
    {
        // PHP keeps a pattern as it compiled it first, so these settings have an effect only in a new process.
        $limits = ['pcre.jit=0', 'pcre.backtrack_limit=1000'];
        $long = str_repeat('h', 5000);
        $this->assertSame("https://[redacted]@$long", self::sanitizeInNewProcess($limits, "https://user:password@$long"));
        $this->assertSame('', self::sanitizeInNewProcess($limits, 'https://' . str_repeat('p@', 5000) . 'h'));
    }

    public function testAWordAfterABracketIsAlsoAName(): void
    {
        $this->assertSame('https://h/?user%5B0%5Dotp=%5Bredacted%5D', UrlSanitizer::sanitize('https://h/?user[0]otp=1'));
    }

    public function testAPathKeepsItsLettersAndEncodedCharacters(): void
    {
        $this->assertSame('/عميل/%D8%B9%2541/token/[redacted]', UrlSanitizer::sanitizePath('https://h/عميل/%D8%B9%2541/token/سر?a=1'));
    }

    public function testAMarkerWithoutAValueChangesNothingAfterIt(): void
    {
        $this->assertSame('/reset/token', UrlSanitizer::sanitizePath('/reset/token'));
        $this->assertSame('/reset/token/', UrlSanitizer::sanitizePath('/reset/token/'));
    }

    public function testACustomMarkerIsPlainTextWithoutTheSpacesAroundIt(): void
    {
        $this->assertSame('/color/[redacted]', UrlSanitizer::sanitizePath('/color/red', ['', ' color ']));
        $this->assertSame('/a.b/[redacted]/axb/1', UrlSanitizer::sanitizePath('/a.b/1/axb/1', ['a.b']));
        $this->assertSame('/a%2Fb/[redacted]', UrlSanitizer::sanitizePath('/a%2Fb/1', ['a/b']));
    }
}
