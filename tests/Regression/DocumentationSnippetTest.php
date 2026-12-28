<?php

declare(strict_types=1);

namespace Maatify\EventLogging\Tests\Regression;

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
