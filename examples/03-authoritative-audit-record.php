<?php

declare(strict_types=1);

require_once __DIR__ . '/00-bootstrap.php';

use Maatify\EventLogging\AuthoritativeAudit\Command\RecordAuthoritativeAuditCommand;
use Maatify\EventLogging\AuthoritativeAudit\Enum\AuthoritativeAuditRiskLevelEnum;
use Maatify\EventLogging\Factory\EventLoggingProviderFactory;

/**
 * 03 - Authoritative Audit Record
 *
 * Record a change of permissions. Record it in the same transaction as the change, on the same connection, so that both are
 * stored or neither is. This domain throws when it cannot store the event.
 */

$pdo = example_pdo();
// AuthoritativeAudit never uses a logger. Pass one for the other domains, as example 04 does.
$provider = EventLoggingProviderFactory::createDefault($pdo, example_clock());
$authoritativeAudit = $provider->authoritativeAudit();

$command = new RecordAuthoritativeAuditCommand(
    action: 'role.assign',
    riskLevel: AuthoritativeAuditRiskLevelEnum::HIGH,
    actorType: 'admin',
    actorId: 1,
    targetType: 'user',
    targetId: 123,
    payload: ['role' => 'editor'],
    correlationId: 'abc-123',
);

$pdo->beginTransaction();

try {
    // ... the host changes the role here ...
    $authoritativeAudit->recordCommand($command);
    $pdo->commit();
    echo "Recorded the change of the role.\n";
} catch (Throwable $e) {
    // The event was not stored, so the change must not be stored either.
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    // The message can contain data of the event, so report only the class.
    fwrite(STDERR, "The role was not changed: " . $e::class . "\n");
    exit(1);
}
