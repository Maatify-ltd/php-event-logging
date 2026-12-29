<?php

declare(strict_types=1);

require_once __DIR__ . '/00-bootstrap.php';

use Maatify\EventLogging\AuthoritativeAudit\Enum\AuthoritativeAuditRiskLevelEnum;
use Maatify\EventLogging\AuthoritativeAudit\Exception\AuthoritativeAuditInvalidArgumentException;
use Maatify\EventLogging\BehaviorTrace\Criteria\BehaviorTraceAdminQueryRequestDTO;
use Maatify\EventLogging\BehaviorTrace\Enum\BehaviorTraceActorTypeEnum;
use Maatify\EventLogging\Factory\EventLoggingProviderFactory;

/**
 * 23 - Extra Secret Keys
 *
 * Add the names of your own secrets to those that the package recognizes. You set them once, for all six domains.
 */

$pdo = example_pdo();
$logger = example_logger();
$provider = EventLoggingProviderFactory::createDefault(
    $pdo,
    example_clock(),
    $logger,
    extraSecretKeys: ['national_id', 'iban'],
);

// Five domains store the event without the value. `customerIban` contains `iban`, so it counts too.
$provider->behaviorTrace()->record(
    action: 'customer.update',
    actorType: BehaviorTraceActorTypeEnum::ADMIN,
    actorId: 12,
    entityType: 'customer',
    entityId: 'example-23',
    metadata: [
        'national_id' => '29001011234567',
        'bank' => ['country' => 'EG', 'customerIban' => 'EG380019000500000000263180002'],
        'iban_verified' => true, // A flag is no secret
    ],
);
example_require_no_reports($logger);

$page = EventLoggingProviderFactory::createReader($pdo)->behaviorTrace()->paginate(
    new BehaviorTraceAdminQueryRequestDTO(entityType: 'customer', entityId: 'example-23'),
);
echo 'Stored: ' . json_encode($page->items[0]->metadata['bank'] ?? null) . "\n";

// AuthoritativeAudit rejects the event, because it never changes a payload. The message contains no value.
try {
    $provider->authoritativeAudit()->record(
        action: 'customer.bank.change',
        riskLevel: AuthoritativeAuditRiskLevelEnum::HIGH,
        actorType: 'admin',
        actorId: 12,
        targetType: 'customer',
        targetId: 'example-23',
        payload: ['iban' => 'EG380019000500000000263180002'],
        correlationId: bin2hex(random_bytes(16)),
    );
} catch (AuthoritativeAuditInvalidArgumentException $e) {
    echo "Rejected: {$e->getMessage()}\n";
}
