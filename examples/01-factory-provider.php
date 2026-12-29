<?php

declare(strict_types=1);

require_once __DIR__ . '/00-bootstrap.php';

use Maatify\EventLogging\BehaviorTrace\Enum\BehaviorTraceActorTypeEnum;
use Maatify\EventLogging\Factory\EventLoggingProviderFactory;

/**
 * 01 - Create the Recorders
 *
 * The provider has the recorders of all six domains. Create it once, when your application starts.
 */

$logger = example_logger();
$provider = EventLoggingProviderFactory::createDefault(example_pdo(), example_clock(), $logger);

$provider->behaviorTrace()->record(
    action: 'customer.create',
    actorType: BehaviorTraceActorTypeEnum::ADMIN,
    actorId: 12,
    entityType: 'customer',
    entityId: 123,
);

example_require_no_reports($logger);
echo "Recorded one event through the provider.\n";
