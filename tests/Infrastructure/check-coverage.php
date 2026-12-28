<?php

declare(strict_types=1);

/**
 * Fails when the tests run fewer lines of src/ than the given percentage.
 *
 * Usage: php tests/Infrastructure/check-coverage.php CLOVER_FILE MINIMUM_PERCENT
 */

$arguments = $_SERVER['argv'] ?? null;
if (!is_array($arguments) || count($arguments) !== 3 || !is_string($arguments[1]) || !is_string($arguments[2]) || !is_numeric($arguments[2])) {
    fwrite(STDERR, "Usage: check-coverage.php CLOVER_FILE MINIMUM_PERCENT\n");
    exit(2);
}
[, $file, $minimum] = $arguments;

$report = is_file($file) ? simplexml_load_file($file) : false;
$lines = $report === false ? 0 : (int) $report->project->metrics['statements'];
$covered = $report === false ? 0 : (int) $report->project->metrics['coveredstatements'];
if ($lines === 0) {
    fwrite(STDERR, "{$file} is not a coverage report with lines.\n");
    exit(1);
}

$passed = $covered * 100 >= (float) $minimum * $lines;
printf("%s: %d of %d lines are covered, %.2F%%. The minimum is %s%%.\n", $passed ? 'Passed' : 'Failed', $covered, $lines, 100 * $covered / $lines, $minimum);
exit($passed ? 0 : 1);
