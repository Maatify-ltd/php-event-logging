<?php

declare(strict_types=1);

require_once __DIR__ . '/00-bootstrap.php';

use Maatify\EventLogging\AuditTrail\Criteria\AuditTrailAdminQueryRequestDTO;
use Maatify\EventLogging\AuditTrail\DTO\AuditTrailViewDTO;
use Maatify\EventLogging\AuditTrail\Exception\AuditTrailAdminQueryInvalidArgumentException;
use Maatify\EventLogging\AuditTrail\Service\AuditTrailReader;
use Maatify\EventLogging\Common\Enum\TrendIntervalEnum;
use Maatify\EventLogging\Exception\EventLoggingExceptionInterface;
use Maatify\EventLogging\Factory\EventLoggingProviderFactory;

/**
 * 20 - Admin Endpoint
 *
 * Answer the requests of an administrative screen: check the permission, read the query string, and return a page of
 * events or a report. The permissions, the routes and the status codes belong to the host.
 *
 * To use it, copy the `use` lines, the classes and the functions up to the line "Sample requests". Your application has
 * its own autoloader and connection, so it does not need 00-bootstrap.php. In a file with a namespace, also import the
 * classes of PHP that the code uses, such as DateTimeZone. Then answer a request like this, or as your framework does it:
 *
 *     $admin = ExampleAdmin::forAllEvents(new DateTimeZone('Europe/Rome')); // From your own user and permissions
 *     $events = EventLoggingProviderFactory::createReader($pdo)->auditTrail();
 *     [$status, $data] = example_admin_endpoint('/events', $_GET, $admin, $events);
 *
 *     http_response_code($status);
 *     header('Content-Type: application/json');
 *     echo json_encode($data, JSON_THROW_ON_ERROR);
 */

/** What the host knows about the administrator who sends the request. Each kind of access has its own method. */
final readonly class ExampleAdmin
{
    private function __construct(
        public bool $mayReadEvents,
        public ?string $onlyEntityType,
        public DateTimeZone $zone,
        public bool $maySearch,
    ) {}

    public static function withoutAccess(): self
    {
        return new self(false, null, new DateTimeZone('UTC'), false);
    }

    /**
     * @param DateTimeZone $zone The zone in which this administrator reads and writes dates.
     * @param bool $maySearch Whether this administrator may search. A search also reads fields that the screen does not show.
     */
    public static function forAllEvents(DateTimeZone $zone, bool $maySearch = false): self
    {
        return new self(true, null, $zone, $maySearch);
    }

    /**
     * This administrator sees only the events of one entity type.
     *
     * @param DateTimeZone $zone The zone in which this administrator reads and writes dates.
     * @param bool $maySearch Whether this administrator may search. A search also reads fields that the screen does not show.
     * @throws LogicException When the entity type is blank.
     */
    public static function forEntityType(string $entityType, DateTimeZone $zone, bool $maySearch = false): self
    {
        // A blank filter restricts nothing, so this administrator would see all events.
        if (trim($entityType) === '') {
            throw new LogicException('The entity type must not be blank.');
        }

        return new self(true, $entityType, $zone, $maySearch);
    }
}

/** The query string is not valid. The message is safe to show, and the endpoint answers with the status 422. */
final class ExampleBadRequest extends RuntimeException {}

/**
 * Returns one value of the query string, or null when the name is missing.
 *
 * @param array<mixed> $query The query string, such as $_GET. PHP turns `?page[]=1` into an array.
 * @throws ExampleBadRequest When the value is not text.
 */
function example_text(array $query, string $name): ?string
{
    $value = $query[$name] ?? null;
    if ($value !== null && ! is_string($value)) {
        throw new ExampleBadRequest("$name must be a single value.");
    }

    return $value;
}

/**
 * Returns the value of `?contains[field]=text`, or null when the name is missing. The request object checks the fields
 * and their texts.
 *
 * @param array<mixed> $query The query string, such as $_GET.
 * @return array<mixed>|null
 * @throws ExampleBadRequest When the value is not an array.
 */
function example_terms(array $query, string $name): ?array
{
    $value = $query[$name] ?? null;
    if ($value !== null && ! is_array($value)) {
        throw new ExampleBadRequest("$name must name a field, such as {$name}[eventKey]=view.");
    }

    return $value;
}

/**
 * Reads a day such as 2026-04-30 and returns its first moment. Null or empty text gives null.
 *
 * @throws ExampleBadRequest When the text is not an existing day in this form.
 */
