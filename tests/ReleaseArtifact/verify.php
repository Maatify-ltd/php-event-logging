<?php

declare(strict_types=1);

/**
 * Checks the archives of the checked-out commit as the release of one exact version.
 *
 * Usage: composer verify:release -- <version> <full-commit-sha>
 */

use Maatify\EventLogging\Tests\ReleaseArtifact\ReleaseArtifactVerifier;

require __DIR__ . '/Workspace.php';
require __DIR__ . '/ReleaseArtifactVerifier.php';

$arguments = $_SERVER['argv'] ?? null;
if (!is_array($arguments) || count($arguments) !== 3 || !is_string($arguments[1]) || !is_string($arguments[2])) {
    fwrite(STDERR, "Usage: composer verify:release -- <version> <full-commit-sha>\n");
    exit(2);
}
[, $target, $sha] = $arguments;

try {
    $result = (new ReleaseArtifactVerifier(dirname(__DIR__, 2)))->verify($target, $sha);
} catch (RuntimeException $exception) {
    fwrite(STDERR, "Not verified: {$exception->getMessage()}\n");
    exit(1);
}

echo ReleaseArtifactVerifier::report($target, $sha, $result);

exit($result['failures'] === [] ? 0 : 1);
