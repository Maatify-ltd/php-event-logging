<?php

declare(strict_types=1);

require_once __DIR__ . '/00-bootstrap.php';

use Maatify\EventLogging\AuditTrail\Criteria\AuditTrailAdminQueryRequestDTO;
use Maatify\EventLogging\AuditTrail\Criteria\AuditTrailQueryDTO;
use Maatify\EventLogging\AuditTrail\Enum\AuditTrailActorTypeEnum;
use Maatify\EventLogging\AuditTrail\Exception\AuditTrailAdminQueryInvalidArgumentException;
use Maatify\EventLogging\AuditTrail\Factory\AuditTrailFactory;
use Maatify\EventLogging\Facade\EventLoggingProvider;
use Maatify\EventLogging\Factory\EventLoggingProviderFactory;

/**
 * 24 - CSV Export
 *
 * Write the events of one customer to a CSV file, however many there are.
 *
 * To use it, copy the `use` lines and the function up to the line "Sample export". In a file with a namespace, also import
 * PDO and InvalidArgumentException. Check first that the administrator may export these events. Then answer the request like
 * this, or as your framework does it. The download starts only when the file is complete, so a failure is never part of it:
 *
 *     $file = fopen('php://temp', 'w+');
 *     try {
 *         example_export_customer_events($pdo, $provider, $adminId, $customerId, $file);
 *     } catch (InvalidArgumentException | AuditTrailAdminQueryInvalidArgumentException) {
 *         http_response_code(422);
 *         exit('Choose a customer.');
 *     }
 *     header('Content-Type: text/csv; charset=utf-8');
 *     header('Content-Disposition: attachment; filename="events.csv"');
 *     rewind($file);
 *     fpassthru($file);
 */

/**
 * Writes the events of a customer, newest first, and records who exported them.
 *
 * @param resource $file Open file that receives the lines.
 * @throws InvalidArgumentException When the customer ID is blank.
 * @throws AuditTrailAdminQueryInvalidArgumentException When the customer ID is not valid, such as one that is too long.
 */
function example_export_customer_events(PDO $pdo, EventLoggingProvider $logging, int $adminId, string $customerId, $file): void
{
    // The request of a page checks and trims the value. A blank ID would export the events of all customers.
    $request = new AuditTrailAdminQueryRequestDTO(entityType: 'customer', entityId: $customerId);
    if ($request->entityId === null) {
        throw new InvalidArgumentException('Choose a customer.');
    }

    $logging->auditTrail()->record(
        eventKey: 'customer_events.export',
        actorType: AuditTrailActorTypeEnum::ADMIN,
        actorId: $adminId,
        entityType: 'customer',
        entityId: $request->entityId,
    );

    // Events that you moved to an archive are missing, unless you add `includeArchive: true`, as example 18 does.
    $events = AuditTrailFactory::createReader($pdo);
    // A spreadsheet can run a cell that starts with one of these characters as a formula.
    $cell = static fn(?string $text): string => preg_match('/\A[=+\-@\t\r\n]/', (string) $text) === 1 ? "'$text" : (string) $text;

    // One transaction, so that events which are stored in the meantime do not change the export.
    $pdo->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
    $pdo->beginTransaction();

    try {
        fputcsv($file, ['time', 'event', 'actor type', 'actor'], escape: '');
        $last = null;
        do {
            $batch = $events->find(new AuditTrailQueryDTO(
                entityType: $request->entityType,
                entityId: $request->entityId,
                cursorOccurredAt: $last?->occurredAt,
                cursorId: $last?->id,
                limit: 500,
            ));
            foreach ($batch as $event) {
                fputcsv($file, array_map($cell, [
                    $event->occurredAt->format(DATE_ATOM), $event->eventKey, $event->actorType, $event->actorId,
                ]), escape: '');
                $last = $event;
            }
        } while (count($batch) === 500);
    } finally {
        $pdo->rollBack(); // Nothing was changed
    }
}

// Sample export. The rest of this file only shows the lines of the file, so do not copy it.

$pdo = example_pdo();
$logger = example_logger();
$provider = EventLoggingProviderFactory::createDefault($pdo, example_clock(), $logger);
$file = fopen('php://output', 'w');
if ($file === false) {
    throw new RuntimeException('Cannot open the output.');
}

example_export_customer_events($pdo, $provider, adminId: 12, customerId: '123', file: $file);
example_require_no_reports($logger);
echo "The export is complete.\n";
