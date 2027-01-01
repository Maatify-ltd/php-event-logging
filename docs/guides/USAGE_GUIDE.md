# Usage Guide

This guide shows how to use `maatify/php-event-logging` in a host application. The [Package Reference](../../EVENT_LOGGING_PACKAGE_REFERENCE.md) defines the exact contract, including every limit, filter and exception.

## Quick start

The package is proprietary. The [license](../../LICENSE) is free, but you need written authorization before you use it. Request it from [support@maatify.dev](mailto:support@maatify.dev).

You need PHP 8.4 or later with `pdo_mysql`, `mbstring`, `dom` and `xmlwriter`, Git, Composer, and MySQL 8.0 or MariaDB 11.4 or later. Only the development tools that come with the repository need `dom` and `xmlwriter`, which some systems have in a package such as `php-xml`. If another extension is missing, `composer install` names it.

**1. Get the package.** The quick start needs no application. It uses the repository of the package. The clone gets the newest state of the repository. To run exactly `1.0.0-rc.1`, run `git checkout v1.0.0-rc.1` after `cd` and before `composer install`:

```bash
git clone https://github.com/Maatify-ltd/php-event-logging.git
cd php-event-logging
composer install
```

**2. Create a database with the tables.** The user must be allowed to create both. With MariaDB, use the command `mariadb` if `mysql` is missing or cannot connect:

```bash
mysql -h 127.0.0.1 -u your_user -p -e "CREATE DATABASE event_log CHARACTER SET utf8mb4"
mysql -h 127.0.0.1 -u your_user -p event_log < schema/basic-tables.sql
```

**3. Record an event and show it.** Save this as `start.php` in the same directory, with your own user and password:

```php
<?php

require __DIR__ . '/vendor/autoload.php';

use Maatify\EventLogging\AuditTrail\Criteria\AuditTrailAdminQueryRequestDTO;
use Maatify\EventLogging\Factory\EventLoggingProviderFactory;
use Maatify\SharedCommon\Infrastructure\SystemClock;
use Psr\Log\AbstractLogger;

$pdo = new PDO('mysql:host=127.0.0.1;dbname=event_log;charset=utf8mb4', 'your_user', 'your_password');
$clock = new SystemClock(new DateTimeZone('UTC'));

// Tells you when an event could not be stored. In your application, use its own PSR-3 logger.
$logger = new class extends AbstractLogger {
    public function log($level, string|Stringable $message, array $context = []): void
    {
        file_put_contents('php://stderr', "{$level}: {$message} " . json_encode($context) . "\n");
    }
};

// Record: administrator 123 viewed customer 456.
$provider = EventLoggingProviderFactory::createDefault($pdo, $clock, $logger);
$provider->auditTrail()->record(
    eventKey: 'customer.view',
    actorType: 'admin',
    actorId: 123,
    entityType: 'customer',
    entityId: 456,
);

// Show: the newest events of this customer.
$events = EventLoggingProviderFactory::createReader($pdo);
$page = $events->auditTrail()->paginate(new AuditTrailAdminQueryRequestDTO(entityType: 'customer', entityId: 456));

foreach ($page->items as $event) {
    echo "{$event->occurredAt->format('Y-m-d H:i T')}: {$event->actorType} {$event->actorId} viewed {$event->entityType} {$event->entityId}\n";
}
```

**4. Run it:**

```bash
php start.php
```

**Result:** You see one line such as `2026-05-04 09:30 UTC: ADMIN 123 viewed customer 456`, and one more each time you run it, up to the newest 20 events of a page. The package stores the actor type in capital letters.

**Boundary:** AuditTrail never stops your application. If the event was not stored, a line that starts with `error:` says why.

