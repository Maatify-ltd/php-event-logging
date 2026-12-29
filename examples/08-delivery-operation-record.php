<?php

declare(strict_types=1);

require_once __DIR__ . '/00-bootstrap.php';

use Maatify\EventLogging\DeliveryOperations\Command\RecordDeliveryOperationCommand;
use Maatify\EventLogging\DeliveryOperations\Enum\DeliveryChannelEnum;
use Maatify\EventLogging\DeliveryOperations\Enum\DeliveryOperationTypeEnum;
use Maatify\EventLogging\DeliveryOperations\Enum\DeliveryStatusEnum;
use Maatify\EventLogging\Factory\EventLoggingProviderFactory;

/**
 * 08 - Delivery Operation Record
 *
 * Record which state a notification, a job or a webhook reached. Example 19 also tries a failed delivery again.
 */

$logger = example_logger();
$provider = EventLoggingProviderFactory::createDefault(example_pdo(), example_clock(), $logger);
$deliveryOperations = $provider->deliveryOperations();

$command = new RecordDeliveryOperationCommand(
    channel: DeliveryChannelEnum::EMAIL,
    operationType: DeliveryOperationTypeEnum::NOTIFICATION,
    status: DeliveryStatusEnum::QUEUED,
    attemptNo: 0,
    actorType: 'system',
    targetType: 'user',
    targetId: 42,
);

$deliveryOperations->recordCommand($command);

example_require_no_reports($logger);
echo "Recorded delivery operation event.\n";
