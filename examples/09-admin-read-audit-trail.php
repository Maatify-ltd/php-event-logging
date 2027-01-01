<?php

declare(strict_types=1);

require_once __DIR__ . '/00-bootstrap.php';

use Maatify\EventLogging\AuditTrail\Criteria\AuditTrailAdminQueryRequestDTO;
use Maatify\EventLogging\Factory\EventLoggingProviderFactory;

/**
 * 09 - Read a Page of the AuditTrail
 *
 * Read one page of events with filters and totals, as an administrative screen needs it, and search them.
 * This is the normal way to read. Example 11 shows the cursor reads for large amounts of events.
 */

// The reading provider needs only a connection. It has one reader for each domain.
$events = EventLoggingProviderFactory::createReader(example_pdo());
$request = new AuditTrailAdminQueryRequestDTO(
    actorType: 'user',
    actorId: 42,
    page: 1,
    perPage: 20,
    sortBy: 'occurred_at',
    sortDirection: 'DESC',
);

// Unlike the recorder, a reader throws when the database fails.
$page = $events->auditTrail()->paginate($request);
echo 'Found ' . count($page->items) . " events (page {$page->page} of {$page->totalPages}, {$page->filtered} of {$page->total} events match).\n";
if ($page->filtered === 0) {
    echo "Run example 04 to record some.\n";
}
foreach ($page->items as $event) {
    echo "- {$event->eventKey} at {$event->occurredAt->format(DATE_ATOM)}\n";
}

// A search box: `search` finds a part of any field, and `contains` a part of chosen fields. Both work with a range of dates.
$found = $events->auditTrail()->paginate(new AuditTrailAdminQueryRequestDTO(
    search: 'export',
    contains: ['eventKey' => 'customer.'],
    after: new DateTimeImmutable('-7 days'),
));
echo "The search for \"export\" in customer events of the last 7 days finds {$found->filtered} events.\n";