function example_day(?string $value, string $name, DateTimeZone $zone): ?DateTimeImmutable
{
    if ($value === null || $value === '') {
        return null;
    }
    // Without checkdate(), PHP changes 2026-02-31 to 3 March.
    if (preg_match('/\A(\d{4})-(\d{2})-(\d{2})\z/', $value, $part) !== 1 || ! checkdate((int) $part[2], (int) $part[3], (int) $part[1])) {
        throw new ExampleBadRequest("$name must be a date such as 2026-04-30.");
    }

    return example_start_of_day(new DateTimeImmutable($value, $zone));
}

/** Returns the first moment of the day of `$time`, which is not always 00:00 when summer time starts. */
function example_start_of_day(DateTimeImmutable $time): DateTimeImmutable
{
    $midnight = $time->setTime(0, 0);
    // In some zones, midnight happens twice when summer time ends, and PHP can return the second one.
    $hourBefore = $midnight->setTimestamp($midnight->getTimestamp() - 3600);

    return $hourBefore->format('Y-m-d') === $midnight->format('Y-m-d') ? $hourBefore : $midnight;
}

/** Returns the last moment of the day, which is not always 24 hours after the first one. */
function example_end_of_day(DateTimeImmutable $day): DateTimeImmutable
{
    $next = example_start_of_day($day->modify('+1 day'));

    return $next->setTimestamp($next->getTimestamp() - 1)->setMicrosecond(999999);
}

/**
 * Answers one request of the screen. It checks the permission before anything else, and never shows the reason of a failure
 * that the user cannot correct.
 *
 * @param string $path `/events` for a page of events, or `/events/report` for a report.
 * @param array<mixed> $query The query string, such as $_GET.
 * @return array{int, array<string, mixed>} The status code and the data of the JSON response.
 */
function example_admin_endpoint(string $path, array $query, ExampleAdmin $admin, AuditTrailReader $events): array
{
    // 1. The package does not know the user, so check the permission first.
    if (! $admin->mayReadEvents) {
        return [403, ['error' => 'You may not read events.']];
    }
    if (! in_array($path, ['/events', '/events/report'], true)) {
        return [404, ['error' => 'There is nothing at this path.']];
    }

    try {
        // 2. Reject a name that you do not know. A misspelled filter would otherwise show more events than expected.
        $known = ['from', 'to', 'actorType', 'actorId', 'eventKey', 'entityType', 'entityId', 'subjectType', 'subjectId',
            'requestId', 'correlationId', 'search', 'contains', 'page', 'perPage', 'direction'];
        if (array_diff(array_keys($query), $known) !== []) {
            throw new ExampleBadRequest('Use only these names: ' . implode(', ', $known) . '.');
        }

        // 3. Read the filters. The request object rejects the ones that are not valid.
        $from = example_day(example_text($query, 'from'), 'from', $admin->zone);
        $to = example_day(example_text($query, 'to'), 'to', $admin->zone);
        $request = new AuditTrailAdminQueryRequestDTO(
            actorType: example_text($query, 'actorType'),
            actorId: example_text($query, 'actorId'),
            eventKey: example_text($query, 'eventKey'),
            // 4. The host sets this filter, so the query string cannot replace it.
            entityType: $admin->onlyEntityType ?? example_text($query, 'entityType'),
            entityId: example_text($query, 'entityId'),
            subjectType: example_text($query, 'subjectType'),
            subjectId: example_text($query, 'subjectId'),
            requestId: example_text($query, 'requestId'),
            correlationId: example_text($query, 'correlationId'),
            after: $from,
            before: $to === null ? null : example_end_of_day($to),
            page: example_text($query, 'page'),
            perPage: example_text($query, 'perPage'),
            sortDirection: example_text($query, 'direction'),
            search: example_text($query, 'search'),
            contains: example_terms($query, 'contains'),
        );

        // 5. `search` and `contains` also read fields that the screen does not show, such as the metadata. Without this
        // check, a user could learn their content. Blank text is no filter, so the request object has null for it. These
        // filters use no index, so on a large table also require from and to for them, as a report does.
        if (! $admin->maySearch && ($request->search !== null || $request->contains !== null)) {
            return [403, ['error' => 'You may not search events.']];
        }

        if ($path === '/events/report') {
            // 6. A report reads every matching event, so limit the range.
            if ($from === null || $to === null || $to > $from->modify('+30 days')) {
                throw new ExampleBadRequest('A report needs from and to, and at most 31 days.');
            }

            return [200, [
                'summary' => $events->summarize($request, top: 5),
                'days' => $events->trend($request, TrendIntervalEnum::DAY, $admin->zone),
            ]];
        }

        $page = $events->paginate($request);
        $data = [
            // 7. An event also has the IP address, the user agent and the metadata. Send only what the screen shows.
            'items' => array_map(static fn(AuditTrailViewDTO $event): array => [
                'eventId' => $event->eventId,
                'occurredAt' => $event->occurredAt->setTimezone($admin->zone)->format(DATE_ATOM),
                'eventKey' => $event->eventKey,
                'actorType' => $event->actorType,
                'actorId' => $event->actorId,
                'entityType' => $event->entityType,
                'entityId' => $event->entityId,
            ], $page->items),
            'page' => $page->page,
            'perPage' => $page->perPage,
            'filtered' => $page->filtered,
            'totalPages' => $page->totalPages,
            'hasNext' => $page->hasNext,
            'hasPrevious' => $page->hasPrevious,
        ];
        if ($admin->onlyEntityType === null) {
            // 8. This number counts all events, so show it only to someone who may see all of them.
            $data['total'] = $page->total;
        }

        return [200, $data];
    } catch (ExampleBadRequest $e) {
        return [422, ['error' => $e->getMessage()]];
    } catch (AuditTrailAdminQueryInvalidArgumentException) {
        return [422, ['error' => 'The filters are not valid.']];
    } catch (EventLoggingExceptionInterface $e) {
        // 9. The message can contain database details, so neither show it nor copy it into an ordinary log.
        error_log('Reading events failed: ' . $e::class);

        return [500, ['error' => 'The events cannot be read now.']];
    }
}

