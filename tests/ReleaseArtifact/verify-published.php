<?php

declare(strict_types=1);

/**
 * Installs one published version from Packagist in a new project, and compares it with the qualified commit.
 *
 * Usage: composer verify:published -- <version> <full-commit-sha> <qualification-file> <acceptance-file>
 */

use Maatify\EventLogging\Tests\ReleaseArtifact\PublishedArtifactVerifier;
use Maatify\EventLogging\Tests\ReleaseArtifact\ReleaseArtifactVerifier;
use Maatify\EventLogging\Tests\ReleaseArtifact\Workspace;

require __DIR__ . '/Workspace.php';
require __DIR__ . '/ReleaseArtifactVerifier.php';
require __DIR__ . '/PublishedArtifactVerifier.php';

$arguments = array_filter(is_array($_SERVER['argv'] ?? null) ? $_SERVER['argv'] : [], is_string(...));
if (count($arguments) !== 5) {
    fwrite(STDERR, "Usage: composer verify:published -- <version> <full-commit-sha> <qualification-file> <acceptance-file>\n");
    exit(2);
}
[, $target, $sha, $qualification, $acceptance] = array_values($arguments);

$cause = PublishedArtifactVerifier::INPUT;
try {
    $texts = [Workspace::read($qualification), Workspace::read($acceptance)];
    $cause = PublishedArtifactVerifier::UNDETERMINED;
    $result = (new PublishedArtifactVerifier(dirname(__DIR__, 2)))->verify($target, $sha, ...$texts);
} catch (RuntimeException $exception) {
    $result = ['failures' => [[$cause, $exception->getMessage()]], 'evidence' => []];
}

echo 'Published artifact of ' . ReleaseArtifactVerifier::PACKAGE . " {$target}, qualified at {$sha}\n\nEvidence:\n";
foreach ($result['evidence'] as $name => $fact) {
    echo "  {$name}: {$fact}\n";
}

if ($result['failures'] !== []) {
    echo "\nProblems and their causes:\n";
    foreach ($result['failures'] as [$cause, $problem]) {
        echo "  {$cause}  {$problem}\n";
    }
}
echo "\nPublication integrity: " . ($result['failures'] === [] ? 'PASS' : 'NOT PASS') . "\n";

exit($result['failures'] === [] ? 0 : 1);
