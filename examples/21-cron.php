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
 * Make audit events readable every minute, and delete old events every night. To use it, copy this file, replace
 * 00-bootstrap.php, example_pdo() and example_clock() with your own, choose the days below, and add these lines to your
 * crontab. Cron sends you what the script writes to the error output, if your server can send mail:
 *
 *     * * * * * php /path/to/21-cron.php audit > /dev/null
 *     30 3 * * * php /path/to/21-cron.php old-events > /dev/null
 *
 * Retries of failed deliveries need your own code that sends them, so example 19 shows that job.
 */

/** Returns whether all audit events are copied in time. */
function example_copy_audit_events(PDO $pdo, ClockInterface $clock): bool
{
    $result = AuthoritativeAuditFactory::createOutboxWorker($pdo, $clock)->run();
    echo "Copied {$result->copied} audit events, {$result->failed} failed, {$result->status->pending} still wait.\n";

    if ($result->status->setAside > 0 || ($result->status->oldestPendingSeconds ?? 0) > 300) {
        fwrite(STDERR, "Authoritative audit events are not being copied.\n");

        return false;
    }

    return true;
}

/**
 * Deletes old events permanently. Returns whether every domain succeeded.
 *
 * You decide about the days, and your legal duties apply. Remove a line to keep all events of its domain. Example 18
 * shows how to move events to an archive instead. Authoritative audit events are never deleted.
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
            // The other domains continue. The message can contain details of the database, so this shows only the class.
            fwrite(STDERR, "Deleting old {$domain} events failed: " . $e::class . "\n");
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

$pdo = example_pdo();
$succeeded = $job === 'audit' ? example_copy_audit_events($pdo, example_clock()) : example_delete_old_events($pdo, example_clock());
exit($succeeded ? 0 : 1);
