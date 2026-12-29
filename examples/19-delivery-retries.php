<?php

declare(strict_types=1);

require_once __DIR__ . '/00-bootstrap.php';

use Maatify\EventLogging\DeliveryOperations\Enum\DeliveryChannelEnum;
use Maatify\EventLogging\DeliveryOperations\Enum\DeliveryOperationTypeEnum;
use Maatify\EventLogging\DeliveryOperations\Enum\DeliveryStatusEnum;
use Maatify\EventLogging\DeliveryOperations\Factory\DeliveryOperationsFactory;

/**
 * 19 - Delivery Retries
 *
 * Send a message, and try again later when that fails. A host runs the second part regularly, such as every minute from
 * cron.
 */

$pdo = example_pdo();
$clock = example_clock();
$logger = example_logger();
$recorder = DeliveryOperationsFactory::create($pdo, $clock, $logger);
$retries = DeliveryOperationsFactory::createRetries($pdo, $clock);

// Your own code, which returns null or the code of the error. This mail server is never available.
$send = static fn(string $orderId): ?string => $orderId === '' ? null : 'SMTP_TIMEOUT';

// Part 1: Where the message is needed. Attempt 0 means that nothing was sent yet, and the time says that it is due now.
// Your application does this once for each message. The next runs of this example store it again, but the delivery goes on
// from its last attempt.
$recorder->record(
    channel: DeliveryChannelEnum::EMAIL,
    operationType: DeliveryOperationTypeEnum::NOTIFICATION,
    status: DeliveryStatusEnum::RETRYING,
    attemptNo: 0,
    targetType: 'order',
    targetId: 1001,
    metadata: ['template' => 'order_confirmation'],
    correlationId: 'checkout-1001',
    deliveryId: 'order-1001-confirmation',
    scheduledAt: $clock->now(),
);
example_require_no_reports($logger);

// Part 2: The job. Each delivery is claimed before the loop gets it, so no other job gets the same one while the claim
// lasts, 10 minutes by default. Sending and recording must take less time than that.
$attempts = 0;
foreach ($retries->claimDue() as $delivery) {
    $attempts++;
    $error = $send((string) $delivery->targetId);
    $next = $error === null ? null : $retries->afterFailure($delivery->attemptNo);

    // The next attempt gets its details from this event, so record those that you need again.
    $recorder->record(
        channel: $delivery->channel,
        operationType: $delivery->operationType,
        status: $next->status ?? DeliveryStatusEnum::SENT,
        attemptNo: $delivery->attemptNo,
        targetType: $delivery->targetType,
        targetId: $delivery->targetId,
        metadata: $delivery->metadata,
        correlationId: $delivery->correlationId,
        deliveryId: $delivery->deliveryId,
        scheduledAt: $next?->scheduledAt,
        errorCode: $error,
    );
    example_require_no_reports($logger);
    echo "Attempt {$delivery->attemptNo} of {$delivery->deliveryId}: " . ($next->status ?? DeliveryStatusEnum::SENT)->value . "\n";
}

if ($attempts === 0) {
    echo "No delivery is due now. The waits between the attempts are 1, 5, 15 and 60 minutes.\n";
}
echo count($retries->failedPermanently()) . " deliveries failed permanently.\n";
