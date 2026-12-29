<?php

declare(strict_types=1);

require_once __DIR__ . '/00-bootstrap.php';

use Maatify\EventLogging\DiagnosticsTelemetry\Command\RecordDiagnosticsTelemetryCommand;
use Maatify\EventLogging\DiagnosticsTelemetry\Enum\DiagnosticsTelemetryActorTypeEnum;
use Maatify\EventLogging\DiagnosticsTelemetry\Enum\DiagnosticsTelemetrySeverityEnum;
use Maatify\EventLogging\Factory\EventLoggingProviderFactory;

/**
 * 07 - Diagnostics Telemetry Record
 *
 * Record that something technical happened, such as an error or a slow query.
 */

$logger = example_logger();
$provider = EventLoggingProviderFactory::createDefault(example_pdo(), example_clock(), $logger);
$diagnosticsTelemetry = $provider->diagnosticsTelemetry();

$command = new RecordDiagnosticsTelemetryCommand(
    eventKey: 'db.slow_query',
    severity: DiagnosticsTelemetrySeverityEnum::WARNING,
    actorType: DiagnosticsTelemetryActorTypeEnum::SYSTEM,
    metadata: ['query' => 'monthly_report'], // A name, not the SQL with its values
    durationMs: 4200,
);

$diagnosticsTelemetry->recordCommand($command);

example_require_no_reports($logger);
echo "Recorded diagnostics telemetry event.\n";
