<?php

declare(strict_types=1);

require_once __DIR__ . '/00-bootstrap.php';

use Maatify\EventLogging\AuditTrail\Enum\AuditTrailActorTypeEnum;
use Maatify\EventLogging\AuditTrail\Repository\Mysql\AuditTrailWriterMysqlRepository;
use Maatify\EventLogging\AuditTrail\Service\AuditTrailRecorder;

/**
 * 13 - PSR Fallback Logger
 *
 * See what your PSR-3 logger receives when an event cannot be stored. Every domain except AuthoritativeAudit continues
 * without the event, so without a logger you would not notice.
 */

/** A connection that always fails. */
final class ExampleFailingPdo extends PDO
{
    public function __construct() {}

    /** @param array<mixed> $options */
    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        throw new PDOException('The database does not answer.');
    }
}

$recorder = new AuditTrailRecorder(
    writer: new AuditTrailWriterMysqlRepository(new ExampleFailingPdo()),
    clock: example_clock(),
    fallbackLogger: example_logger(),
);

// This does not throw. The logger receives the class and the code of the failure, but not its message.
$recorder->record(
    eventKey: 'customer.view',
    actorType: AuditTrailActorTypeEnum::USER,
    actorId: 1,
    entityType: 'customer',
    entityId: 1,
);

echo "The request continues, although the event was not stored.\n";