// Sample requests. The rest of this file only shows the answers of the endpoint, so do not copy it.

$events = EventLoggingProviderFactory::createReader(example_pdo())->auditTrail();
$zone = new DateTimeZone('Asia/Dubai');
$all = ExampleAdmin::forAllEvents($zone);
$onlyOrders = ExampleAdmin::forEntityType('order', $zone);
$searcher = ExampleAdmin::forAllEvents($zone, maySearch: true);
$orderSearcher = ExampleAdmin::forEntityType('order', $zone, maySearch: true);
$bogota = new DateTimeZone('America/Bogota');
$today = new DateTimeImmutable('today', $zone);
$range = static function (int $days, DateTimeZone $zone): array {
    $today = new DateTimeImmutable('today', $zone);

    return ['from' => $today->modify('-' . ($days - 1) . ' days')->format('Y-m-d'), 'to' => $today->format('Y-m-d')];
};

$requests = [
    'All events' => ['/events', [], $all],
    'First page of two' => ['/events', ['perPage' => '1'], $all],
    'Second page, oldest first' => ['/events', ['page' => '2', 'perPage' => '1', 'direction' => 'ASC'], $all],
    'One event key' => ['/events', ['eventKey' => 'customer.view'], $all],
    'Another customer' => ['/events', ['entityType' => 'customer', 'entityId' => '999'], $all],
    'Another actor type' => ['/events', ['actorType' => 'admin'], $all],
    'Another subject type' => ['/events', ['subjectType' => 'order'], $all],
    'Another request' => ['/events', ['requestId' => 'request-1'], $all],
    'Another correlation' => ['/events', ['correlationId' => 'correlation-1'], $all],
    'Before this week' => ['/events', ['to' => $today->modify('-7 days')->format('Y-m-d')], $all],
    'After today' => ['/events', ['from' => $today->modify('+2 days')->format('Y-m-d')], $all],
    'Only orders, asks for customers' => ['/events', ['entityType' => 'customer'], $onlyOrders],
    'No permission' => ['/events', [], ExampleAdmin::withoutAccess()],
    'Unknown path' => ['/event', [], $all],
    'Unknown filter' => ['/events', ['entity_id' => '123'], $all],
    'Actor ID without its type' => ['/events', ['actorId' => '42'], $all],
    'Subject ID without its type' => ['/events', ['subjectId' => '42'], $all],
    'Page as an array' => ['/events', ['page' => ['1']], $all],
    'Impossible date' => ['/events', ['from' => '2026-02-31'], $all],
    'Date with a null byte' => ['/events', ['from' => "2026-02-01\0"], $all],
    'Report of 7 days' => ['/events/report', $range(7, $zone), $all],
    'Report of 7 days, only orders' => ['/events/report', $range(7, $zone), $onlyOrders],
    'Report of 7 days in Bogota' => ['/events/report', $range(7, $bogota), ExampleAdmin::forAllEvents($bogota)],
    'Report of 31 days' => ['/events/report', $range(31, $zone), $all],
    'Report of 32 days' => ['/events/report', $range(32, $zone), $all],
    'Report without dates' => ['/events/report', [], $all],
    'Report without a start' => ['/events/report', ['to' => $today->format('Y-m-d')], $all],
    'Report without an end' => ['/events/report', ['from' => $today->format('Y-m-d')], $all],
    'Last possible day' => ['/events', ['to' => '9999-12-31'], $all],
    'Report of the last possible day' => ['/events/report', ['from' => '9999-12-31', 'to' => '9999-12-31'], $all],
    'Last possible day in Bogota' => ['/events', ['to' => '9999-12-31'], ExampleAdmin::forAllEvents($bogota)],
    'Search in the metadata' => ['/events', ['search' => 'csv'], $searcher],
    'Part of the event key' => ['/events', ['contains' => ['eventKey' => 'view']], $searcher],
    'Search and a field that do not match together' => ['/events', ['search' => 'csv', 'contains' => ['eventKey' => 'view']], $searcher],
    'Search inside the last 7 days' => ['/events', ['search' => 'export'] + $range(7, $zone), $searcher],
    'Report of 7 days with a search' => ['/events/report', ['search' => 'csv'] + $range(7, $zone), $searcher],
    'Only orders, searches' => ['/events', ['search' => 'customer'], $orderSearcher],
    'Blank search without permission' => ['/events', ['search' => ' ', 'contains' => ['eventKey' => '']], $all],
    'Search without permission' => ['/events', ['search' => 'csv'], $all],
    'Report with a search without permission' => ['/events/report', ['search' => 'csv'] + $range(7, $zone), $all],
    'Part of a field without permission' => ['/events', ['contains' => ['eventKey' => 'view']], $all],
    'Unknown field to search' => ['/events', ['contains' => ['password' => 'x']], $searcher],
    'Contains without a field' => ['/events', ['contains' => 'view'], $searcher],
];

