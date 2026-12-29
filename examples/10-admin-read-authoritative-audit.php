<?php

declare(strict_types=1);

require_once __DIR__ . '/00-bootstrap.php';

use Maatify\EventLogging\AuthoritativeAudit\Criteria\AuthoritativeAuditAdminQueryRequestDTO;
use Maatify\EventLogging\AuthoritativeAudit\Factory\AuthoritativeAuditFactory;

/**
 * 10 - Read a Page of the AuthoritativeAudit Log
 *
 * Read one page of authoritative audit events. The reader reads the log table and never the outbox, so it finds
 * an event only after the outbox worker of example 16 has copied it.
 */

// A host that reads one domain can build only its reader.
$auditLog = AuthoritativeAuditFactory::createReader(example_pdo());
$request = new AuthoritativeAuditAdminQueryRequestDTO(
    actorType: 'admin',
    actorId: 1,
    action: 'role.assign',
    page: 1,
    perPage: 20,
    sortBy: 'occurred_at',
    sortDirection: 'DESC',
);

$page = $auditLog->paginate($request);
echo 'Found ' . count($page->items) . " events (page {$page->page} of {$page->totalPages}, {$page->filtered} of {$page->total} events match).\n";
if ($page->filtered === 0) {
    echo "Run example 03 to record an event, and then example 16 to copy it to the log.\n";
}
foreach ($page->items as $event) {
    echo "- {$event->action} at {$event->occurredAt->format(DATE_ATOM)}\n";
}
