<?php

declare(strict_types=1);

namespace Maatify\EventLogging\Tests\Regression;

use Maatify\EventLogging\Tests\Support\PublicContract;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/** Makes every change of the public contract visible in review. */
final class PublicContractTest extends TestCase
{
    public function testThePublicContractChangesOnlyOnPurpose(): void
    {
        $this->assertStringEqualsFile(
            __DIR__ . '/../Fixtures/public-contract.txt',
            PublicContract::describe(),
            'After an approved change, run: php tests/Support/dump-public-contract.php > tests/Fixtures/public-contract.txt',
        );
    }

    public function testThePackageReferenceListsEveryPublicType(): void
    {
        $reference = (string) file_get_contents(__DIR__ . '/../../EVENT_LOGGING_PACKAGE_REFERENCE.md');
        $inventory = strstr((string) strstr($reference, "\n### Package-wide classes\n"), "\n### URL and metadata sanitizers\n", true);
        $this->assertIsString($inventory);

        $listed = [];
        $domain = '';
        foreach (explode("\n", $inventory) as $line) {
            if (preg_match('/^#### (\w+)$/', $line, $heading) === 1) {
                $domain = $heading[1];
            } elseif (preg_match('/^\| `([\w\\\\]+)` \| (.+) \|$/', $line, $row) === 1) {
                preg_match_all('/`(\w+)`/', $row[2], $names);
                foreach ($domain === '' ? [$row[1]] : $names[1] as $name) {
                    $listed[] = 'Maatify\\EventLogging\\' . ($domain === '' ? $name : "$domain\\{$row[1]}\\$name");
                }
            }
        }
        sort($listed);

        $this->assertSame(PublicContract::types(), $listed);
    }

    /** A host can implement these interfaces, so the reference must name everything that it has to write. */
    public function testThePackageReferenceNamesEveryMethodOfAnInterface(): void
    {
        $reference = (string) file_get_contents(__DIR__ . '/../../EVENT_LOGGING_PACKAGE_REFERENCE.md');
        $missing = [];
        $checked = 0;
        foreach (PublicContract::types() as $type) {
            if (!interface_exists($type)) {
                continue;
            }
            foreach ((new ReflectionClass($type))->getMethods() as $method) {
                if ($method->getDeclaringClass()->isInternal()) {
                    continue;
                }
                $checked++;
                if (preg_match('/`(?:[^`]*\W)?' . $method->name . '\(/', $reference) !== 1) {
                    $missing[] = $type . '::' . $method->name . '()';
                }
            }
        }

        $this->assertGreaterThan(0, $checked);
        $this->assertSame([], $missing);
    }
}
