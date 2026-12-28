<?php

declare(strict_types=1);

require_once __DIR__ . '/00-bootstrap.php';

use Maatify\EventLogging\AuditTrail\Factory\AuditTrailFactory;
use Maatify\EventLogging\AuthoritativeAudit\Factory\AuthoritativeAuditFactory;
use Maatify\EventLogging\BehaviorTrace\Factory\BehaviorTraceFactory;
use Maatify\EventLogging\DeliveryOperations\Factory\DeliveryOperationsFactory;
use Maatify\EventLogging\DiagnosticsTelemetry\Factory\DiagnosticsTelemetryFactory;
use Maatify\EventLogging\Exception\EventLoggingExceptionInterface;
use Maatify\EventLogging\SecuritySignals\Factory\SecuritySignalsFactory;
use Maatify\SharedCommon\Contracts\ClockInterface;

/**
 * 21 - Cron jobs
 *
 * Make audit events readable every minute, and delete old events every night. To use it:
 *
 * 1. Copy this file, and replace 00-bootstrap.php, example_pdo() and example_clock() with your own.
 * 2. Choose the days in example_delete_old_events(), and remove the lines of the domains whose tables you did not create.
 * 3. Add these lines to your crontab, with the path of your PHP. Leave out the first one if you do not use
 *    AuthoritativeAudit.
 * 4. Run your commands once by hand, to see that the paths are right. `old-events` then deletes at once.
 *
 *     * * * * * /usr/bin/php -d display_errors=stderr /path/to/21-cron.php audit > /dev/null
 *     30 3 * * * /usr/bin/php -d display_errors=stderr /path/to/21-cron.php old-events > /dev/null
 *
 * Every problem is written to the error output, which cron sends you if your server can send mail.
 *
 * Retries of failed deliveries need your own code that sends them, so example 19 shows that job.
 */

/** Names a failure without its message, which can contain details of the database. The code can be an SQLSTATE. */
function example_failure(Throwable $e): string
{
    return $e::class . ', code ' . ($e->getPrevious() ?? $e)->getCode();
}

/** Returns whether all audit events are copied in time. */
function example_copy_audit_events(PDO $pdo, ClockInterface $clock): bool
{
    $result = AuthoritativeAuditFactory::createOutboxWorker($pdo, $clock)->run();
    echo "Copied {$result->copied} audit events, {$result->failed} failed, {$result->status->pending} still wait.\n";

    if ($result->status->setAside > 0 || ($result->status->oldestPendingSeconds ?? 0) > 300) {
        fwrite(STDERR, "Authoritative audit events are not being copied, {$result->status->setAside} of them are set aside. The Usage Guide says what to do.\n");

        return false;
    }

    return true;
}

/**
 * Deletes old events permanently. Returns whether every domain succeeded.
 *
 * You decide about the days, and your legal duties apply. Remove a line to keep all events of its domain. Example 18
 * shows how to move events to an archive instead. Authoritative audit events are never deleted. In DeliveryOperations, keep
 * events longer than all attempts of a delivery take, because deleting one of a delivery that still waits can end its
 * retries.
 */
function example_delete_old_events(PDO $pdo, ClockInterface $clock): bool
{
    $domains = [
        'AuditTrail' => [AuditTrailFactory::createArchiver($pdo, $clock), 90],
        'SecuritySignals' => [SecuritySignalsFactory::createArchiver($pdo, $clock), 180],
        'BehaviorTrace' => [BehaviorTraceFactory::createArchiver($pdo, $clock), 180],
        'DiagnosticsTelemetry' => [DiagnosticsTelemetryFactory::createArchiver($pdo, $clock), 30],
        'DeliveryOperations' => [DeliveryOperationsFactory::createArchiver($pdo, $clock), 180],
    ];
    $succeeded = true;

    foreach ($domains as $domain => [$archiver, $days]) {
        $deleted = 0;
        try {
            do {
                $result = $archiver->deleteWithoutArchiving(olderThanDays: $days);
                $deleted += $result->events;
            } while ($result->events > 0 && $result->hasMore);
        } catch (EventLoggingExceptionInterface $e) {
            // The other domains continue.
            fwrite(STDERR, "Deleting old {$domain} events failed: " . example_failure($e) . "\n");
            $succeeded = false;
        }
        echo "Deleted {$deleted} {$domain} events older than {$days} days.\n";
    }

    return $succeeded;
}

// Without an argument, the script does the job that deletes nothing.
$job = $argv[1] ?? 'audit';
if (! in_array($job, ['audit', 'old-events'], true)) {
    fwrite(STDERR, "Use one of these jobs: audit, old-events.\n");
    exit(2);
}

try {
    $pdo = example_pdo();
    $succeeded = $job === 'audit' ? example_copy_audit_events($pdo, example_clock()) : example_delete_old_events($pdo, example_clock());
} catch (Throwable $e) {
    // PHP itself can write this to a place that cron does not send you.
    fwrite(STDERR, "The job {$job} failed: " . example_failure($e) . "\n");
    $succeeded = false;
}
exit($succeeded ? 0 : 1);
