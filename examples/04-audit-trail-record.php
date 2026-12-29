<?php

declare(strict_types=1);

require_once __DIR__ . '/00-bootstrap.php';

use Maatify\EventLogging\AuditTrail\Command\RecordAuditTrailCommand;
use Maatify\EventLogging\AuditTrail\Enum\AuditTrailActorTypeEnum;
use Maatify\EventLogging\Common\UrlSanitizer;
use Maatify\EventLogging\Factory\EventLoggingProviderFactory;

/**
 * 04 - Audit Trail Record
 *
 * Record who viewed or exported which data, with record() or with a command object, and remove secrets from a URL in the
 * metadata.
 */

$logger = example_logger();
$provider = EventLoggingProviderFactory::createDefault(example_pdo(), example_clock(), $logger);
$auditTrail = $provider->auditTrail();

$auditTrail->record(
    eventKey: 'customer.view',
    actorType: AuditTrailActorTypeEnum::USER,
    actorId: 42,
    entityType: 'customer',
    entityId: 123,
);

// A command holds the same data as an object. Creating an invalid command throws, but record() does not.
$command = new RecordAuditTrailCommand(
    eventKey: 'customer.export',
    actorType: AuditTrailActorTypeEnum::USER,
    actorId: 42,
    entityType: 'customer',
    entityId: 123,
    // Only `/reports/token/[redacted]` is left of this URL.
    metadata: ['format' => 'csv', 'source' => UrlSanitizer::sanitizePath('https://example.com/reports/token/abc?email=a@example.com')],
);
$auditTrail->recordCommand($command);

example_require_no_reports($logger);
echo "Recorded audit trail events.\n";
