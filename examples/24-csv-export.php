<?php

declare(strict_types=1);

require_once __DIR__ . '/00-bootstrap.php';

use Maatify\EventLogging\AuditTrail\Criteria\AuditTrailAdminQueryRequestDTO;
use Maatify\EventLogging\AuditTrail\Criteria\AuditTrailQueryDTO;
use Maatify\EventLogging\AuditTrail\Enum\AuditTrailActorTypeEnum;
use Maatify\EventLogging\Factory\EventLoggingProviderFactory;

/**
 * 24 - CSV Export
 *
 * Write all events of one customer to a CSV file, however many there are. Check first that the administrator may export
 * them.
 */

$customerId = '123'; // From the request
$adminId = 12; // The administrator who is logged in

$pdo = example_pdo();
$logger = example_logger();

// The request of a page checks and trims the value. A blank ID would export the events of all customers.
$request = new AuditTrailAdminQueryRequestDTO(entityType: 'customer', entityId: $customerId);
if ($request->entityId === null) {
    fwrite(STDERR, "Choose a customer.\n");
    exit(1);
}

// An export is an access to data, so record it as well.
EventLoggingProviderFactory::createDefault($pdo, example_clock(), $logger)->auditTrail()->record(
    eventKey: 'customer_events.export',
    actorType: AuditTrailActorTypeEnum::ADMIN,
    actorId: $adminId,
    entityType: 'customer',
    entityId: $request->entityId,
);
example_require_no_reports($logger);

// A spreadsheet can run a cell that starts with one of these characters as a formula.
$cell = static fn(?string $text): string => preg_match('/\A[=+\-@\t\r\n]/', (string) $text) === 1 ? "'$text" : (string) $text;

$file = fopen('php://temp', 'w+'); // In your application: php://output, after the headers of the download
if ($file === false) {
    throw new RuntimeException('Cannot write the file.');
}
fputcsv($file, ['time', 'event', 'actor type', 'actor'], escape: '');

// One transaction, so that events which are stored in the meantime do not change the export.
$events = EventLoggingProviderFactory::createReader($pdo)->auditTrail();
$pdo->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
$pdo->beginTransaction();

try {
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

echo "The export is complete.\n" . stream_get_contents($file, offset: 0);
