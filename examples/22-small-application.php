<?php

declare(strict_types=1);

require_once __DIR__ . '/00-bootstrap.php';

use Maatify\EventLogging\AuditTrail\Criteria\AuditTrailAdminQueryRequestDTO;
use Maatify\EventLogging\AuditTrail\Enum\AuditTrailActorTypeEnum;
use Maatify\EventLogging\AuthoritativeAudit\Criteria\AuthoritativeAuditAdminQueryRequestDTO;
use Maatify\EventLogging\AuthoritativeAudit\Enum\AuthoritativeAuditRiskLevelEnum;
use Maatify\EventLogging\AuthoritativeAudit\Factory\AuthoritativeAuditFactory;
use Maatify\EventLogging\Common\RequestContext;
use Maatify\EventLogging\Facade\EventLoggingProvider;
use Maatify\EventLogging\Factory\EventLoggingProviderFactory;
use Maatify\EventLogging\SecuritySignals\Criteria\SecuritySignalsAdminQueryRequestDTO;
use Maatify\EventLogging\SecuritySignals\Enum\SecuritySignalActorTypeEnum;
use Maatify\EventLogging\SecuritySignals\Enum\SecuritySignalSeverityEnum;

/**
 * 22 - Small Application
 *
 * Follow three requests of one application: a login that fails, an administrator who looks at a customer, and an
 * administrator who changes a role. Each function stands for one of your controllers, and shows which domain fits.
 */

/** Suspicious activity belongs to SecuritySignals. The login itself continues, even when the event cannot be stored. */
function example_login_failed(EventLoggingProvider $logging): void
{
    // Nobody is logged in yet, so there is no actor ID. Never record the password.
    $logging->securitySignals()->record(
        signalType: 'login.failed',
        severity: SecuritySignalSeverityEnum::WARNING,
        actorType: SecuritySignalActorTypeEnum::ANONYMOUS,
        metadata: ['reason' => 'wrong_credentials'],
    );
}

/** Who looked at which data belongs to AuditTrail. */
function example_show_customer(EventLoggingProvider $logging, int $adminId, int $customerId): void
{
    $logging->auditTrail()->record(
        eventKey: 'customer.view',
        actorType: AuditTrailActorTypeEnum::ADMIN,
        actorId: $adminId,
        entityType: 'customer',
        entityId: $customerId,
    );
    // ... show the customer ...
}

/** A change of permissions belongs to AuthoritativeAudit. It is stored together with its event, or not at all. */
function example_change_role(PDO $pdo, EventLoggingProvider $logging, int $adminId, int $userId, string $role, string $correlationId): void
{
    $pdo->beginTransaction();

    try {
        // ... change the role in your own table, on the same $pdo ...
        $logging->authoritativeAudit()->record(
            action: 'role.assign',
            riskLevel: AuthoritativeAuditRiskLevelEnum::HIGH,
            actorType: 'admin',
            actorId: $adminId,
            targetType: 'user',
            targetId: $userId,
            payload: ['role' => $role],
            correlationId: $correlationId,
        );
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        throw $e;
    }
}

// Once, when your application starts.
$pdo = example_pdo();
$clock = example_clock();
$logger = example_logger(); // Use the PSR-3 logger of your application, or you cannot notice lost events
$provider = EventLoggingProviderFactory::createDefault($pdo, $clock, $logger);

// Once for each request, with its own data. This script plays three requests.
foreach (['login', 'customer', 'role'] as $route) {
    $correlationId = bin2hex(random_bytes(16));
    $logging = $provider->withRequestContext(new RequestContext(
        correlationId: $correlationId,
        routeName: $route,
        ipAddress: '203.0.113.10',
    ));

    match ($route) {
        'login' => example_login_failed($logging),
        'customer' => example_show_customer($logging, adminId: 12, customerId: 700),
        'role' => example_change_role($pdo, $logging, adminId: 12, userId: 34, role: 'editor', correlationId: $correlationId),
    };
}
example_require_no_reports($logger);

// In your application, cron does this every minute. Without it, the change of the role cannot be read.
AuthoritativeAuditFactory::createOutboxWorker($pdo, $clock)->run();

// The screens of your administrators. Check who may read before you call a reader.
$events = EventLoggingProviderFactory::createReader($pdo);

// A filter takes text, so pass the value of an enum.
$signals = $events->securitySignals()->paginate(new SecuritySignalsAdminQueryRequestDTO(
    signalType: 'login.failed',
    severity: SecuritySignalSeverityEnum::WARNING->value,
));
foreach ($signals->items as $event) {
    echo "Security: {$event->signalType} from {$event->ipAddress} ({$event->severity})\n";
}
$views = $events->auditTrail()->paginate(new AuditTrailAdminQueryRequestDTO(entityType: 'customer', entityId: 700));
foreach ($views->items as $event) {
    echo "Access: {$event->actorType} {$event->actorId} did {$event->eventKey} on {$event->entityType} {$event->entityId}\n";
}
$changes = $events->authoritativeAudit()->paginate(new AuthoritativeAuditAdminQueryRequestDTO(targetType: 'user', targetId: 34));
foreach ($changes->items as $event) {
    echo "Change: {$event->actorType} {$event->actorId} did {$event->action} on {$event->targetType} {$event->targetId} ({$event->riskLevel})\n";
}
