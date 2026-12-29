<div align="center">

# Maatify Event Logging

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="https://www.maatify.dev/company-profile/maatify_logo_white.svg">
  <source media="(prefers-color-scheme: light)" srcset="https://www.maatify.dev/company-profile/maatify_logo_dark.svg">
  <img alt="Maatify.dev" src="https://www.maatify.dev/company-profile/maatify_logo_dark.svg">
</picture>

[![Status](https://img.shields.io/badge/Status-Release%20Candidate-blue)](CHANGELOG.md)
[![Version](https://img.shields.io/badge/Version-1.0.0--rc.1-blue)](https://packagist.org/packages/maatify/php-event-logging#v1.0.0-rc.1)
[![PHP](https://img.shields.io/badge/PHP-%5E8.4-8892BF)](composer.json)
[![License](https://img.shields.io/badge/License-Proprietary-green)](LICENSE)
[![PHPStan](https://img.shields.io/badge/PHPStan-Level%20Max-4E8CAE)](phpstan.neon)

[![Packagist](https://img.shields.io/badge/Packagist-maatify%2Fphp--event--logging-F28D1A)](https://packagist.org/packages/maatify/php-event-logging)
[![Monthly Downloads](https://img.shields.io/packagist/dm/maatify/php-event-logging?label=Monthly%20Downloads)](https://packagist.org/packages/maatify/php-event-logging/stats)
[![Total Downloads](https://img.shields.io/packagist/dt/maatify/php-event-logging?label=Total%20Downloads)](https://packagist.org/packages/maatify/php-event-logging/stats)
[![Maatify Ecosystem](https://img.shields.io/badge/Maatify-Ecosystem-blueviolet)](https://github.com/Maatify-ltd)
[![Install](https://img.shields.io/badge/composer%20require-maatify%2Fphp--event--logging%3A1.0.0--rc.1-informational)](#-installation)

[![Usage Guide](https://img.shields.io/badge/Usage-Guide-blue)](docs/guides/USAGE_GUIDE.md)
[![Examples](https://img.shields.io/badge/Examples-View-blue)](examples/)
[![Package Reference](https://img.shields.io/badge/Reference-Read-blue)](EVENT_LOGGING_PACKAGE_REFERENCE.md)
[![Changelog](https://img.shields.io/badge/Changelog-View-blue)](CHANGELOG.md)
[![Security Policy](https://img.shields.io/badge/Security-Policy-blue)](SECURITY.md)
[![Contributing Guide](https://img.shields.io/badge/Contributing-Guide-blue)](CONTRIBUTING.md)

**Release:** `1.0.0-rc.1`, a release candidate of the first version, published on [Packagist](https://packagist.org/packages/maatify/php-event-logging) on 2026-12-29. It is not a Stable release.

`maatify/php-event-logging` is a framework-agnostic PHP library. It records events in six separate logging domains, stores them in MySQL or MariaDB and reads them back for administrators, exports and investigations.

</div>

---

## 🚀 Key Features

* **Six separate domains**, each with its own recorder, tables and rules.
* **Fail-closed authoritative audit**: the audit event and the change it describes are stored together or not at all.
* **Fail-open recording in the other domains**: a logging problem never interrupts the host and can be reported to a PSR-3 logger.
* **Two ways to read**: numbered pages with totals, and cursors for sequential work.
* **Reports for dashboards**: totals, most frequent values, and counts for each hour, day, week or month in your time zone.
* **No framework required**: use the factories, optional container definitions or your own wiring.

---

## 📋 Requirements

* PHP `^8.4`, verified on 8.4, 8.5 and 8.6
* `ext-json`, `ext-mbstring`, `ext-pdo` and `ext-pdo_mysql`
* MySQL 8.0 or later, verified on 8.0 and 8.4, or MariaDB 11.4 or later, verified on 11.4, 11.8 and 12.3, with a `PDO` connection that uses `utf8mb4` and [strict SQL mode](EVENT_LOGGING_PACKAGE_REFERENCE.md#12-database-schema)

Composer also installs these libraries, with the versions in [`composer.json`](composer.json):

* `maatify/exceptions`
* `maatify/php-persistence`
* `maatify/shared-common`
* `psr/log`
* `ramsey/uuid`

---

## 📦 Installation

To install this version in your application:

```bash
composer require maatify/php-event-logging:1.0.0-rc.1
```

A release candidate can still change before `1.0.0`, so test it before you store production data.

The package is proprietary. The [license](#-license) is free, but you need written authorization before you use the package.

To try it without an application, follow the [quick start](docs/guides/USAGE_GUIDE.md#quick-start). It leads from the repository to a first event on your screen, with a complete script to copy. If you get stuck, see [when something does not work](docs/guides/USAGE_GUIDE.md#when-something-does-not-work).

[`schema/basic-tables.sql`](schema/basic-tables.sql) creates the tables of all domains, and [separate files](schema/README.md) create those of single domains. The package does not run migrations.

---

## 📖 Quick Usage

The host supplies the database connection, a clock and, optionally, a PSR-3 logger:

```php
use Maatify\EventLogging\Factory\EventLoggingProviderFactory;
use Maatify\SharedCommon\Infrastructure\SystemClock;

$provider = EventLoggingProviderFactory::createDefault(
    $pdo,
    new SystemClock(new DateTimeZone('UTC')),
    $psrLogger,
);

$provider->auditTrail()->record(
    eventKey: 'customer.view',
    actorType: 'admin',
    actorId: 123,
    entityType: 'customer',
    entityId: 456,
);
```

Reading is separate and needs only a connection:

```php
use Maatify\EventLogging\AuditTrail\Criteria\AuditTrailAdminQueryRequestDTO;
use Maatify\EventLogging\Factory\EventLoggingProviderFactory;

$events = EventLoggingProviderFactory::createReader($pdo);

$page = $events->auditTrail()->paginate(new AuditTrailAdminQueryRequestDTO(
    entityType: 'customer',
    entityId: 456,
    page: 1,
));
```

The [Usage Guide](docs/guides/USAGE_GUIDE.md) continues with authoritative audit events and their worker, request data shared by several events, reading, reports, endpoints for administrators, delivery retries, archiving, containers and custom policies. The [examples](examples/) are scripts that you can run, and [their introduction](examples/README.md) says how.

---

## 🧩 Public Runtime API

| Domain | Records | Recorder |
|---|---|---|
| AuthoritativeAudit | Security and governance changes | `AuthoritativeAuditRecorder` |
| AuditTrail | Who viewed, searched or exported which data | `AuditTrailRecorder` |
| SecuritySignals | Suspicious or denied activity | `SecuritySignalsRecorder` |
| BehaviorTrace | Operational changes | `BehaviorTraceRecorder` |
| DiagnosticsTelemetry | Technical conditions | `DiagnosticsTelemetryRecorder` |
| DeliveryOperations | The states of notifications, jobs and webhooks | `DeliveryOperationsRecorder` |

* **Record:** `record()` or `recordCommand()` on a recorder. `EventLoggingProvider` gives access to all six.
* **Read pages:** `paginate()` on a `{Domain}Reader`, with filters and totals. `EventReadingProvider` gives access to all six readers.
* **Read large amounts of events:** `find()` on a reader, newest first, and `read()`, oldest first.
* **Count events for reports:** `summarize()` and `trend()` on every reader.
* **Make authoritative audit events readable:** `run()` on `AuthoritativeAuditOutboxWorker`, which the host calls regularly.
* **Try failed deliveries again:** `claimDue()` on `DeliveryOperationsRetries`, which the host calls regularly. The host sends.
* **Archive and delete old events:** `AuditTrailArchiver`, `SecuritySignalsArchiver`, `BehaviorTraceArchiver`, `DiagnosticsTelemetryArchiver` and `DeliveryOperationsArchiver`, which the host calls regularly with its own retention period. `AuthoritativeAuditArchiver` only moves events and deletes none.
* **Construct:** `EventLoggingProviderFactory`, one factory per domain, or `EventLoggingBindings::definitions()` for a container.
* **Customize:** one policy interface per domain.

The [Package Reference](EVENT_LOGGING_PACKAGE_REFERENCE.md) has the complete inventory and contract.

---

## ⚠️ Critical Runtime Behavior

* **AuthoritativeAudit throws when it cannot store an event.** Record on the same `PDO` connection and inside the transaction of the change, and roll back on failure. Recording never starts, commits or rolls back a transaction.
* **The other recorders never throw,** except PHP's own `TypeError` for an argument of the wrong type. Without a PSR-3 logger, a lost event leaves no trace.
* **Reads throw on failure.** A database failure or an invalid stored row raises the domain's storage exception. Other failures have other types, which the [Package Reference](EVENT_LOGGING_PACKAGE_REFERENCE.md#11-exceptions) lists. Every exception class of the package implements `EventLoggingExceptionInterface`.
* **Exceptions of your own policy, clock or writer are not wrapped.** They reach you unchanged from AuthoritativeAudit recording.
* **Cursor reads are not exactly-once delivery.** An event that is stored late can lie behind the cursor and be missed. The [Usage Guide](docs/guides/USAGE_GUIDE.md#read-while-events-are-being-written) explains how to handle this.
* **Authoritative audit events are readable only after the outbox worker has run.** The recorder writes to an outbox table, and the read methods use a log table. Run the [worker](docs/guides/USAGE_GUIDE.md#make-authoritative-audit-events-readable) regularly, such as from cron.
* **Do not pass secrets.** The package recognizes them only by the name of an array key. You can [add your own names](docs/guides/USAGE_GUIDE.md#add-your-own-secret-keys).

---

## 📚 Documentation

* [Usage Guide](docs/guides/USAGE_GUIDE.md)
* [Upgrade from `maatify/event-logging` 1.0.0](docs/guides/UPGRADE_FROM_EVENT_LOGGING_1.0.md)
* [Examples](examples/)
* [Package Reference](EVENT_LOGGING_PACKAGE_REFERENCE.md)
* [Schema index](schema/README.md)
* [Changelog](CHANGELOG.md)
* [Security Policy](SECURITY.md)
* [Contributing Guide](CONTRIBUTING.md)

---

## ✅ Quality Status

* PHPStan at level `max`
* Unit, Regression and MySQL Integration tests on PHP 8.4, 8.5 and 8.6, and MariaDB Integration tests on PHP 8.4
* A Consumer Verification Harness that installs the package and runs every example

[Testing Strategy](TESTING_STRATEGY.md) lists every quality gate.

---

## 🪪 License

This package is proprietary. Obtain written authorization before use by
requesting a free license from [support@maatify.dev](mailto:support@maatify.dev).
Include your organization name, if applicable, and an email address for the person who should
receive security advisories and critical update notices. Maatify Ltd. uses those
details to administer licenses and send those notices. See [LICENSE](LICENSE)
for the terms.

---

## 👤 Author

Engineered by **Mohamed Abdulalim** ([@megyptm](https://github.com/megyptm))<br>
Backend Lead & Technical Architect<br>
[https://www.maatify.dev](https://www.maatify.dev)

---

<div align="center">

[Built with ❤️ by Maatify.dev — Unified Ecosystem for Modern PHP Libraries](https://www.maatify.dev)

</div>
