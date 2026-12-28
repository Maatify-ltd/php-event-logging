<?php

declare(strict_types=1);

require_once __DIR__ . '/00-bootstrap.php';

use Maatify\EventLogging\AuditTrail\Criteria\AuditTrailAdminQueryRequestDTO;
use Maatify\EventLogging\AuditTrail\Exception\AuditTrailAdminQueryInvalidArgumentException;
use Maatify\EventLogging\AuditTrail\Service\AuditTrailReader;
use Maatify\EventLogging\Common\Enum\TrendIntervalEnum;
use Maatify\EventLogging\Exception\EventLoggingExceptionInterface;
use Maatify\EventLogging\Factory\EventLoggingProviderFactory;

/**
 * 20 - Admin Endpoint
 *
 * Answer the requests of an administrative screen: check the permission, read the query string, and return a page of
 * events or a report. The permissions, the routes and the status codes belong to the host. In a real application, they
 * use its own framework.
 */

/** What the host knows about the administrator who sends the request. */
final readonly class ExampleAdmin
{
    /** @param string|null $onlyEntityType The only entity type that they may see. Null means all of them. */
    public function __construct(public bool $mayReadEvents, public ?string $onlyEntityType = null)
    {
        // A blank filter restricts nothing, so this administrator would see all events.
        if ($onlyEntityType !== null && trim($onlyEntityType) === '') {
            throw new LogicException('The entity type must not be blank.');
        }
    }
}

final class ExampleBadRequest extends RuntimeException {}

/** @param array<mixed> $query The query string, such as $_GET. PHP turns `?page[]=1` into an array. */
function example_text(array $query, string $name): ?string
{
    $value = $query[$name] ?? null;
    if ($value !== null && ! is_string($value)) {
        throw new ExampleBadRequest("$name must be a single value.");
    }

    return $value;
}

/** Reads a day such as 2026-04-30 and returns its first moment. */
function example_day(?string $value, string $name, DateTimeZone $zone): ?DateTimeImmutable
{
    if ($value === null || $value === '') {
        return null;
    }
    // createFromFormat() throws for text with a null byte, so check the form first.
    $day = preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $value) === 1 ? DateTimeImmutable::createFromFormat('!Y-m-d', $value, $zone) : false;
    // It also accepts 2026-02-31 and changes it to 3 March, so compare the result with the input.
    if ($day === false || $day->format('Y-m-d') !== $value) {
        throw new ExampleBadRequest("$name must be a date such as 2026-04-30.");
    }

    return $day;
}

/** Returns the last moment of the day, also when the clock changes at midnight. */
function example_end_of_day(DateTimeImmutable $day): DateTimeImmutable
{
    $next = new DateTimeImmutable($day->modify('+1 day')->format('Y-m-d'), $day->getTimezone());

    return $next->setTimestamp($next->getTimestamp() - 1)->setMicrosecond(999999);
}

