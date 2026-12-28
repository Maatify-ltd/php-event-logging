<?php

declare(strict_types=1);

namespace Maatify\EventLogging\Tests\Regression;

use PHPUnit\Framework\TestCase;

/** Checks that CI runs the tests when a file changes whose repository path is written in the tests. */
final class WorkflowTest extends TestCase
{
    /** They name release files as text, and read them only in a repository of their own or for a release. */
    private const RELEASE_ARTIFACT = [
        'tests/Regression/PublishedArtifactVerifierTest.php',
        'tests/Regression/ReleaseArtifactVerifierTest.php',
        'tests/ReleaseArtifact/ReleaseArtifactVerifier.php',
    ];

    public function testCiRunsTheTestsForEveryFileThatTheyName(): void
    {
        $root = dirname(__DIR__, 2);
        [$directories, $files] = $this->relevantPaths($root);
        $named = $this->filesThatTestsName($root);

        // Without these, the search itself would no longer find anything.
        $this->assertContains('docs/architecture/AUTHORITATIVE_AUDIT_PIPELINE.md', $named);
        $this->assertContains('docs/guides/UPGRADE_FROM_EVENT_LOGGING_1.0.md', $named);
        $this->assertContains('EVENT_LOGGING_PACKAGE_REFERENCE.md', $named);

        $skipped = array_filter(
            $named,
            static fn(string $path): bool => ! in_array($path, $files, true)
                && array_filter($directories, static fn(string $directory): bool => str_starts_with($path, $directory)) === [],
        );
        $this->assertSame([], array_values($skipped), 'Add these files to is_relevant() in .github/workflows/ci.yml.');
    }

    /** @return array{list<string>, list<string>} The directories and the files that is_relevant() of the workflow names. */
    private function relevantPaths(string $root): array
    {
        $workflow = (string) preg_replace('/#.*/', '', (string) file_get_contents($root . '/.github/workflows/ci.yml'));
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

    /** @return list<string> */
    private function filesThatTestsName(string $root): array
    {
        exec('git -C ' . escapeshellarg($root) . ' -c core.quotePath=false ls-files', $tracked, $exitCode);
        $this->assertSame(0, $exitCode, 'Git could not list the files of the repository.');

        $tests = '';
        foreach ($tracked as $path) {
            if (str_starts_with($path, 'tests/') && $path !== 'tests/Regression/WorkflowTest.php' && ! in_array($path, self::RELEASE_ARTIFACT, true)) {
                $tests .= file_get_contents($root . '/' . $path) . "\n";
            }
        }

        // `/README.md`, `../README.md` and `$root/README.md` name the file of the root, and so does the
        // copy that the Consumer Verification Harness installs, but `schema/README.md` does not.
        $before = '(?:(?<![\w./-])|(?<![\w-])/|\$(?:\w+->)?\w+/|%s/|/vendor/maatify/php-event-logging/)';

        return array_values(array_filter(
            $tracked,
            static fn(string $path): bool => preg_match('~' . $before . preg_quote($path, '~') . '(?![\w.-])~', $tests) === 1,
        ));
    }
}