$failed = false;
foreach ($requests as $name => [$path, $query, $admin]) {
    [$status, $data] = example_admin_endpoint($path, $query, $admin, $events);
    $json = json_encode($data, JSON_THROW_ON_ERROR);
    // The IDs and times of the events differ in each run, so this example prints only some of the values.
    preg_match_all('/"(error|eventKey|value|page|perPage|filtered|totalPages|hasNext|hasPrevious|total|actors)":("[^"]+"|\d+|true|false)/', $json, $found, PREG_SET_ORDER);
    $values = array_map(static fn(array $value): string => $value[1] . '=' . $value[2], $found);
    if (preg_match('/"(?:occurredAt|start)":"[^"]+([+-]\d\d:\d\d)"/', $json, $offset) === 1) {
        $values[] = 'offset=' . $offset[1];
    }
    if (preg_match('/"items":\[(\{[^{}]*\})/', $json, $item) === 1) {
        $values[] = 'fields=' . implode(',', array_keys((array) json_decode($item[1], true)));
    }
    if (isset($data['days'])) {
        preg_match_all('/"start":"[^"]+","events":(\d+)/', $json, $days);
        $values[] = 'days=' . count($days[1]);
        $values[] = 'eventsOfDays=' . array_sum(array_map(intval(...), $days[1]));
    }
    echo "$name: $status " . implode(' ', $values) . "\n";
    $failed = $failed || $status === 500;
}

// Summer time starts at midnight in the first case. In the others, it ends at midnight, and midnight happens twice.
foreach ([['2026-04-24', 'Africa/Cairo'], ['2026-10-29', 'Africa/Cairo'], ['2021-10-29', 'Asia/Amman']] as [$date, $name]) {
    $start = example_start_of_day(new DateTimeImmutable($date, new DateTimeZone($name)));
    echo "$date in $name: " . $start->format('Y-m-d\TH:i:s.uP') . ' to ' . example_end_of_day($start)->format('Y-m-d\TH:i:s.uP') . "\n";
}

try {
    ExampleAdmin::forEntityType(' ', $zone);
    echo "An administrator with a blank entity type was accepted.\n";
} catch (LogicException $e) {
    echo 'Blank entity type: ' . $e->getMessage() . "\n";
}

exit($failed ? 1 : 0);
