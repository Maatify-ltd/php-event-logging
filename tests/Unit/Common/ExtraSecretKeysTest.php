<?php

declare(strict_types=1);

namespace Maatify\EventLogging\Tests\Unit\Common;

use Maatify\EventLogging\Common\ExtraSecretKeys;
use Maatify\EventLogging\Common\MetadataRedactor;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ExtraSecretKeysTest extends TestCase
{
    /** @param list<string> $names */
    #[DataProvider('keyNames')]
    public function testAKeyMatchesWhenItContainsAName(array $names, int|string $key, bool $matches): void
    {
        $keys = $this->keys($names);

        $this->assertSame($matches, $keys->holdsSecret($key, 'value'));
        $this->assertSame([$key => $matches ? '[redacted]' : 'value'], MetadataRedactor::redact([$key => 'value'], [], $keys));
    }

    /** @return iterable<string, array{list<string>, int|string, bool}> */
    public static function keyNames(): iterable
    {
        foreach (['national_id', 'nationalId', 'NATIONAL-ID', 'national id', 'nationalid', 'customer.national.id', 'national_id_2', "national\x00id"] as $key) {
            yield "national_id finds {$key}" => [['national_id'], $key, true];
            yield "National Id finds {$key}" => [['National Id'], $key, true];
        }
        yield 'part of a longer name' => [['iban'], 'customerIban', true];
        yield 'number at the end' => [['iban'], 'IBAN-2', true];
        yield 'other words' => [['national_id'], 'nationality', false];
        yield 'words in another order' => [['national_id'], 'id_national', false];
        yield 'inside a word' => [['card'], 'discard_reason', true];
        yield 'second name' => [['iban', 'cvv'], 'cvv', true];
        yield 'integer key' => [['12'], 5123, true];
        yield 'another integer key' => [['12'], 13, false];
        yield 'Arabic' => [['الرقم_القومي'], 'الرقم القومي للعميل', true];
        yield 'letter case outside ASCII' => [['ΚΩΔΙΚΟΣ'], 'νέος_κωδικος', true];
        yield 'Turkish name in lower case' => [['KİMLİK_NO'], mb_strtolower('KİMLİK_NO'), true];
        yield 'Turkish key in upper case' => [['kimlik_no'], 'KİMLİK_NO', true];
        yield 'Turkish letter without a dot' => [['kımlık'], 'KIMLIK', true];
        yield 'German key in upper case' => [['straße'], 'STRASSE', true];
        yield 'separate accent' => [['cle'], "cle\u{301}", true];
        yield 'separator outside ASCII' => [['national—id'], 'national_id', true];
        yield 'invalid UTF-8' => [['iban'], "\xFFib\xE2an\xC3", true];
        yield 'empty key' => [['iban'], '', false];
        yield 'no names' => [[], 'iban', false];
    }

    public function testTheLetterCaseMakesNoDifferenceInAnyScript(): void
    {
        $different = [];
        for ($codePoint = 0x41; $codePoint <= 0x1FFFF; $codePoint++) {
            $letter = $codePoint >= 0xD800 && $codePoint <= 0xDFFF ? '' : (string) mb_chr($codePoint, 'UTF-8');
            if (preg_match('/^\p{L}$/u', $letter) !== 1) {
                continue;
            }
            foreach ([mb_strtoupper($letter, 'UTF-8'), mb_strtolower($letter, 'UTF-8'), mb_convert_case($letter, MB_CASE_TITLE, 'UTF-8')] as $other) {
                if ($other !== $letter && (! $this->keys([$letter])->holdsSecret($other, 'x') || ! $this->keys([$other])->holdsSecret($letter, 'x'))) {
                    $different[] = "{$letter} {$other}";
                }
            }
        }

        $this->assertSame([], $different);
    }

    public function testAFlagOrNullIsNoSecret(): void
    {
        $values = ['iban_verified' => true, 'iban_missing' => false, 'iban' => null];

        $this->assertSame($values, MetadataRedactor::redact($values, [], $this->keys(['iban'])));
        $this->assertSame(
            ['iban' => '[redacted]', 'iban_count' => '[redacted]', 'ibans' => '[redacted]'],
            MetadataRedactor::redact(['iban' => '', 'iban_count' => 0, 'ibans' => ['a']], [], $this->keys(['iban'])),
        );
    }

    public function testNestedKeysAreFound(): void
    {
        $this->assertSame(
            ['bank' => [['iban' => '[redacted]', 'name' => 'B']], 'section' => 'billing'],
            MetadataRedactor::redact(['bank' => [['iban' => 'X', 'name' => 'B']], 'section' => 'billing'], [], $this->keys(['iban'])),
        );
    }

    public function testWhatIsUnderAnExtraNameDoesNotCountTowardTheLimits(): void
    {
        $deep = [];
        for ($level = 0; $level < 40; $level++) {
            $deep = [$deep];
        }

        $this->assertSame(['iban' => '[redacted]'], MetadataRedactor::redact(['iban' => $deep], null, $this->keys(['iban'])));
    }

    #[DataProvider('paths')]
    public function testThePathSegmentAfterANameIsRedacted(string $path, string $expected): void
    {
        $this->assertSame($expected, $this->keys(['national_id', 'iban', 'الرقم_القومي', 'ΚΩΔΙΚΟΣ', 'clé'])->sanitizePath($path));
    }

    /** @return iterable<array{string, string}> */
    public static function paths(): iterable
    {
        yield ['/national-id/123/edit', '/national-id/[redacted]/edit'];
        yield ['/national%2Did/123', '/national%2Did/[redacted]'];
        yield ['/customers/7/iban', '/customers/7/iban'];
        yield ['/iban/', '/iban/'];
        yield ['/iban//x', '/iban//x'];
        yield ['/token/iban/x', '/token/[redacted]/[redacted]'];
        // On macOS, parse_url() of PHP damages such letters.
        yield ['/الرقم-القومي/x/عميل', '/الرقم-القومي/[redacted]/عميل'];
        yield ['/' . rawurlencode('الرقم-القومي') . '/x', '/' . rawurlencode('الرقم-القومي') . '/[redacted]'];
        yield ['/κωδικος/x', '/κωδικος/[redacted]'];
        yield ['/CLÉ/x', '/CLÉ/[redacted]'];
        yield ['/iban/token/x', '/iban/[redacted]/[redacted]'];
        yield ['/otp/national-id/iban/x/y', '/otp/[redacted]/[redacted]/[redacted]/y'];
        yield ['https://example.com/iban/x?iban=y#z', '/iban/[redacted]'];
        yield ['https://example.com', ''];
        yield ['http:///iban/x', '[redacted]'];
        yield ['/iban/iban1/x', '/iban/[redacted]/[redacted]'];
        yield ['iban/1', 'iban/[redacted]'];
        yield [' https://u:p@h/a/iban/x', '/a/iban/[redacted]'];
        yield ['/x/https://iban:p@h/9', '/x/https://[redacted]@h/9'];
        yield ['https://h//iban@x/y', '//iban@x/[redacted]'];
        yield ['https://u:p@h//x@y/iban/1', '//x@y/iban/[redacted]'];
        yield ['/go/https%3A%2F%2Fu%3Ap%40h/iban/1', '/go/https%3A%2F%2F[redacted]@h/iban/[redacted]'];
        yield ['from https://u:p@h/iban/x', 'from https://[redacted]@h/iban/[redacted]'];
        yield ['', ''];
    }

    /** @param array<mixed> $names */
    #[DataProvider('invalidNames')]
    public function testAnInvalidListIsNotAccepted(array $names): void
    {
        $this->assertNull(ExtraSecretKeys::from($names));
    }

    /** @return iterable<string, array{array<mixed>}> */
    public static function invalidNames(): iterable
    {
        yield 'empty name, which every key contains' => [['']];
        yield 'only separators' => [['_- .']];
        yield 'only separators outside ASCII' => [['—،']];
        yield 'after a valid name' => [['iban', ' ']];
        yield 'names as keys' => [['iban' => true]];
        yield 'nested list' => [[['iban']]];
        yield 'number' => [[12]];
    }

    /** @param list<string> $names */
    private function keys(array $names): ExtraSecretKeys
    {
        $keys = ExtraSecretKeys::from($names);
        $this->assertNotNull($keys);

        return $keys;
    }
}
