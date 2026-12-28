<?php

declare(strict_types=1);

/**
 * One of several cron processes of a host that run at the same time. verify.php starts them.
 *
 * It connects, says that it is ready, waits for a line of input, and then prints what it did as JSON.
 */

require __DIR__ . '/consumer.php';

use Maatify\EventLogging\AuditTrail\Factory\AuditTrailFactory;
use Maatify\EventLogging\AuthoritativeAudit\Factory\AuthoritativeAuditFactory;
use Maatify\EventLogging\DeliveryOperations\Factory\DeliveryOperationsFactory;
use Maatify\SharedCommon\Infrastructure\SystemClock;

$pdo = harnessPdo();
$clock = new SystemClock(new DateTimeZone('UTC'));
$outbox = AuthoritativeAuditFactory::createOutboxWorker($pdo, $clock);
$retries = DeliveryOperationsFactory::createRetries($pdo, $clock);
$archiver = AuditTrailFactory::createArchiver($pdo, $clock);

echo "ready\n";
fgets(STDIN);

$copied = $outbox->run();
$claimed = [];
foreach ($retries->claimDue(1000) as $delivery) {
    $claimed[] = $delivery->deliveryId . ' ' . $delivery->attemptNo;
}
$archived = $archiver->archive(30);

echo json_encode([
    'copied' => $copied->copied,
    'failed' => $copied->failed,
    'claimed' => $claimed,
    'archived' => $archived->events,
], JSON_THROW_ON_ERROR), "\n";