If the script does something else, see [when something does not work](#when-something-does-not-work).

Next, [add the package to your own application](#install), [choose the domain](#choose-the-domain) of your own events, [give the request data once](#give-the-request-data-once), [show the events](#show-events-in-your-application) in your application, and set up the [regular jobs](#run-the-regular-jobs).

## Is this package a good fit?

Use it when a PHP application needs to store events in MySQL or MariaDB, keep different kinds of events apart, and read them back for administrators, exports or investigations.

It does not provide screens, routes, permissions or a general-purpose logger. The host builds these on top of the package.

You need:

- PHP `^8.4` with `ext-json`, `ext-mbstring`, `ext-pdo` and `ext-pdo_mysql`;
- a MySQL database, version 8.0 or later, or a MariaDB database, version 11.4 or later, and a `PDO` connection that uses `utf8mb4` and [strict SQL mode](../../EVENT_LOGGING_PACKAGE_REFERENCE.md#12-database-schema);
- a clock that implements `Maatify\SharedCommon\Contracts\ClockInterface`. `Maatify\SharedCommon\Infrastructure\SystemClock` is ready to use;
- optionally, a PSR-3 logger that receives recording problems.

## The main calls

| Call | You pass | You get | Boundary |
|---|---|---|---|
| `record()` or `recordCommand()` of a recorder | The values of one event, or a command object | Nothing. The event is stored | AuthoritativeAudit throws when it rejects the event or cannot store it. The other five domains never throw, except for an argument of the wrong type |
| `paginate()` of a reader | A request with filters, page and order | One page of events with totals | Throws when the database fails or a stored event is invalid |
| `find()` of a reader, for large amounts of events | A query with filters, a limit and the position of the last event | A list of events, newest first | Throws when the database fails or a stored event is invalid |
| `read()` of a reader, for large amounts of events | Optionally a cursor and a limit | Events one by one, oldest first | Throws while you iterate |
| `summarize()` and `trend()` of a reader | A request with filters and a range of dates | Counts of events | Throws when the arguments are not valid or the database fails |
| `archive()`, `deleteArchived()` and `deleteWithoutArchiving()` of an archiver, regularly | An age in days and optionally a limit | The number of moved or deleted events, and whether more are left | Throws when the database fails. Deleted events cannot be restored. AuthoritativeAudit has only `archive()` |
| `claimDue()` of the delivery retries, regularly | Optionally a limit and the length of a claim | The deliveries to send now, one by one | Throws while you iterate. Then do not send. You send, and record the result |
| `run()` of the outbox worker, regularly | Optionally a limit | The numbers of copied, failed and waiting events | Throws when a database cannot be reached |

## Capabilities

| I want to | Walkthrough | Example |
|---|---|---|
| Record and show a first event | [Quick start](#quick-start) | |
| Install the package and create the tables | [Install](#install) | [How to run the examples](../../examples/README.md#run-them) |
| Get the recorders | [Create the recorders](#create-the-recorders) | [01-factory-provider.php](../../examples/01-factory-provider.php) |
| Wire one domain myself | [Create the recorders](#create-the-recorders) | [02-manual-wiring.php](../../examples/02-manual-wiring.php) |
| Use a dependency injection container | [Use a container](#use-a-container) | [14-di-bindings.php](../../examples/14-di-bindings.php) |
| Record a security or governance change | [Record an authoritative audit event](#record-an-authoritative-audit-event) | [03-authoritative-audit-record.php](../../examples/03-authoritative-audit-record.php) |
| Make authoritative audit events readable | [Make authoritative audit events readable](#make-authoritative-audit-events-readable) | [16-outbox-worker.php](../../examples/16-outbox-worker.php) |
| Record who accessed which data | [Record in the other domains](#record-in-the-other-domains) | [04-audit-trail-record.php](../../examples/04-audit-trail-record.php) |
| Record a security signal | [Record in the other domains](#record-in-the-other-domains) | [05-security-signal-record.php](../../examples/05-security-signal-record.php) |
| Record an operational change | [Record in the other domains](#record-in-the-other-domains) | [06-behavior-trace-record.php](../../examples/06-behavior-trace-record.php) |
| Record a technical condition | [Record in the other domains](#record-in-the-other-domains) | [07-diagnostics-telemetry-record.php](../../examples/07-diagnostics-telemetry-record.php) |
| Record the state of a delivery | [Record in the other domains](#record-in-the-other-domains) | [08-delivery-operation-record.php](../../examples/08-delivery-operation-record.php) |
| Try a failed delivery again | [Retry failed deliveries](#retry-failed-deliveries) | [19-delivery-retries.php](../../examples/19-delivery-retries.php) |
| Give the data of a request once | [Give the request data once](#give-the-request-data-once) | [15-request-context.php](../../examples/15-request-context.php) |
| Remove secrets from a URL that I log | [Record in the other domains](#record-in-the-other-domains) | [04-audit-trail-record.php](../../examples/04-audit-trail-record.php) |
| Keep the values of my own secret keys out of the events | [Add your own secret keys](#add-your-own-secret-keys) | [23-extra-secret-keys.php](../../examples/23-extra-secret-keys.php) |
| Notice events that were not stored | [Notice lost events](#notice-lost-events) | [13-psr-fallback-logger.php](../../examples/13-psr-fallback-logger.php) |
| Get the readers | [Get the readers](#get-the-readers) | [09-admin-read-audit-trail.php](../../examples/09-admin-read-audit-trail.php) |
| Show or search events on a screen | [Read pages](#read-pages) | [09-admin-read-audit-trail.php](../../examples/09-admin-read-audit-trail.php), [10-admin-read-authoritative-audit.php](../../examples/10-admin-read-authoritative-audit.php) |
| Show counts and charts on a dashboard | [Count events for reports](#count-events-for-reports) | [17-audit-trail-report.php](../../examples/17-audit-trail-report.php) |
| Build an endpoint with permissions, filters and errors | [Show events in your application](#show-events-in-your-application) | [20-admin-endpoint.php](../../examples/20-admin-endpoint.php) |
| Write an export to a CSV file | [Export events](#export-events) | [24-csv-export.php](../../examples/24-csv-export.php) |
| Export or migrate large amounts of events | [Read by cursor](#read-by-cursor) | [11-cursor-pagination.php](../../examples/11-cursor-pagination.php) |
| Archive or delete old events | [Archive and delete old events](#archive-and-delete-old-events) | [18-archive.php](../../examples/18-archive.php) |
| See several domains together in one small application | [Choose the domain](#choose-the-domain) | [22-small-application.php](../../examples/22-small-application.php) |
| Find out why something does not work | [When something does not work](#when-something-does-not-work) | |
| Run the regular jobs from cron | [Run the regular jobs](#run-the-regular-jobs) | [21-cron.php](../../examples/21-cron.php) |
| Change the rules of a domain | [Use your own policy](#use-your-own-policy) | [12-custom-policy.php](../../examples/12-custom-policy.php) |

## Install

Make sure that you have the [license](../../LICENSE), which the [quick start](#quick-start) explains. Then run this in the directory of your own application:

```bash
composer require maatify/php-event-logging:1.0.0-rc.1
```

`1.0.0-rc.1` is a release candidate, so name its version. Without it, Composer does not choose a release candidate by default. A release candidate can still change before `1.0.0`, so test it before you store production data.

Then create the tables with your own migration tool. [`basic-tables.sql`](../../schema/basic-tables.sql) creates those of all six domains. If you use only some domains, apply [their own files](../../schema/README.md) instead. In an installed copy, the files are in `vendor/maatify/php-event-logging/schema/`.

If your application uses `maatify/event-logging` 1.0.0, follow the [upgrade guide](UPGRADE_FROM_EVENT_LOGGING_1.0.md) instead.

The [examples](../../examples/README.md) need their own empty database, and say how to run them.

**Result:** The database has the tables of your domains, and the recorders and readers can use them.

**Boundary:** The package never creates or changes a table itself. Archive tables are optional and have their own files, which you need only to [archive events](#archive-and-delete-old-events).

## Create the recorders

A recorder stores the events of one domain. The provider gives you all six:

```php
use Maatify\EventLogging\Factory\EventLoggingProviderFactory;
use Maatify\SharedCommon\Infrastructure\SystemClock;

$clock = new SystemClock(new DateTimeZone('UTC'));
$provider = EventLoggingProviderFactory::createDefault(
    $pdo,
    $clock,
    $psrLogger, // Optional. AuthoritativeAudit never uses it.
);

$auditTrail = $provider->auditTrail();
```

`$pdo` is your database connection, and `$psrLogger` the PSR-3 logger of your application, or null. The [quick start](#quick-start) shows how to create both. The later sections use `$pdo`, `$clock`, `$psrLogger` and `$provider` from here. When you put several blocks into one file, write each `use` line only once, at the top.

If you need only one domain, or your own policy, use that domain's factory, such as `AuditTrailFactory::create($pdo, $clock, $psrLogger, $policy)`. You can also construct the recorder and its storage class yourself, as example 02 does.

**Result:** `$provider` has the recorders of all six domains, and `$auditTrail` is the one of AuditTrail. Nothing is stored until you record an event.

**Boundary:** The package does not open, configure or close the connection.

### Use a container

`EventLoggingBindings::definitions()` returns one plain closure per service. Each closure receives the container and asks it for what that service needs. This example uses PHP-DI:

```php
use DI\ContainerBuilder;
use Maatify\EventLogging\Adapter\EventLoggingBindings;
use Maatify\EventLogging\AuditTrail\Service\AuditTrailRecorder;
use Maatify\SharedCommon\Contracts\ClockInterface;
use Maatify\SharedCommon\Infrastructure\SystemClock;

$builder = new ContainerBuilder();
$builder->addDefinitions([
    PDO::class => static fn(): PDO => $pdo,
    ClockInterface::class => static fn(): ClockInterface => new SystemClock(new DateTimeZone('UTC')),
    ...EventLoggingBindings::definitions(),
]);

$auditTrail = $builder->build()->get(AuditTrailRecorder::class);
```

Add a definition for `Psr\Log\LoggerInterface` to receive recording problems. An entry that is no PSR-3 logger is ignored without an error, and lost events then leave no trace.

This example needs `php-di/php-di`, which the package only suggests. Install it in your application if you use it.

**Result:** The container creates the recorders, readers and jobs when you ask for them by their class name.

**Boundary:** The container must pass itself, or another object with a `get()` method, to each closure. A container that calls factories in another way needs an adapter. If the logger is optional in your container, it also needs a `has()` method. The definitions cover both providers, the recorders, the readers, the outbox worker, the delivery retries, the archivers and the interfaces for reading. All of them use the one `PDO` of the container. To use your own implementation of one of these interfaces, define it after `...EventLoggingBindings::definitions()`, so that it replaces the entry of the package. The reader and the reading provider then use it. To read from another connection, build the readers with `EventLoggingProviderFactory::createReader()` yourself.

## Choose the domain

| The event tells you | Domain |
|---|---|
| Who changed security or governance settings, such as a role assignment | AuthoritativeAudit |
| Who viewed, searched or exported which data | AuditTrail |
| That activity was suspicious or denied | SecuritySignals |
| Who created, updated or deleted something in daily operations | BehaviorTrace |
| That something technical happened, such as an error or a slow query | DiagnosticsTelemetry |
| Which state a notification, job or webhook reached | DeliveryOperations |

Record each event in one domain. [Example 22](../../examples/22-small-application.php) follows a failed login, a view of a customer and a change of a role through one small application. The [domain rules](../architecture/LOGGING_DOMAIN_RULES.md) help with difficult cases.

Never pass passwords, tokens, one-time codes, session IDs or other secrets. The package recognizes them only by the name of an array key, so a secret in a text value is stored as it is.

### Add your own secret keys

The package already recognizes names such as `password`, `api_token` and `otp`. Add the names that only your application has once, when you create the provider:

```php
use Maatify\EventLogging\Factory\EventLoggingProviderFactory;

$provider = EventLoggingProviderFactory::createDefault(
    $pdo,
    $clock,
    $psrLogger,
    extraSecretKeys: ['national_id', 'iban'],
);
```

With a container, write `...EventLoggingBindings::definitions(extraSecretKeys: ['national_id', 'iban'])`. The factory of each domain has the same argument.

A key counts when it contains one of the names. Letter case and separators make no difference, so `iban` also finds `customerIban` and `IBAN-2`. Use specific names, because `card` also finds `discard_reason`. A value of `true`, `false` or `null` is kept, as in `iban_verified`.

**Result:** AuthoritativeAudit rejects an event with such a key. The other domains store `[redacted]` in place of its value.

**Boundary:** Look at your AuthoritativeAudit payloads before you add a name. An event that contains it is rejected from then on, and the change that it belongs to must be rolled back. Your names add to those of the package and cannot switch one off. Events that are already stored do not change, and a redacted value cannot be recovered. Values, free text and objects are still not inspected. The [Package Reference](../../EVENT_LOGGING_PACKAGE_REFERENCE.md#extra-secret-keys) has the exact rules.

## Record an authoritative audit event

Record the event in the same transaction as the change, on the same connection. `$correlationId` connects all events of one operation, also in other domains. If your application has no such ID yet, create one at the start of the request, such as with `bin2hex(random_bytes(16))`:

```php
$pdo->beginTransaction();

try {
    // ... change the role ...

    $provider->authoritativeAudit()->record(
        action: 'role.assign',
        riskLevel: 'HIGH', // LOW, MEDIUM, HIGH or CRITICAL
        actorType: 'admin',
        actorId: 123,
        targetType: 'user',
        targetId: 456,
        payload: ['role' => 'editor', 'reason' => 'Ticket 102'],
        correlationId: $correlationId,
    );

    $pdo->commit();
} catch (Throwable $e) {
    $pdo->rollBack();

    throw $e;
}
```

**Result:** The change and its audit event are both stored, or neither is.

**Boundary:** Every failure throws. Do not catch it and continue, because the change would then have no audit event.

The event is stored in an outbox table. You can read it after the outbox worker has run.

## Make authoritative audit events readable

The outbox worker copies events from the outbox to the log table, which the reader uses. Run it regularly, such as every minute from cron:

```php
use Maatify\EventLogging\AuthoritativeAudit\Factory\AuthoritativeAuditFactory;

$worker = AuthoritativeAuditFactory::createOutboxWorker($pdo, $clock);
$result = $worker->run(limit: 500);

if ($result->status->setAside > 0 || ($result->status->oldestPendingSeconds ?? 0) > 300) {
    // ... alert your operators ...
}
```

**Result:** The events are in the log, and `$result` tells you how many were copied, failed and still wait. If more events wait than the limit allows, the next run continues.

An event that cannot be copied is tried again later and does not stop the others. After 10 failed attempts it is set aside. Its row in `maa_event_logging_authoritative_audit_pending` shows the class and codes of the last failure. Fix the cause, and call `$worker->retrySetAside()`. If the row says `The outbox has no row for the event.`, follow the [maintenance steps](../architecture/AUTHORITATIVE_AUDIT_PIPELINE.md#maintenance) instead.

**Boundary:** Do not call `run()` or `retrySetAside()` inside a transaction. A worker that does not run cannot raise an alert, so check `$worker->status()` from somewhere else, such as your health check.

If the log is in another database, pass its connection as `logPdo:` and create the reader with the same connection. The container definition uses one connection and 10 attempts, so use the factory for other settings. The [pipeline document](../architecture/AUTHORITATIVE_AUDIT_PIPELINE.md) explains the tables and how to rebuild the log.

## Record in the other domains

The other five recorders work alike. This example records that an administrator viewed a customer:

```php
$provider->auditTrail()->record(
    eventKey: 'customer.view',
    actorType: 'admin',
    actorId: 123,
    entityType: 'customer',
    entityId: 456,
    metadata: ['section' => 'billing'],
);
```

An ID can be an integer or text, such as a UUID. It is stored and returned as text, and letter case counts, so always write an ID in the same form. The [Package Reference](../../EVENT_LOGGING_PACKAGE_REFERENCE.md#host-identifiers) has the exact rules.

Each domain has its own arguments. Examples 04 to 08 show the most common ones, and the [Package Reference](../../EVENT_LOGGING_PACKAGE_REFERENCE.md#arguments-of-record) lists all of them, with those that are required. Name the arguments, as here, because several of them have the same type. `recordCommand()` accepts the same data as a command object. A command validates its data when you create it, so creating an invalid command throws, but `record()` does not.

**Result:** One event is stored with a generated event ID and the time of the clock.

**Boundary:** These recorders never throw. If the event cannot be stored, your request continues without it. The one exception is PHP's own `TypeError`, for an argument of the wrong type, such as an array for an ID.

If you log a URL yourself, such as in metadata, log only its path, and pass it through `UrlSanitizer::sanitizePath()` first. The [Package Reference](../../EVENT_LOGGING_PACKAGE_REFERENCE.md#url-and-metadata-sanitizers) describes what it can recognize.

### Use the listed values

Some arguments have a list of common values. Pass the enum instead of text, so that your editor and PHP find a misspelled name:

```php
use Maatify\EventLogging\SecuritySignals\Enum\SecuritySignalActorTypeEnum;
use Maatify\EventLogging\SecuritySignals\Enum\SecuritySignalSeverityEnum;

$provider->securitySignals()->record(
    signalType: 'login.failed',
    severity: SecuritySignalSeverityEnum::WARNING,
    actorType: SecuritySignalActorTypeEnum::ANONYMOUS,
);
```

| Argument | Domain | Enum | Values |
|---|---|---|---|
| `riskLevel` | AuthoritativeAudit | `AuthoritativeAuditRiskLevelEnum` | `LOW`, `MEDIUM`, `HIGH`, `CRITICAL` |
| `severity` | SecuritySignals | `SecuritySignalSeverityEnum` | `INFO`, `WARNING`, `ERROR`, `CRITICAL` |
| `severity` | DiagnosticsTelemetry | `DiagnosticsTelemetrySeverityEnum` | `INFO`, `WARNING`, `ERROR`, `CRITICAL` |
| `channel` | DeliveryOperations | `DeliveryChannelEnum` | `EMAIL`, `SMS`, `PUSH`, `WEBHOOK`, `QUEUE` |
| `operationType` | DeliveryOperations | `DeliveryOperationTypeEnum` | `NOTIFICATION`, `JOB`, `EXPORT`, `WEBHOOK_DISPATCH`, `IMPORT` |
| `status` | DeliveryOperations | `DeliveryStatusEnum` | `QUEUED`, `SENDING`, `SENT`, `DELIVERED`, `FAILED`, `RETRYING`, `FAILED_PERMANENT` |
| `actorType` | AuditTrail | `AuditTrailActorTypeEnum` | `SYSTEM`, `ADMIN`, `USER`, `SERVICE`, `API_CLIENT`, `ANONYMOUS` |
| `actorType` | SecuritySignals | `SecuritySignalActorTypeEnum` | `SYSTEM`, `ADMIN`, `USER`, `SERVICE`, `API_CLIENT`, `ANONYMOUS` |
| `actorType` | BehaviorTrace | `BehaviorTraceActorTypeEnum` | `SYSTEM`, `ADMIN`, `USER`, `SERVICE`, `API_CLIENT`, `ANONYMOUS` |
| `actorType` | DiagnosticsTelemetry | `DiagnosticsTelemetryActorTypeEnum` | `SYSTEM`, `ADMIN`, `USER`, `SERVICE`, `API_CLIENT`, `ANONYMOUS` |

Each enum is in the namespace `Maatify\EventLogging\{Domain}\Enum`. The actor type of AuthoritativeAudit and DeliveryOperations has no enum, so pass text such as `admin`. A filter of a reader takes text and no enum, so pass `SecuritySignalSeverityEnum::WARNING->value` or `'WARNING'` there.

**Result:** Your events have the same values everywhere, and filters and reports find all of them.

**Boundary:** Only the risk level is checked. Every other argument in the table also accepts your own text, such as the actor type `vendor`. A misspelled severity such as `WARNNG` is therefore stored without a report, and a filter for `WARNING` does not find the event.

### Give the request data once

Events can also store the correlation ID, request ID, route, IP address and user agent. AuditTrail also stores the referrer, and DeliveryOperations stores only the two IDs. The [Package Reference](../../EVENT_LOGGING_PACKAGE_REFERENCE.md#request-context) lists the values of each domain. Instead of repeating them, create a provider for the request:

```php
use Maatify\EventLogging\Common\RequestContext;

$logging = $provider->withRequestContext(new RequestContext(
    correlationId: $correlationId,
    requestId: $requestId,
    routeName: 'customers.show',
    ipAddress: $clientIp,
    userAgent: $userAgent,
));

$logging->auditTrail()->record(
    eventKey: 'customer.view',
    actorType: 'admin',
    actorId: 123,
    entityType: 'customer',
    entityId: 456,
);
```

**Result:** The event has the request data. A value that you pass to `record()` yourself replaces the shared one for that event. `$provider` does not change, so create a new `$logging` for each request, also when one process serves many.

If your container gives you a recorder, call `withRequestContext()` on the recorder.

**Boundary:** AuthoritativeAudit does not use the shared data, so pass its `correlationId` with each event. For an event without the data, use `$provider`.

### Notice lost events

Pass a PSR-3 logger when you create the provider or the recorder. It receives an error for each event that was not stored, and a warning when metadata was replaced, a SecuritySignals severity was blank or replaced by your own policy, or a DiagnosticsTelemetry duration was out of range.

A report names the class and codes of the failure, such as the SQLSTATE and the error number of the database, and never its message. If `record()` rejected the event, the report has a `reason`, such as a blank event key. It also carries the request and correlation ID of the event, when it has them. The [Package Reference](../../EVENT_LOGGING_PACKAGE_REFERENCE.md#7-failure-behavior) lists the context keys.

**Result:** Your log says which events were lost and why.

**Boundary:** Without a logger, you cannot tell that an event was lost. AuthoritativeAudit does not use the logger, because it throws.

## Get the readers

A reader returns the stored events of one domain. The reading provider needs only a connection and gives you all six:

```php
use Maatify\EventLogging\Factory\EventLoggingProviderFactory;

$events = EventLoggingProviderFactory::createReader($pdo);

$auditTrail = $events->auditTrail();
```

If you need only one domain, use its factory, such as `AuditTrailFactory::createReader($pdo)`. Every reader has these three methods:

- `paginate()` for screens and searches. Start here.
- `find()` and `read()` for [large amounts of events](#read-by-cursor), such as an export.

The readers also [count events for reports](#count-events-for-reports).

**Result:** `$events` has the readers of all six domains, and `$auditTrail` is the one of AuditTrail.

**Boundary:** Code that only records needs no reader. The connection can differ from the one that records. A read replica can be a moment behind, so an event that you have just recorded may be missing there. AuthoritativeAudit returns or counts an event only after the [outbox worker](#make-authoritative-audit-events-readable) has copied it.

## Read pages

Use `paginate()` for a screen with filters, page numbers and totals:

```php
use Maatify\EventLogging\AuditTrail\Criteria\AuditTrailAdminQueryRequestDTO;
use Maatify\EventLogging\AuditTrail\Exception\AuditTrailAdminQueryInvalidArgumentException;
use Maatify\EventLogging\Factory\EventLoggingProviderFactory;

$events = EventLoggingProviderFactory::createReader($pdo);

try {
    $request = new AuditTrailAdminQueryRequestDTO(
        actorType: 'admin',
        actorId: 123,
        after: new DateTimeImmutable('-7 days'),
        page: $requestedPage, // An integer, numeric text or null
        perPage: 20,
    );
} catch (AuditTrailAdminQueryInvalidArgumentException $e) {
    // Tell the user that the filters are not valid.
    throw $e;
}

$page = $events->auditTrail()->paginate($request);
```

**Result:** `$page->items` holds the events, newest first. Each event has [these fields](../../EVENT_LOGGING_PACKAGE_REFERENCE.md#fields-of-an-event), such as `$event->eventKey` and `$event->occurredAt`. In AuthoritativeAudit, the payload is in `$event->changes`. `$page->filtered`, `$page->totalPages`, `$page->hasNext` and `$page->hasPrevious` describe the pages. The result can be passed to `json_encode()`.

**Boundary:** Check the user's permissions before you query. Reads throw a storage exception when the database fails. The message contains database details, so do not show it to users. [Show events in your application](#show-events-in-your-application) has the details.

For a search box, use `search`, which finds a part of any field, or `contains` for chosen fields. Give a range of dates in the time zone of your user:

```php
use Maatify\EventLogging\AuditTrail\Criteria\AuditTrailAdminQueryRequestDTO;

$request = new AuditTrailAdminQueryRequestDTO(
    search: 'invoice',
    contains: ['ipAddress' => '10.0.'],
    after: new DateTimeImmutable('2027-01-01 00:00:00', $userTimeZone),
    before: new DateTimeImmutable('2027-01-31 23:59:59.999999', $userTimeZone),
);
```

`search` and `contains` also read metadata and payloads, so check who may use them. These filters use no index, so keep the range of dates on a large table. See [Text search](../../EVENT_LOGGING_PACKAGE_REFERENCE.md#text-search).

The other domains follow the same pattern with their own [filters](../../EVENT_LOGGING_PACKAGE_REFERENCE.md#9-admin-query).

## Count events for reports

Use `summarize()` and `trend()` for a dashboard. Both take the request of [`paginate()`](#read-pages) with its filters. The dates are required, and the page and order are ignored:

```php
use Maatify\EventLogging\AuditTrail\Criteria\AuditTrailAdminQueryRequestDTO;
use Maatify\EventLogging\Common\Enum\TrendIntervalEnum;
use Maatify\EventLogging\Factory\EventLoggingProviderFactory;

$auditTrail = EventLoggingProviderFactory::createReader($pdo)->auditTrail();
$zone = new DateTimeZone('Africa/Cairo');

$request = new AuditTrailAdminQueryRequestDTO(
    entityType: 'customer',
    after: new DateTimeImmutable('today -29 days', $zone),
    before: new DateTimeImmutable('now', $zone),
);

$summary = $auditTrail->summarize($request, top: 5);
$days = $auditTrail->trend($request, TrendIntervalEnum::DAY, $zone);
```

**Result:** `$summary->events` and `$summary->actors` are totals. `$summary->topEventKeys`, `$summary->topActors` and `$summary->topEntityTypes` start with the highest count. `$days` has one entry for each of the 30 days, with its `start` and its number of `events`, which can be 0. All of them can be passed to `json_encode()`. The readers of the other domains work the same way, with [their own lists](../../EVENT_LOGGING_PACKAGE_REFERENCE.md#reports). AuthoritativeAudit has `topActions`, `topRiskLevels`, `topActors` and `topTargetTypes`. SecuritySignals has `topSignalTypes`, `topSeverities`, `topActors` and `topIpAddresses`. BehaviorTrace has `topActions`, `topActors` and `topEntityTypes`. DiagnosticsTelemetry has `topEventKeys`, `topSeverities` and `topRouteNames`, and each of its event keys also has `averageDurationMs` and `longestDurationMs`. DeliveryOperations has `topStatuses`, `topChannelStatuses`, `topProviderStatuses` and `topErrorCodes`. Events without an IP address, an entity type, a route name or an error code are counted under a `value` of null, and events without a provider under a `provider` of null.

**Boundary:** DeliveryOperations counts events and not messages, because one message has an event for each status that you record, and for each attempt that `claimDue()` starts or gives up. A report reads every event that matches, so a long range on a large table takes time. Offer your users ranges that your database can answer quickly. The first and last period contain only the events inside the range. `before` is inclusive: midnight of the next day as `before` adds a period for that day.

## Read by cursor

You need this only for large amounts of events, such as an export or a migration, where counting the events and skipping to a page would be slow. For everything else, [read pages](#read-pages).

`find()` returns one batch at a time. Pass the time and ID of the last event to continue after it:

```php
use Maatify\EventLogging\AuditTrail\Criteria\AuditTrailQueryDTO;
use Maatify\EventLogging\Factory\EventLoggingProviderFactory;

$events = EventLoggingProviderFactory::createReader($pdo);
$last = null;

do {
    $batch = $events->auditTrail()->find(new AuditTrailQueryDTO(
        entityType: 'customer',
        cursorOccurredAt: $last?->occurredAt,
        cursorId: $last?->id,
        limit: 500,
    ));

    foreach ($batch as $event) {
        // ... export the event ...
        $last = $event;
    }
} while (count($batch) === 500);
```

**Result:** The matching events, newest first. If the stored events do not change while you read, each one is returned once.

`read()` starts at the oldest event and moves forward. It has no filters, and it returns at most the number of events that you ask for. You can save the cursor and continue from it later:

```php
use Maatify\EventLogging\BehaviorTrace\Criteria\BehaviorTraceCursorDTO;

$cursor = null; // Or a cursor that you saved.

foreach ($events->behaviorTrace()->read($cursor, limit: 1000) as $event) {
    // ... process the event ...
    $cursor = new BehaviorTraceCursorDTO($event->occurredAt, $event->id);
}
```

To save the cursor, store it as JSON. To continue later, create it again from the same values:

```php
use Maatify\EventLogging\BehaviorTrace\Criteria\BehaviorTraceCursorDTO;

$json = json_encode($cursor, JSON_THROW_ON_ERROR); // Store this text

$saved = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
$cursor = $saved === null ? null : new BehaviorTraceCursorDTO(new DateTimeImmutable($saved['lastOccurredAt']), $saved['lastId']);
```

If you store the time in another way, keep its microseconds. Without them, events are returned again.

**Boundary:** `read()` queries the database while you iterate, so keep the whole loop inside your error handling. You can iterate its result only once.

### Read while events are being written

A cursor marks a time, and events do not always become visible in time order. A slow transaction or a server with a slower clock can add an event behind a position that you have already passed. Neither method then returns it, and a saved cursor alone does not tell you.

- **For one consistent export,** run all batches in one `REPEATABLE READ` transaction. You then read the events that were visible at its first read.
- **For repeated runs,** start each run somewhat before the saved cursor and skip the event IDs that you have already processed. Choose an overlap that is longer than your slowest transaction and your clock differences. An event that arrives even later is still missed. In AuthoritativeAudit, the overlap must also cover the delay of the outbox worker, which includes the time between runs and repeated attempts. An event that was set aside can be older than any overlap.
- **Save the cursor after the work is done.** If the job stops in between, it processes some events again, so repeating the work must be harmless.

Do not use cursor reads where every event must be processed exactly once.

## Show events in your application

The package has no screens, routes or permissions. This section shows what your application adds around `paginate()`, `summarize()` and `trend()`. [Example 20](../../examples/20-admin-endpoint.php) is an endpoint for pages and reports without a framework, and its first lines say how to copy it.

The reader decides which events a screen can show. To include archived events, [create it with `includeArchive`](#archive-and-delete-old-events). AuthoritativeAudit events appear only after the [outbox worker](#make-authoritative-audit-events-readable) has copied them.

### Check who may read

Check the permission before you call a reader, because the package does not know your users. When someone may see only some of the events, set that filter yourself, and do not take it from the request:

```php
use Maatify\EventLogging\AuditTrail\Criteria\AuditTrailAdminQueryRequestDTO;

if (trim($user->allowedEntityType ?? '') === '') { // Your own user object
    throw new LogicException('The user has no entity type.');
}

$request = new AuditTrailAdminQueryRequestDTO(
    entityType: $user->allowedEntityType,
    entityId: $entityId, // From the request
);
$page = $events->auditTrail()->paginate($request);
```

**Result:** The user can narrow the events further, but not replace your filter.

**Boundary:** A filter that is null or blank does not restrict anything, so make sure that your value is neither. Types are [compared](../../EVENT_LOGGING_PACKAGE_REFERENCE.md#8-cursor-reads) without letter case and accents, so do not use types such as `customer` and `CUSTOMER` for different permissions. Do not show `$page->total` to such a user, because it counts the events that they may not see. `$page->filtered` counts only the matching ones. Use the same filter for reports.

### Read the query string

Pass the values of the query string to the request object, which checks them:

- **Types:** PHP turns `?page[]=1` into an array, and an argument of the wrong type throws PHP's `TypeError`. Accept only text before you pass a value on, as `example_text()` in example 20 does.
- **Text and IDs of your application:** Pass them as text. The request trims them, and blank text means no filter. In AuditTrail and BehaviorTrace, an ID needs its type, such as `entityId` with `entityType`.
- **Integers and arrays:** In every domain, `contains` needs an array from field name to text, so reject anything else. In DeliveryOperations, `id`, `attemptNoMin` and `attemptNoMax` need an integer, and `metadataFilters` and `nullStateFilters` need an array. Check and convert these values yourself, and reject text that is not a number.
- **Search:** Let only users who may search use `search` and `contains`. Both read fields that your screen may not show, such as the metadata or the IP address, so a user could learn their content. Example 20 has its own permission for this, and `example_terms()` there accepts only an array for `contains`.
- **Dates:** Read them yourself, in the time zone of the user. `before` is inclusive, so pass the last moment of the last day and not its midnight. `example_day()` and `example_end_of_day()` in example 20 do both, also on the days on which summer time starts or ends. In a few zones and past years, a day can still begin or end some hours too early or too late.
- **Unknown names:** Reject them. A misspelled filter would otherwise be ignored, and the page would show more events than the user expects.
- **Page:** Pass `page` and `perPage` as text or an integer. An invalid value becomes 1 or 20, and a page has at most 200 events. A page after the last one returns the first, so stop at `hasNext` and do not wait for an empty page.
- **Order:** Pass `ASC` or `DESC` as `sortDirection`. Events are always ordered by their time, so offer no other column.

`search` and `contains` use no index, and in DeliveryOperations some other filters have none either, such as `errorMessageLike` and `metadataFilters`. On a large table, offer them only to users who need them.

### Answer with a status code

| What happens | Answer |
|---|---|
| The user has no permission | 403, before any query |
| `{Domain}AdminQueryInvalidArgumentException`, or your own check of a value fails | 422 or 400. The filters are not valid |
| Any other `EventLoggingExceptionInterface` | 500 with a general text |

To find a mistake in the filters, log the message of `{Domain}AdminQueryInvalidArgumentException`. It says which rule was broken and contains no value of a filter. In DeliveryOperations, it can contain an unknown name from `nullStateFilters`, so check these names yourself before you pass them on.

**Boundary:** The message of the other exceptions can contain database details. Do not show it, and do not copy it into a log that must not contain event data. The name of the class is safe.

### Show the result

`json_encode($page)` gives the events with [their fields](../../EVENT_LOGGING_PACKAGE_REFERENCE.md#fields-of-an-event), and the numbers of the pages in [this order](../../EVENT_LOGGING_PACKAGE_REFERENCE.md#result). The times are in ISO 8601 with their offset, so your screen can show them in the time zone of the user.

- **Escape every value in HTML.** Many of them come from the visitors of your application, such as the user agent.
- **Send only what the screen needs.** Depending on the domain, an event also has the IP address, the user agent and metadata or a payload, which can be personal data.
- **Find the names yourself.** An event has only `actorType` and `actorId`. Collect the IDs of the whole page and load the names with one query. An actor may have been deleted since, so be ready to show the ID.

### Offer reports

A [report](#count-events-for-reports) needs `after` and `before`, and reads every matching event between them. Set the longest range that your database answers quickly, and reject a longer one. `trend()` throws the invalid argument exception for more than 1000 periods. Pass the time zone of the user or of the business, because it decides where a day starts.

### Export events

Read an export [by cursor](#read-by-cursor), in one `REPEATABLE READ` transaction, with the same permission and filters as the screen. `find()` compares text as you give it, and blank text is a filter there. So create the request of the screen first, and pass on its checked values. Here, `$provider` has the [recorders](#create-the-recorders), `$file` is an open file such as `fopen('php://temp', 'w+')`, and `$customerId` comes from the request. [Example 24](../../examples/24-csv-export.php) also shows how to answer an invalid ID, and how to send the file when it is complete:

```php
use Maatify\EventLogging\AuditTrail\Criteria\AuditTrailAdminQueryRequestDTO;
use Maatify\EventLogging\AuditTrail\Criteria\AuditTrailQueryDTO;
use Maatify\EventLogging\Factory\EventLoggingProviderFactory;

// ... check that $adminId may export the events of this customer ...

$request = new AuditTrailAdminQueryRequestDTO(entityType: 'customer', entityId: $customerId);
if ($request->entityId === null) {
    throw new InvalidArgumentException('Choose a customer.'); // A blank ID would export all customers
}
$auditTrail = EventLoggingProviderFactory::createReader($pdo)->auditTrail();
// A spreadsheet can run a cell that starts with one of these characters as a formula.
$cell = static fn(?string $text): string => preg_match('/\A[=+\-@\t\r\n]/', (string) $text) === 1 ? "'$text" : (string) $text;

$provider->auditTrail()->record('customer_events.export', 'admin', $adminId, 'customer', $request->entityId);

$pdo->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
$pdo->beginTransaction();

try {
    $last = null;
    do {
        $batch = $auditTrail->find(new AuditTrailQueryDTO(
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
```

**Result:** The file has the events that were visible at the first read, newest first. The AuditTrail has an event that says who exported them, and the file contains this event as well.

**Boundary:** AuditTrail recording never throws, so the export continues when its own event is not stored. Do not start the export inside another transaction, because the database then rejects the isolation level. In every domain, `find()` has no `search` and no `contains`, and in some domains, such as DeliveryOperations, it has [fewer other filters](../../EVENT_LOGGING_PACKAGE_REFERENCE.md#8-cursor-reads) too. Reject an export that uses a filter which `find()` does not have, or it contains more events than the screen.

## Retry failed deliveries

The package tells you when to try a delivery again, and you send it. Choose an ID for each delivery and record it with every event. To queue a delivery, record it with the status `RETRYING` as attempt 0, and with the time at which it is due. The job below does not send a delivery that you record as `QUEUED`:

```php
use Maatify\EventLogging\DeliveryOperations\Factory\DeliveryOperationsFactory;

$recorder = DeliveryOperationsFactory::create($pdo, $clock, $psrLogger);
$recorder->record('EMAIL', 'NOTIFICATION', 'RETRYING', 0, targetType: 'order', targetId: 1001, deliveryId: 'order-1001-confirmation', scheduledAt: $clock->now());
```

Then run this regularly, such as every minute from cron:

```php
use Maatify\EventLogging\DeliveryOperations\Factory\DeliveryOperationsFactory;

$recorder = DeliveryOperationsFactory::create($pdo, $clock, $psrLogger);
$retries = DeliveryOperationsFactory::createRetries($pdo, $clock);

foreach ($retries->claimDue() as $delivery) {
    $error = $mailer->sendOrderConfirmation($delivery->targetId); // Your own code: null, or an error code
    $next = $error === null ? null : $retries->afterFailure($delivery->attemptNo);

    $recorder->record(
        $delivery->channel,
        $delivery->operationType,
        $next->status ?? 'SENT',
        $delivery->attemptNo,
        targetType: $delivery->targetType,
        targetId: $delivery->targetId,
        metadata: $delivery->metadata,
        correlationId: $delivery->correlationId,
        deliveryId: $delivery->deliveryId,
        scheduledAt: $next?->scheduledAt,
        errorCode: $error,
    );
}
```

If you send the first attempt yourself, record its failure with `afterFailure(1)` in the same way, and the job takes over from there.

The next attempt gets the details of the last event that you recorded. So record all those that it needs again, as here the metadata and the correlation ID. Do the same for others that you use, such as the actor.

**Result:** A delivery gets up to five attempts, with waits of 1, 5, 15 and 60 minutes between them. `createRetries($pdo, $clock, [30, 120])` allows three. Several jobs can run at the same time, and only one of them gets a delivery while its claim lasts. `$retries->failedPermanently()` returns the deliveries that you should look at. To send one of them again, queue it under a new delivery ID. If you record a success under the old ID, it leaves the list.

**Boundary:** Do not iterate `claimDue()` inside a transaction, and do not send anything when it throws. Sending and recording must always take less time than `claimSeconds`, 10 minutes by default. After that, the attempt counts as failed, and another job can send the message again, so give your provider the delivery ID as idempotency key if it accepts one. When an error can never go away, such as an address that does not exist, record `FAILED_PERMANENT` and do not call `afterFailure()`. Do not record a failure after a success of the same attempt, such as one that a webhook has reported, because the message would be sent again. The message itself is not stored, so keep what you need to build it again. Keep events longer than all attempts take, because an archived event is not retried. The [Package Reference](../../EVENT_LOGGING_PACKAGE_REFERENCE.md#delivery-retries) has all rules.

## Archive and delete old events

An archive keeps the table of recent events small. This example is for AuditTrail, and the factories of the other domains have the same methods. In AuthoritativeAudit, the archiver [only moves events](#archive-authoritative-audit-events). Create the archive table from its file in the [schema index](../../schema/README.md#canonical-table-names) in the same database, and run the archiver regularly, such as once a day from cron:

```php
use Maatify\EventLogging\AuditTrail\Factory\AuditTrailFactory;

$archiver = AuditTrailFactory::createArchiver($pdo, $clock);

do {
    $result = $archiver->archive(olderThanDays: 90);
} while ($result->events > 0 && $result->hasMore);

$archiver->deleteArchived(olderThanDays: 730); // Deletes events permanently
```

To show archived events as well, create the reader with `includeArchive`:

```php
use Maatify\EventLogging\AuditTrail\Factory\AuditTrailFactory;

$auditTrail = AuditTrailFactory::createReader($pdo, includeArchive: true);
```

**Result:** Events older than 90 days are in the archive table, and the reader returns and counts the events of both tables as if they were in one. A reader without `includeArchive` sees only the recent ones, and is faster on a large archive.

If you do not need old events at all, call `$archiver->deleteWithoutArchiving(olderThanDays: 90)` instead. It needs no archive table.

**Boundary:** You decide how long events are kept, and your legal duties apply. The package has no default and never deletes an event by itself. Do not call the archiver inside a transaction. When you change a column of one table, change the other as well, or `archive()` throws. Use a reader with `includeArchive` for an export that can run at the same time as the archiver, because an event that is moved during the export disappears from the other reader.

### Choose how long to keep events

These periods are starting points and not rules. After this time, archive or delete the events. You can change a period at any time without a change of the tables:

| Domain | Days | Reason |
|---|---|---|
| AuthoritativeAudit | Never deleted by the package | Legal and compliance duties |
| AuditTrail | 90 | High volume |
| SecuritySignals | 180 | Security investigations |
| BehaviorTrace | 180 | Accountability |
| DiagnosticsTelemetry | 30 | Short technical value |
| DeliveryOperations | 180 | Disputes with providers |

When a person asks you to erase their data, prefer to anonymize the events of the five domains other than AuthoritativeAudit, and do not remove the history of AuthoritativeAudit. The package has no method for this. Use your own SQL to replace the IDs of the person, the IP address, the user agent and personal details in every other field, such as the metadata, the error message of DeliveryOperations and the referrer path of AuditTrail. Change the archive tables as well. Your legal duties depend on where you operate, so write down your own policy.

### Archive authoritative audit events

The archiver of AuthoritativeAudit has only `archive()`. It moves events from the log to `maa_event_logging_authoritative_audit_log_archive`:

```php
use Maatify\EventLogging\AuthoritativeAudit\Factory\AuthoritativeAuditFactory;

AuthoritativeAuditFactory::createArchiver($pdo, $clock)->archive(olderThanDays: 365);

$audit = AuthoritativeAuditFactory::createReader($pdo, includeArchive: true);
```

**Result:** Up to 10,000 old events are in the archive table, and the reader returns them together with those of the log. Repeat the call as above while more are left. The outbox still has every event.

**Boundary:** The package deletes no audit event. If the log is in another database, create the archive table there and pass its connection to both calls. If you rebuild the log, use the [statement for a log with an archive](../architecture/AUTHORITATIVE_AUDIT_PIPELINE.md#maintenance), or the reader returns archived events twice until `archive()` has removed them from the log again.

## Run the regular jobs

The package starts nothing by itself. Which jobs you need depends on what you use:

| You use | Run | How often |
|---|---|---|
| AuthoritativeAudit | The [outbox worker](#make-authoritative-audit-events-readable), or its events cannot be read | Every minute |
| Any other domain, for a long time | [Archive or delete old events](#archive-and-delete-old-events), or the tables grow without end | Once a day |
| Delivery retries | [Send what is due](#retry-failed-deliveries) with your own code | Every minute |

[Example 21](../../examples/21-cron.php) is a script for the first two. Copy it, use your own connection, choose the days for each domain, and remove the lines of domains whose tables you did not create. Then add its two lines to your crontab, with the path of your PHP, which `command -v php` shows. Leave out the first one if you do not use AuthoritativeAudit. Run your commands once by hand, without `> /dev/null`, to see that the paths are right. `old-events` then deletes at once:

```text
* * * * * /usr/bin/php -d display_errors=stderr /path/to/21-cron.php audit > /dev/null
30 3 * * * /usr/bin/php -d display_errors=stderr /path/to/21-cron.php old-events > /dev/null
```

**Result:** Audit events are readable about a minute after they were recorded, and events older than your periods are gone. A problem is written to the error output, and the exit status is then not 0.

**Boundary:** `old-events` deletes events permanently, except those of AuthoritativeAudit, which the package never deletes. To keep old events, [archive](#archive-and-delete-old-events) them instead. In DeliveryOperations, keep events longer than all attempts of a delivery take, because deleting an event of a delivery that still waits can end its retries. An old event there can also stay while [other events of its delivery](../../EVENT_LOGGING_PACKAGE_REFERENCE.md#archiving-and-retention) are still in the table. If cron itself stops, no job can tell you, so check `$worker->status()` from somewhere else as well.

## Use your own policy

A policy decides which actor types and severities a domain records and how large metadata may be, within the [fixed limits](../../EVENT_LOGGING_PACKAGE_REFERENCE.md#metadata-and-secrets). To change one rule, extend the default policy of the domain, as [example 12](../../examples/12-custom-policy.php) does. To replace all of them, implement its policy interface. Pass your policy to the domain factory:

```php
use Maatify\EventLogging\AuditTrail\Factory\AuditTrailFactory;

$auditTrail = AuditTrailFactory::create($pdo, $clock, $psrLogger, new MyAuditTrailPolicy());
```

An AuthoritativeAudit policy also decides whether a payload is safe. If you replace it, check the whole payload, including nested arrays.

**Result:** This recorder follows your rules. The other domains keep their default policies.

**Boundary:** A policy applies only to recording, and events are returned as they were stored. In BehaviorTrace and DiagnosticsTelemetry, make sure that the policy returns values that fit the columns, because the recorder does not shorten them.

## When something does not work

First pass a [PSR-3 logger](#notice-lost-events). Without it, the five domains other than AuthoritativeAudit lose an event without a trace.

| What you see | Cause | What to do |
|---|---|---|
| `PDOException` when you create the connection, such as `Access denied`, `Unknown database` or `Connection refused` | The data of the connection is wrong, or the database does not run | Check the host, port, database name, user and password in `new PDO(...)`. Try the same values with the `mysql` command |
| Nothing is stored, and there is no error | The recorder never throws, and you passed no logger | Pass a logger, and read what it receives |
| Nothing is stored, and the logger receives nothing | Your application rolled back the transaction in which it recorded the event | Record the event after the rollback, or outside the transaction. An AuthoritativeAudit event must disappear together with its change |
| `sqlstate` is `42S02`, or a message says that a table does not exist | The database of this connection has no tables of the package | Apply [`basic-tables.sql`](../../schema/basic-tables.sql) to it |
| `basic-tables.sql` says that a table already exists | At least one table is there already, and the command stopped at it | If the tables of a domain are still missing, apply [its own file](../../schema/README.md) |
| PHP says that there are too few arguments, or that one was not passed | A required argument is missing. AuditTrail needs `eventKey`, `actorType`, `actorId`, `entityType` and `entityId`, also for a search or a list. AuthoritativeAudit needs all eight, and does not take `correlationId` from the request data | Pass all of them. Only `actorId`, `entityId` and `targetId` can be `null`. If you have no correlation ID, create one, such as `bin2hex(random_bytes(16))` |
| An audit event was recorded, but the reader does not return it | The outbox worker has not copied it yet | [Run the worker](#make-authoritative-audit-events-readable), and set up its [cron job](#run-the-regular-jobs) |
| An audit event is rejected, because a key looks like the name of a secret | A key contains `password`, `secret` or `token`, even when its value is only a flag, as in `password_changed`, or a key names a one-time code or a session, or contains one of your [own secret keys](#add-your-own-secret-keys) | Leave the secret out. For other data, choose another key, such as `credentials_changed` |
| A value of the metadata is `[redacted]` | Its key contains `password`, `token`, `secret`, `key`, `authorization` or `cookie`, or names a one-time code or a session, so `keyword` counts too. Or it contains one of your [own secret keys](#add-your-own-secret-keys) | Choose another key, such as `search_text`, if the value is no secret |
| Creating the recorders fails with `Every extra secret key must be text with at least one letter or digit.` | An entry of `extraSecretKeys` is blank or no text, as in `['iban' => true]` | Pass a list of names, such as `['iban']` |
| A filter does not find an event that is there | The event has another spelling, such as a misspelled severity | Look at the event without the filter, and [record the listed values](#use-the-listed-values). The filter itself takes text and no enum |
| A request says that it has an ID without its type | AuditTrail and BehaviorTrace need both | Pass `entityType` with `entityId`, `actorType` with `actorId` and, in AuditTrail, `subjectType` with `subjectId` |
| The times differ from your clock | Events are returned in UTC | Convert the time for your screen, such as `$event->occurredAt->setTimezone(new DateTimeZone('Africa/Cairo'))` |

The Package Reference has the exact rules for [names of secrets](../../EVENT_LOGGING_PACKAGE_REFERENCE.md#metadata-and-secrets) and [every exception](../../EVENT_LOGGING_PACKAGE_REFERENCE.md#11-exceptions).
