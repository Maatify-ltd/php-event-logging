<?php

declare(strict_types=1);

namespace Maatify\EventLogging\Tests\Regression;

use FilesystemIterator;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/** Checks that CI runs the tests when a file changes that they read. */
final class WorkflowTest extends TestCase
{
    public function testCiRunsTheTestsForEveryFileThatTheyRead(): void
    {
        $root = (string) realpath(__DIR__ . '/../..');
        [$directories, $files] = $this->relevantPaths($root);
        $read = $this->filesThatTestsRead($root);

        // Without these, the search itself would no longer find anything.
        $this->assertContains('docs/architecture/AUTHORITATIVE_AUDIT_PIPELINE.md', $read);
        $this->assertContains('docs/guides/UPGRADE_FROM_EVENT_LOGGING_1.0.md', $read);
        $this->assertContains('EVENT_LOGGING_PACKAGE_REFERENCE.md', $read);

        $skipped = array_filter(
            $read,
            static fn(string $path): bool => ! in_array($path, $files, true)
                && array_filter($directories, static fn(string $directory): bool => str_starts_with($path, $directory)) === [],
        );
        $this->assertSame([], array_values($skipped), 'Add these files to is_relevant() in .github/workflows/ci.yml.');
    }

    /** @return array{list<string>, list<string>} The directories and the files that is_relevant() of the workflow names. */
    private function relevantPaths(string $root): array
    {
        $workflow = (string) file_get_contents($root . '/.github/workflows/ci.yml');
        $found = preg_match('/def is_relevant\(path\):.*?startswith\(\((.*?)\)\).*?path in \{(.*?)\}/s', $workflow, $lists);
        $this->assertSame(1, $found, 'The workflow has no is_relevant() that this test can read.');

        return [$this->quoted($lists[1]), $this->quoted($lists[2])];
    }

    /** @return list<string> */
    private function quoted(string $python): array
    {
        preg_match_all('/"([^"]+)"/', $python, $matches);

        return $matches[1];
    }

    /** @return list<string> Files outside `vendor/`, relative to the repository, that a `__DIR__ . '/…'` in the tests leads to. */
    private function filesThatTestsRead(string $root): array
    {
        $read = [];
        /** @var SplFileInfo $file */
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/tests', FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            preg_match_all("~__DIR__ \\. '(/[^']+)'~", (string) file_get_contents($file->getPathname()), $paths);
            foreach ($paths[1] as $path) {
                $target = realpath($file->getPath() . $path);
                if ($target !== false && is_file($target) && ! str_starts_with($target, $root . '/vendor/')) {
                    $read[substr($target, strlen($root) + 1)] = true;
                }
            }
        }

        return array_keys($read);
    }
}
