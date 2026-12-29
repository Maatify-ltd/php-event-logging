<?php

declare(strict_types=1);

require_once __DIR__ . '/00-bootstrap.php';

use Maatify\EventLogging\BehaviorTrace\Command\RecordBehaviorTraceCommand;
use Maatify\EventLogging\BehaviorTrace\Enum\BehaviorTraceActorTypeEnum;
use Maatify\EventLogging\Factory\EventLoggingProviderFactory;

/**
 * 06 - Behavior Trace Record
 *
 * Record who created, updated or deleted something in daily operations.
 */

$logger = example_logger();
$provider = EventLoggingProviderFactory::createDefault(example_pdo(), example_clock(), $logger);
$behaviorTrace = $provider->behaviorTrace();

$command = new RecordBehaviorTraceCommand(
    action: 'customer.update',
    actorType: BehaviorTraceActorTypeEnum::USER,
    actorId: 42,
    entityType: 'customer',
    entityId: '0195f3b2-7c1e-7a40-8f00-1234567890ab', // An ID can be an integer or text.
    metadata: ['changed' => ['phone']],
);

$behaviorTrace->recordCommand($command);

example_require_no_reports($logger);
echo "Recorded behavior trace event.\n";
