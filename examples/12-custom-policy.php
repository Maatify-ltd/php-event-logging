<?php

declare(strict_types=1);

require_once __DIR__ . '/00-bootstrap.php';

use Maatify\EventLogging\SecuritySignals\Criteria\SecuritySignalsAdminQueryRequestDTO;
use Maatify\EventLogging\SecuritySignals\Enum\SecuritySignalActorTypeEnum;
use Maatify\EventLogging\SecuritySignals\Enum\SecuritySignalSeverityEnum;
use Maatify\EventLogging\SecuritySignals\Factory\SecuritySignalsFactory;
use Maatify\EventLogging\SecuritySignals\Service\SecuritySignalsDefaultPolicy;

/**
 * 12 - Custom Policy
 *
 * Change one rule of a domain, and keep its other default rules.
 */

/** Policy of an application that calls its users customers. */
final class ExampleSecuritySignalsPolicy extends SecuritySignalsDefaultPolicy
{
    /** Stores `customer` as `USER`, so that reports count both as one type. */
    public function normalizeActorType(string|SecuritySignalActorTypeEnum $actorType): string
    {
        $default = parent::normalizeActorType($actorType);

        return $default === 'CUSTOMER' ? SecuritySignalActorTypeEnum::USER->value : $default;
    }
}

$pdo = example_pdo();
$logger = example_logger();
$signals = SecuritySignalsFactory::create($pdo, example_clock(), $logger, new ExampleSecuritySignalsPolicy());

$signals->record(
    signalType: 'session.invalid',
    severity: SecuritySignalSeverityEnum::WARNING,
    actorType: 'customer',
    actorId: 700,
);
example_require_no_reports($logger);

$page = SecuritySignalsFactory::createReader($pdo)->paginate(new SecuritySignalsAdminQueryRequestDTO(signalType: 'session.invalid'));
foreach ($page->items as $event) {
    echo "The signal of a customer was stored for the actor type {$event->actorType}.\n";
}
