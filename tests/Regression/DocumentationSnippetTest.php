<?php

declare(strict_types=1);

namespace Maatify\EventLogging\Tests\Regression;

use Maatify\EventLogging\AuthoritativeAudit\Service\AuthoritativeAuditDefaultPolicy;
use Maatify\EventLogging\Common\MetadataSanitizer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** A reader copies one block of PHP at a time, so each block must import the classes that it uses. */
final class DocumentationSnippetTest extends TestCase
{
    #[DataProvider('snippets')]
    public function testEverySnippetImportsItsClasses(string $code): void
    {
        $tokens = array_values(array_filter(
            \PhpToken::tokenize(str_starts_with($code, '<?php') ? $code : "<?php\n{$code}", TOKEN_PARSE),
            static fn(\PhpToken $token): bool => ! $token->isIgnorable(),
        ));
        $imported = $used = [];
        foreach ($tokens as $index => $token) {
            $previous = $tokens[$index - 1] ?? null;
            if ($token->is(T_NAME_QUALIFIED) && $previous?->is(T_USE) === true) {
                // PHP-DI is no dependency of the package.
                $this->assertTrue($token->text === 'DI\\ContainerBuilder' || class_exists($token->text) || interface_exists($token->text) || enum_exists($token->text), $token->text);
                $imported[] = substr((string) strrchr($token->text, '\\'), 1);
            } elseif ($token->is(T_STRING) && preg_match('/^[A-Z]\w*[a-z]/', $token->text) === 1
                && $previous?->is([T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION, T_CONST]) !== true) {
                $used[] = $token->text;
            }
        }

        // Classes of PHP need no import in a file without a namespace. MyAuditTrailPolicy is the class of the reader.
        $missing = array_filter(array_diff($used, $imported), static fn(string $name): bool => $name !== 'MyAuditTrailPolicy' && ! class_exists($name) && ! interface_exists($name));

        $this->assertSame([], array_values(array_unique($missing)));
        $this->assertSame([], array_values(array_diff($imported, $used)), 'Unused imports');
    }

    /** The guide lists every value of every enum that a recorder accepts. */
    public function testTheGuideListsTheValuesOfTheEnums(): void
    {
        $root = dirname(__DIR__, 2);
        $listed = [];
        preg_match_all('/^\| `\w+` \| (\w+) \| `(\w+)` \| (`.+`) \|$/m', (string) file_get_contents("{$root}/docs/guides/USAGE_GUIDE.md"), $rows, PREG_SET_ORDER);
        foreach ($rows as [, $domain, $enum, $values]) {
            $listed["{$domain}/{$enum}"] = explode(', ', str_replace('`', '', $values));
        }

        $expected = [];
        foreach (glob("{$root}/src/*/Enum/*Enum.php") ?: [] as $file) {
            $enum = basename($file, '.php');
            $domain = basename(dirname($file, 2));
            $class = "Maatify\\EventLogging\\{$domain}\\Enum\\{$enum}";
            if ($domain !== 'Common' && is_subclass_of($class, \BackedEnum::class)) {
                $expected["{$domain}/{$enum}"] = array_map(static fn(\BackedEnum $case): string => (string) $case->value, $class::cases());
            }
        }

        $this->assertEqualsCanonicalizing(array_keys($expected), array_keys($listed));
        foreach ($expected as $enum => $values) {
            $this->assertSame($values, $listed[$enum], $enum);
        }
    }

    /** The section about problems names keys that are taken for a secret, and keys to use instead. */
    public function testTheKeysOfTheGuideBehaveAsDescribed(): void
    {
        $this->assertSame(
            ['keyword' => '[redacted]', 'search_text' => 'ali'],
            MetadataSanitizer::sanitize(['keyword' => 'ali', 'search_text' => 'ali']),
        );
        $policy = new AuthoritativeAuditDefaultPolicy();
        $this->assertFalse($policy->validatePayload(['password_changed' => true]));
        $this->assertTrue($policy->validatePayload(['credentials_changed' => true]));
    }

    /** @return iterable<string, array{string}> */
    public static function snippets(): iterable
    {
        foreach (['README.md', 'docs/guides/USAGE_GUIDE.md', 'docs/guides/UPGRADE_FROM_EVENT_LOGGING_1.0.md'] as $file) {
            $text = (string) file_get_contents(dirname(__DIR__, 2) . '/' . $file);
            preg_match_all('/^```php\n(.*?)^```$/ms', $text, $matches, PREG_OFFSET_CAPTURE);
            foreach ($matches[1] as [$code, $offset]) {
                yield $file . ':' . (substr_count($text, "\n", 0, $offset) + 1) => [$code];
            }
        }
    }
}
