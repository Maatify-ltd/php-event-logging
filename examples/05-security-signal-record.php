<?php

declare(strict_types=1);

require_once __DIR__ . '/00-bootstrap.php';

use Maatify\EventLogging\Factory\EventLoggingProviderFactory;
use Maatify\EventLogging\SecuritySignals\Command\RecordSecuritySignalCommand;
use Maatify\EventLogging\SecuritySignals\Enum\SecuritySignalActorTypeEnum;
use Maatify\EventLogging\SecuritySignals\Enum\SecuritySignalSeverityEnum;

/**
 * 05 - Security Signal Record
 *
 * Record activity that was suspicious or denied. Never put a secret in the metadata: the package recognizes one only by the
 * name of its key, not in a text.
 */

$logger = example_logger();
$provider = EventLoggingProviderFactory::createDefault(example_pdo(), example_clock(), $logger);
$securitySignals = $provider->securitySignals();

$command = new RecordSecuritySignalCommand(
    signalType: 'permission.denied',
    severity: SecuritySignalSeverityEnum::WARNING,
    actorType: SecuritySignalActorTypeEnum::USER,
    actorId: 42,
    metadata: ['permission' => 'customers.export'],
);

$securitySignals->recordCommand($command);

example_require_no_reports($logger);
echo "Recorded security signal event.\n";