/**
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

    try {
        // 2. Read the filters. The request object rejects the ones that are not valid.
        $zone = new DateTimeZone('Africa/Cairo');
        $from = example_day(example_text($query, 'from'), 'from', $zone);
        $to = example_day(example_text($query, 'to'), 'to', $zone);
        $request = new AuditTrailAdminQueryRequestDTO(
            actorType: example_text($query, 'actorType'),
            actorId: example_text($query, 'actorId'),
            eventKey: example_text($query, 'eventKey'),
            // 3. The host sets this filter, so the query string cannot replace it.
            entityType: $admin->onlyEntityType ?? example_text($query, 'entityType'),
            entityId: example_text($query, 'entityId'),
            after: $from,
            before: $to === null ? null : example_end_of_day($to),
            page: example_text($query, 'page'),
            perPage: example_text($query, 'perPage'),
            sortDirection: example_text($query, 'direction'),
        );

        if ($path === '/events/report') {
            // 4. A report reads every matching event, so limit the range.
            if ($from === null || $to === null || $to > $from->modify('+30 days')) {
                throw new ExampleBadRequest('A report needs from and to, and at most 31 days.');
            }

            return [200, [
                'summary' => $events->summarize($request, top: 5),
                'days' => $events->trend($request, TrendIntervalEnum::DAY, $zone),
            ]];
        }

        $page = $events->paginate($request)->jsonSerialize();
        if ($admin->onlyEntityType !== null) {
            // 5. This number counts all events, also those that this administrator may not see.
            unset($page['total']);
        }

        return [200, $page];
    } catch (ExampleBadRequest $e) {
        return [422, ['error' => $e->getMessage()]];
    } catch (AuditTrailAdminQueryInvalidArgumentException) {
        return [422, ['error' => 'The filters are not valid.']];
    } catch (EventLoggingExceptionInterface $e) {
        // 6. The message can contain database details, so neither show it nor copy it into an ordinary log.
        fwrite(STDERR, 'Reading events failed: ' . $e::class . "\n");

        return [500, ['error' => 'The events cannot be read now.']];
    }
}

// The rest of this file sends sample requests to the endpoint and prints the answers. Do not copy it.

$events = EventLoggingProviderFactory::createReader(example_pdo())->auditTrail();
$today = new DateTimeImmutable('today', new DateTimeZone('Africa/Cairo'));
$all = new ExampleAdmin(mayReadEvents: true);

$onlyOrders = new ExampleAdmin(mayReadEvents: true, onlyEntityType: 'order');
$week = ['from' => $today->modify('-6 days')->format('Y-m-d'), 'to' => $today->format('Y-m-d')];

$requests = [
    'All events' => ['/events', [], $all],
    'Second page, oldest first' => ['/events', ['page' => '2', 'perPage' => '1', 'direction' => 'ASC'], $all],
    'One event key' => ['/events', ['eventKey' => 'customer.view'], $all],
    'Another customer' => ['/events', ['entityType' => 'customer', 'entityId' => '999'], $all],
    'Another actor type' => ['/events', ['actorType' => 'admin'], $all],
    'Before this week' => ['/events', ['to' => $today->modify('-7 days')->format('Y-m-d')], $all],
    'After today' => ['/events', ['from' => $today->modify('+2 days')->format('Y-m-d')], $all],
    'Only orders, asks for customers' => ['/events', ['entityType' => 'customer'], $onlyOrders],
    'No permission' => ['/events', [], new ExampleAdmin(mayReadEvents: false)],
    'ID without its type' => ['/events', ['actorId' => '42'], $all],
    'Page as an array' => ['/events', ['page' => ['1']], $all],
    'Impossible date' => ['/events', ['from' => '2026-02-31'], $all],
    'Report' => ['/events/report', $week, $all],
    'Report, only orders' => ['/events/report', $week, $onlyOrders],
    'Report of 32 days' => ['/events/report', ['from' => $today->modify('-31 days')->format('Y-m-d'), 'to' => $today->format('Y-m-d')], $all],
];

$failed = false;
foreach ($requests as $name => [$path, $query, $admin]) {
    [$status, $data] = example_admin_endpoint($path, $query, $admin, $events);
    // A web application sends this text with the header `Content-Type: application/json`.
    $json = json_encode($data, JSON_THROW_ON_ERROR);
    // The IDs and times of the events differ in each run, so this example prints only some of the values.
    preg_match_all('/"(error|eventKey|page|total|filtered|actors)":("[^"]+"|\d+)/', $json, $found, PREG_SET_ORDER);
    $values = array_map(static fn(array $value): string => $value[1] . '=' . $value[2], $found);
    if (isset($data['days'])) {
        preg_match_all('/"start":"[^"]+","events":(\d+)/', $json, $days);
        $values[] = 'days=' . count($days[1]);
        $values[] = 'eventsOfDays=' . array_sum(array_map(intval(...), $days[1]));
    }
    echo "$name: $status " . implode(' ', $values) . "\n";
    $failed = $failed || $status === 500;
}

try {
    new ExampleAdmin(mayReadEvents: true, onlyEntityType: ' ');
    echo "An administrator with a blank entity type was accepted.\n";
} catch (LogicException $e) {
    echo 'Blank entity type: ' . $e->getMessage() . "\n";
}

exit($failed ? 1 : 0);
