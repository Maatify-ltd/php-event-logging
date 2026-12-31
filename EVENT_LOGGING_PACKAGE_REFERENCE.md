# Event Logging Package Reference

This is the only canonical reference for the public API and behavior of `maatify/php-event-logging`. The [Usage Guide](docs/guides/USAGE_GUIDE.md) shows how to use it, and `composer.json` owns the package metadata and version constraints.

## 1. Package status

This is the reference of `1.0.0-rc.1`, a release candidate. It was published on [Packagist](https://packagist.org/packages/maatify/php-event-logging) on 2026-12-29, and it is not a Stable release. Packagist shows the published versions. Until the first Stable release, any contract may change or be removed, also between RC versions, as [EL-DEC-008](docs/decisions/EL-DEC-008-PRE-STABLE-CONTRACT-FREEDOM.md) states. `maatify/event-logging` `v1.0.0` is the package's predecessor and not a compatibility target.

The package is a framework-agnostic library. It records events in six separate logging domains, stores them in MySQL or MariaDB and reads them back. Where this document says MySQL, it also means MariaDB, unless it names a difference. The host supplies the database connection, the clock, the identifiers and, optionally, a PSR-3 logger.

## 2. Runtime dependencies

`composer.json` declares the versions. Each dependency has one purpose here:

| Dependency | Purpose |
|---|---|
| `ext-json`, `ext-mbstring`, `ext-pdo`, `ext-pdo_mysql` | Metadata encoding, text limits in characters, access to MySQL or MariaDB |
| `maatify/exceptions` | Base classes of the package exceptions |
| `maatify/php-persistence` | Admin Query pagination, and the transactions of the outbox worker, the archivers and the delivery retries. [EL-DEC-024](docs/decisions/EL-DEC-024-TRANSACTION-RETRIES-AND-ARCHIVE-READS.md) names what the package adds to both |
| `maatify/shared-common` | `ClockInterface` and `SystemClock` |
| `psr/log` | The optional fallback logger |
| `ramsey/uuid` | Event IDs (UUID version 4) |

Classes of `maatify/php-persistence` do not appear in the public signatures of this package.

## 3. Public Runtime API inventory

### Source topology

```text
Source Topology: Multi Capability

Capabilities:
- AuthoritativeAudit
- AuditTrail
- SecuritySignals
- BehaviorTrace
- DiagnosticsTelemetry
- DeliveryOperations
```

[EL-DEC-002](docs/decisions/EL-DEC-002-MULTI-CAPABILITY-SOURCE-TOPOLOGY.md) records this choice. This document calls each capability a logging domain.

### Package-wide classes

| Class under `Maatify\EventLogging\` | Purpose |
|---|---|
| `Factory\EventLoggingProviderFactory` | Builds the two providers |
| `Facade\EventLoggingProvider` | Gives access to the six recorders |
| `Facade\EventReadingProvider` | Gives access to the six readers |
| `Adapter\EventLoggingBindings` | Optional container definitions |
| `Common\DTO\ActorCountDTO` | Number of events of one actor in a [report](#reports) |
| `Common\DTO\RetentionRunResultDTO` | Result of a run that [moves or deletes old events](#archiving-and-retention) |
| `Common\DTO\TrendPointDTO` | Number of events in one period of a trend |
| `Common\DTO\ValueCountDTO` | Number of events with one value in a report |
| `Common\Enum\TrendIntervalEnum` | Length of the periods of a trend |
| `Common\MetadataSanitizer` | Redacts array values by the name of their key |
| `Common\RequestContext` | Request data that several events share |
| `Common\UrlSanitizer` | Redacts credentials and sensitive values in URLs and paths |
| `Exception\EventLoggingExceptionInterface` | Implemented by every exception class of this package |

### Domain classes

Each domain has its own namespace, `Maatify\EventLogging\{Domain}\`.

#### AuthoritativeAudit

| Namespace | Public types |
|---|---|
| `Factory` | `AuthoritativeAuditFactory` |
| `Command` | `RecordAuthoritativeAuditCommand` |
| `Service` | `AuthoritativeAuditArchiver`, `AuthoritativeAuditDefaultPolicy`, `AuthoritativeAuditOutboxWorker`, `AuthoritativeAuditPolicyInterface`, `AuthoritativeAuditReader`, `AuthoritativeAuditRecorder` |
| `Repository` | `AuthoritativeAuditAdminQueryInterface`, `AuthoritativeAuditOutboxWriterInterface`, `AuthoritativeAuditQueryInterface`, `AuthoritativeAuditReportInterface` |
| `Repository\Mysql` | `AuthoritativeAuditAdminQueryMysqlRepository`, `AuthoritativeAuditOutboxWriterMysqlRepository`, `AuthoritativeAuditQueryMysqlRepository`, `AuthoritativeAuditReportMysqlRepository` |
| `Criteria` | `AuthoritativeAuditAdminQueryRequestDTO`, `AuthoritativeAuditCursorDTO`, `AuthoritativeAuditQueryDTO` |
| `DTO` | `AuthoritativeAuditAdminPageResultDTO`, `AuthoritativeAuditOutboxRunResultDTO`, `AuthoritativeAuditOutboxStatusDTO`, `AuthoritativeAuditOutboxWriteDTO`, `AuthoritativeAuditSummaryDTO`, `AuthoritativeAuditViewDTO` |
| `Enum` | `AuthoritativeAuditActorTypeInterface`, `AuthoritativeAuditRiskLevelEnum` |
| `Exception` | `AuthoritativeAuditAdminQueryExecutionException`, `AuthoritativeAuditAdminQueryInvalidArgumentException`, `AuthoritativeAuditInvalidArgumentException`, `AuthoritativeAuditStorageException` |

#### AuditTrail

| Namespace | Public types |
|---|---|
| `Factory` | `AuditTrailFactory` |
| `Command` | `RecordAuditTrailCommand` |
| `Service` | `AuditTrailArchiver`, `AuditTrailDefaultPolicy`, `AuditTrailPolicyInterface`, `AuditTrailReader`, `AuditTrailRecorder` |
| `Repository` | `AuditTrailAdminQueryInterface`, `AuditTrailQueryInterface`, `AuditTrailReportInterface`, `AuditTrailWriterInterface` |
| `Repository\Mysql` | `AuditTrailAdminQueryMysqlRepository`, `AuditTrailQueryMysqlRepository`, `AuditTrailReportMysqlRepository`, `AuditTrailWriterMysqlRepository` |
| `Criteria` | `AuditTrailAdminQueryRequestDTO`, `AuditTrailCursorDTO`, `AuditTrailQueryDTO` |
| `DTO` | `AuditTrailAdminPageResultDTO`, `AuditTrailRecordDTO`, `AuditTrailSummaryDTO`, `AuditTrailViewDTO` |
| `Enum` | `AuditTrailActorTypeEnum` |
| `Exception` | `AuditTrailAdminQueryExecutionException`, `AuditTrailAdminQueryInvalidArgumentException`, `AuditTrailInvalidArgumentException`, `AuditTrailStorageException` |

#### SecuritySignals

| Namespace | Public types |
|---|---|
| `Factory` | `SecuritySignalsFactory` |
| `Command` | `RecordSecuritySignalCommand` |
| `Service` | `SecuritySignalsArchiver`, `SecuritySignalsDefaultPolicy`, `SecuritySignalsPolicyInterface`, `SecuritySignalsReader`, `SecuritySignalsRecorder` |
| `Repository` | `SecuritySignalsAdminQueryInterface`, `SecuritySignalsQueryInterface`, `SecuritySignalsReportInterface`, `SecuritySignalsWriterInterface` |
| `Repository\Mysql` | `SecuritySignalsAdminQueryMysqlRepository`, `SecuritySignalsQueryMysqlRepository`, `SecuritySignalsReportMysqlRepository`, `SecuritySignalsWriterMysqlRepository` |
| `Criteria` | `SecuritySignalsAdminQueryRequestDTO`, `SecuritySignalsCursorDTO`, `SecuritySignalsQueryDTO` |
| `DTO` | `SecuritySignalRecordDTO`, `SecuritySignalsAdminPageResultDTO`, `SecuritySignalsSummaryDTO`, `SecuritySignalsViewDTO` |
| `Enum` | `SecuritySignalActorTypeEnum`, `SecuritySignalSeverityEnum` |
| `Exception` | `SecuritySignalsAdminQueryExecutionException`, `SecuritySignalsAdminQueryInvalidArgumentException`, `SecuritySignalsInvalidArgumentException`, `SecuritySignalsStorageException` |

#### BehaviorTrace

| Namespace | Public types |
|---|---|
| `Factory` | `BehaviorTraceFactory` |
| `Command` | `RecordBehaviorTraceCommand` |
| `Service` | `BehaviorTraceArchiver`, `BehaviorTraceDefaultPolicy`, `BehaviorTracePolicyInterface`, `BehaviorTraceReader`, `BehaviorTraceRecorder` |
| `Repository` | `BehaviorTraceAdminQueryInterface`, `BehaviorTraceQueryInterface`, `BehaviorTraceReportInterface`, `BehaviorTraceWriterInterface` |
| `Repository\Mysql` | `BehaviorTraceAdminQueryMysqlRepository`, `BehaviorTraceQueryMysqlRepository`, `BehaviorTraceReportMysqlRepository`, `BehaviorTraceWriterMysqlRepository` |
| `Criteria` | `BehaviorTraceAdminQueryRequestDTO`, `BehaviorTraceCursorDTO`, `BehaviorTraceQueryDTO` |
| `DTO` | `BehaviorTraceAdminPageResultDTO`, `BehaviorTraceRecordDTO`, `BehaviorTraceSummaryDTO`, `BehaviorTraceViewDTO` |
| `Enum` | `BehaviorTraceActorTypeEnum`, `BehaviorTraceActorTypeInterface` |
| `Exception` | `BehaviorTraceAdminQueryExecutionException`, `BehaviorTraceAdminQueryInvalidArgumentException`, `BehaviorTraceInvalidArgumentException`, `BehaviorTraceStorageException` |

#### DiagnosticsTelemetry

| Namespace | Public types |
|---|---|
| `Factory` | `DiagnosticsTelemetryFactory` |
| `Command` | `RecordDiagnosticsTelemetryCommand` |
| `Service` | `DiagnosticsTelemetryArchiver`, `DiagnosticsTelemetryDefaultPolicy`, `DiagnosticsTelemetryPolicyInterface`, `DiagnosticsTelemetryReader`, `DiagnosticsTelemetryRecorder` |
| `Repository` | `DiagnosticsTelemetryAdminQueryInterface`, `DiagnosticsTelemetryQueryInterface`, `DiagnosticsTelemetryReportInterface`, `DiagnosticsTelemetryWriterInterface` |
| `Repository\Mysql` | `DiagnosticsTelemetryAdminQueryMysqlRepository`, `DiagnosticsTelemetryQueryMysqlRepository`, `DiagnosticsTelemetryReportMysqlRepository`, `DiagnosticsTelemetryWriterMysqlRepository` |
| `Criteria` | `DiagnosticsTelemetryAdminQueryRequestDTO`, `DiagnosticsTelemetryCursorDTO`, `DiagnosticsTelemetryQueryDTO` |
| `DTO` | `DiagnosticsTelemetryAdminPageResultDTO`, `DiagnosticsTelemetryEventKeyCountDTO`, `DiagnosticsTelemetryRecordDTO`, `DiagnosticsTelemetrySummaryDTO`, `DiagnosticsTelemetryViewDTO` |
| `Enum` | `DiagnosticsTelemetryActorTypeEnum`, `DiagnosticsTelemetryActorTypeInterface`, `DiagnosticsTelemetrySeverityEnum`, `DiagnosticsTelemetrySeverityInterface` |
| `Exception` | `DiagnosticsTelemetryAdminQueryExecutionException`, `DiagnosticsTelemetryAdminQueryInvalidArgumentException`, `DiagnosticsTelemetryInvalidArgumentException`, `DiagnosticsTelemetryStorageException` |

#### DeliveryOperations

| Namespace | Public types |
|---|---|
| `Factory` | `DeliveryOperationsFactory` |
| `Command` | `RecordDeliveryOperationCommand` |
| `Service` | `DeliveryOperationsArchiver`, `DeliveryOperationsDefaultPolicy`, `DeliveryOperationsPolicyInterface`, `DeliveryOperationsReader`, `DeliveryOperationsRecorder`, `DeliveryOperationsRetries` |
| `Repository` | `DeliveryOperationsAdminQueryInterface`, `DeliveryOperationsQueryInterface`, `DeliveryOperationsReportInterface`, `DeliveryOperationsWriterInterface` |
| `Repository\Mysql` | `DeliveryOperationsAdminQueryMysqlRepository`, `DeliveryOperationsQueryMysqlRepository`, `DeliveryOperationsReportMysqlRepository`, `DeliveryOperationsWriterMysqlRepository` |
| `Criteria` | `DeliveryOperationsAdminQueryRequestDTO`, `DeliveryOperationsCursorDTO`, `DeliveryOperationsQueryDTO` |
| `DTO` | `DeliveryOperationRecordDTO`, `DeliveryOperationsAdminPageResultDTO`, `DeliveryOperationsChannelStatusCountDTO`, `DeliveryOperationsProviderStatusCountDTO`, `DeliveryOperationsRetryDTO`, `DeliveryOperationsSummaryDTO`, `DeliveryOperationsViewDTO` |
| `Enum` | `DeliveryActorTypeInterface`, `DeliveryChannelEnum`, `DeliveryOperationTypeEnum`, `DeliveryStatusEnum` |
| `Exception` | `DeliveryOperationsAdminQueryExecutionException`, `DeliveryOperationsAdminQueryInvalidArgumentException`, `DeliveryOperationsInvalidArgumentException`, `DeliveryOperationsStorageException` |

### URL and metadata sanitizers

The recorders call the sanitizers where section 6 says so. The host can also call them directly:

| Method | Result |
|---|---|
| `MetadataSanitizer::sanitize(array $metadata, ?array $sensitiveKeys = null)` | The array with `[redacted]` in place of every value whose key is sensitive, including keys of nested arrays. By default, these are the keys that the [five fail-open domains](#metadata-and-secrets) redact. The given array does not change. Throws `JsonException` when the arrays have more than 31 nested levels, as an array that contains itself always has, or more than 100,000 values. What is under a redacted key or in an object is not examined and does not count |
| `UrlSanitizer::sanitize(string $url, ?array $sensitiveKeys = null)` | The URL without its fragment. Credentials and the values of sensitive query keys, including nested keys, become `[redacted]`. The rules for credentials are below. A key also matches with `_` in place of every dot, space and `[`, because PHP can turn them into it. Parameters end at `&` and at the characters of PHP's `arg_separator.input`, and are joined with `&`. The other parameters stay in their order, repeated ones included, and the query is encoded again. The rest of the path is not changed. A URL that cannot be parsed becomes `[redacted]` |
| `UrlSanitizer::sanitizePath(string $url, ?array $sensitiveKeys = null)` | Only the path. The segment after a marker segment becomes `[redacted]`, and so do the credentials of a URL inside the path. Text in front of a URL can make all of it a path, and its host then stays |

- Both URL methods look for `token`, `secret`, `password`, `key` and `signature` by default, and for the [names of one-time codes and session secrets](#names-of-one-time-codes-and-session-secrets) as a query key, a part of a nested one, or a whole path segment. They return `[redacted]` for a URL that PHP cannot parse, and remove blanks and control characters around the URL.
- Credentials are the text between `://` and the last `@` before the next `/`, `?` or `#`. They and this `@` become `[redacted]@`. The URL can follow other text, or be in the path or the query of another one. In text such as `https://h or a@b`, all of `h or a` is therefore redacted. Without a scheme, `//` counts only at the start of the URL, or of the name or value of a parameter, also after blanks.
- All these characters can be percent-encoded, but the two slashes in the same way. A `/`, `?` or `#` that is encoded more often than these slashes is part of a password. Names inside credentials do not redact the value or segment after them. Parameters are searched as they are written and again after decoding, so there the slashes can differ. An unencoded `&` always ends a parameter, so it cannot be part of credentials there.
- A list in `$sensitiveKeys` replaces all these defaults, and null, its default value, uses them. An empty list redacts no key.
- All matching ignores letter case. `sanitize()` finds a listed part anywhere in a key, so `monkey` contains `key`. `sanitizePath()` finds a listed marker only as a whole word between `-`, `_`, `.` and the ends of a segment: `/reset-token/abc` becomes `/reset-token/[redacted]`, but `/tokens/abc` stays as it is.
- Only the one segment after a marker is redacted. A secret elsewhere in a path, under another key or in free text is not recognized.

### Internal classes

A type marked `@internal` is not public API, and its signature can change in any release. This covers every class in `{Domain}\Builder` and `{Domain}\Mapper`, `Exception\RowHydrationException`, `Exception\ArchiveTableException`, `AuthoritativeAuditOutboxQueueInterface`, `DeliveryOperationsRetryInterface` and every `{Domain}ArchiveInterface` with their MySQL classes, and everything in `Common` that the table of [package-wide classes](#package-wide-classes) does not list. Because these interfaces are internal, so are the constructors of `AuthoritativeAuditOutboxWorker`, `DeliveryOperationsRetries` and every `{Domain}Archiver`.

The other MySQL classes in `Repository\Mysql` are public so that the host can construct them in its composition root. Application code should depend on the interfaces in `Repository`.

## 4. Logging domains

| Domain | Records | When recording fails | Tables |
|---|---|---|---|
| AuthoritativeAudit | Security and governance changes, such as role assignments | Throws | `maa_event_logging_authoritative_audit_outbox`, `maa_event_logging_authoritative_audit_pending`, `maa_event_logging_authoritative_audit_log`, and optionally `maa_event_logging_authoritative_audit_log_archive` |
| AuditTrail | Who viewed, searched or exported which data | Reports and returns | `maa_event_logging_audit_trail`, and optionally `maa_event_logging_audit_trail_archive` |
| SecuritySignals | Suspicious or denied activity, such as failed logins | Reports and returns | `maa_event_logging_security_signals`, and optionally `maa_event_logging_security_signals_archive` |
| BehaviorTrace | Operational changes: create, update and delete | Reports and returns | `maa_event_logging_behavior_trace`, and optionally `maa_event_logging_behavior_trace_archive` |
| DiagnosticsTelemetry | Technical conditions, such as errors and slow operations | Reports and returns | `maa_event_logging_diagnostics_telemetry`, and optionally `maa_event_logging_diagnostics_telemetry_archive` |
| DeliveryOperations | The states of asynchronous work: notifications, jobs and webhooks | Reports and returns | `maa_event_logging_delivery_operations`, and optionally `maa_event_logging_delivery_operations_archive` |

The host chooses the domain. No class routes an event by a domain name, and no domain writes to another domain's tables.

## 5. Construction

| Entry point | Result |
|---|---|
| `EventLoggingProviderFactory::createDefault(PDO $pdo, ClockInterface $clock, ?LoggerInterface $psrLogger = null, array $extraSecretKeys = [])` | A provider with MySQL storage and default policies |
| `{Domain}Factory::create(PDO $pdo, ClockInterface $clock, ?LoggerInterface $psrLogger = null, ?{Domain}PolicyInterface $policy = null, array $extraSecretKeys = [])` | One recorder. `AuthoritativeAuditFactory::create()` has no logger parameter |
| `EventLoggingProviderFactory::createReader(PDO $pdo)` | A provider of the six [readers](#readers) with MySQL storage |
| `{Domain}Factory::createReader(PDO $pdo, bool $includeArchive = false)` | One reader. `$includeArchive` adds the [archived events](#archiving-and-retention) |
| `{Domain}Factory::createArchiver(PDO $pdo, ClockInterface $clock)` | The [archiver](#archiving-and-retention) of the domain |
| `AuthoritativeAuditFactory::createOutboxWorker(PDO $pdo, ClockInterface $clock, ?PDO $logPdo = null, int $maxAttempts = 10)` | The [outbox worker](#outbox-worker) |
| `DeliveryOperationsFactory::createRetries(PDO $pdo, ClockInterface $clock, array $waits = [60, 300, 900, 3600])` | The [delivery retries](#delivery-retries) |
| `EventLoggingBindings::definitions(array $extraSecretKeys = [])` | One closure per service, for a dependency injection container |
| The constructor of the domain's MySQL writer in `Repository\Mysql`, with `PDO $pdo` as its only parameter | The writer alone, for a host that creates the recorder itself |
| The constructors of the domain's other public MySQL classes in `Repository\Mysql`, with `PDO $pdo, bool $includeArchive = false` | The implementation of one interface for reading alone, for a host that creates the [reader](#readers) itself |
| `new {Domain}Recorder({Domain}WriterInterface $writer, ClockInterface $clock, ?LoggerInterface $fallbackLogger = null, ?{Domain}PolicyInterface $policy = null, array $extraSecretKeys = [])` | One recorder with a storage implementation chosen by the host. In AuthoritativeAudit, the writer is an `AuthoritativeAuditOutboxWriterInterface`, and there is no logger parameter |
| `new EventLoggingProvider(…)`, `new EventReadingProvider(…)` | A provider of six recorders or readers that the host created, in the order of the accessors below. The parameters have the names of the accessors |

`$extraSecretKeys` adds [names of secrets](#extra-secret-keys) of the host. It is the last parameter of the recorder constructors too.

The accessors of both providers are `authoritativeAudit()`, `auditTrail()`, `securitySignals()`, `behaviorTrace()`, `diagnosticsTelemetry()` and `deliveryOperations()`.

`EventLoggingBindings::definitions()` covers both providers, the six recorders, the six readers, the outbox worker and the delivery retries with their default settings, the six archivers, and the cursor query, Admin Query and [report](#reports) interfaces of the six domains. All of them use the one `PDO` of the container. The readers use the interface entries of the container, and the reading provider uses its reader entries, so an entry that the host replaces takes effect in both. The readers do not include archived events. A host that wants them replaces the entry of the reader with that of the domain's factory, such as `AuditTrailFactory::createReader($pdo, includeArchive: true)`. The container must provide `PDO` and `Maatify\SharedCommon\Contracts\ClockInterface`. It may lack `Psr\Log\LoggerInterface` when its `has()` method reports that; a container without `has()` is always asked for the logger. An entry that is not a `LoggerInterface`, such as null, counts as a missing logger, without an error. Exceptions of the container reach the host unchanged. A closure that receives anything without a `get()` method throws `LogicException`.

### Readers

A host reads the events of a domain through its `{Domain}Reader`:

| Method | Use |
|---|---|
| `paginate({Domain}AdminQueryRequestDTO $request)` | The normal way to read: numbered pages with filters and totals. See [Admin Query](#9-admin-query) |
| `find({Domain}QueryDTO $query)` | Large amounts of events, newest first. See [cursor reads](#8-cursor-reads) |
| `read(?{Domain}CursorDTO $cursor = null, int $limit = 100)` | Large amounts of events, oldest first. See [cursor reads](#8-cursor-reads) |
| `summarize()` and `trend()` | Counts for dashboards. See [reports](#reports) |

A reader implements `{Domain}AdminQueryInterface`, `{Domain}QueryInterface` and `{Domain}ReportInterface`. Its constructor takes one implementation of each, in this order, and it passes every call to them. Results and exceptions are therefore those of the interfaces. Only the default of `$cursor` is an addition.

Recording and reading are separate, so `EventLoggingProvider` gives no access to stored events, and a reader can use another connection, such as one to a read replica.

## 6. Recording

Every recorder has two methods with the same behavior: `record()` takes separate arguments, and `recordCommand()` takes the domain's command object. The recorder assigns the event ID and takes the event time from the clock.

### Argument order

`record()` and the command constructor of a domain take the same arguments in the same order. Every domain follows one order and leaves out what it does not have:

1. what happened: `action`, `eventKey` or `signalType`, then `severity` or `riskLevel`. In DeliveryOperations: `channel`, `operationType`, `status`, `attemptNo`;
2. the actor: `actorType`, `actorId`;
3. the entity or target: its type, then its ID. In AuditTrail, `subjectType` and `subjectId` follow;
4. `metadata`, or `payload` in AuthoritativeAudit;
5. the request: `correlationId`, `requestId`, `routeName`, `ipAddress`, `userAgent`;
6. the other fields of the domain: the referrer in AuditTrail, `durationMs` in DiagnosticsTelemetry, and `deliveryId`, the dates, the provider and the error in DeliveryOperations.

### Arguments of `record()`

The arguments of each domain, in their order. The command constructor has the same ones:

| Domain | Required | Optional |
|---|---|---|
| AuthoritativeAudit | `action`, `riskLevel`, `actorType`, `actorId`, `targetType`, `targetId`, `payload`, `correlationId` | None |
| AuditTrail | `eventKey`, `actorType`, `actorId`, `entityType`, `entityId` | `subjectType`, `subjectId`, `metadata`, `correlationId`, `requestId`, `routeName`, `ipAddress`, `userAgent`, `referrerRouteName`, `referrerPath`, `referrerHost` |
| SecuritySignals | `signalType`, `severity`, `actorType` | `actorId`, `metadata`, `correlationId`, `requestId`, `routeName`, `ipAddress`, `userAgent` |
| BehaviorTrace | `action`, `actorType` | `actorId`, `entityType`, `entityId`, `metadata`, `correlationId`, `requestId`, `routeName`, `ipAddress`, `userAgent` |
| DiagnosticsTelemetry | `eventKey`, `severity`, `actorType` | `actorId`, `metadata`, `correlationId`, `requestId`, `routeName`, `ipAddress`, `userAgent`, `durationMs` |
| DeliveryOperations | `channel`, `operationType`, `status` | `attemptNo`, `actorType`, `actorId`, `targetType`, `targetId`, `metadata`, `correlationId`, `requestId`, `deliveryId`, `scheduledAt`, `completedAt`, `provider`, `providerMessageId`, `errorCode`, `errorMessage` |

- `actorId`, `entityId` and `targetId` can be null also where they are required, for an event without this ID. An ID is an integer or text. The other arguments are text, except those named here.
- `metadata` and `payload` are arrays. `scheduledAt` and `completedAt` are `DateTimeImmutable`. `attemptNo` and `durationMs` are integers. An optional argument is null by default, and `attemptNo` is 0.
- `riskLevel`, `channel`, `operationType`, `status`, and the `severity` and `actorType` of SecuritySignals and the `actorType` of AuditTrail also accept their [enum](#enum-values). The actor types of the other four domains, and the `severity` of DiagnosticsTelemetry, also accept an object of the domain's [interface](#13-extension-points). The enums of BehaviorTrace and DiagnosticsTelemetry are such objects.
- `correlationId` connects the events of one operation, also across domains. The host creates it. `requestId` identifies one request.
- In DeliveryOperations, `deliveryId` is the same for all events of one delivery, and the [retries](#delivery-retries) need it. `scheduledAt` is when the delivery is due, and `completedAt` when it ended. `provider` is the service that delivers, and `providerMessageId` its own ID for the message. `errorCode` and `errorMessage` say why an attempt failed.

### Request context

`withRequestContext(RequestContext $context)` of the provider and of the five fail-open recorders returns a copy that adds request data to its events. The original does not change. All values of a `RequestContext` are optional:

| Values | Domains that store them |
|---|---|
| `correlationId`, `requestId` | All five |
| `routeName`, `ipAddress`, `userAgent` | AuditTrail, SecuritySignals, BehaviorTrace, DiagnosticsTelemetry |
| `referrerRouteName`, `referrerPath`, `referrerHost` | AuditTrail |

- `record()` and `recordCommand()` use a value of the context when the event has null for it. Every other value of the event wins, also an empty text.
- The values are cut, repaired and sanitized like those of an event, and the identifiers appear in failure reports in the same way.
- A copy keeps the storage, clock, policy, logger, extra secret keys and class of the recorder. A new context replaces an earlier one as a whole.
- AuthoritativeAudit does not use a context. `withRequestContext()` of the provider keeps its recorder unchanged, and `correlationId` stays a required argument.

### Input rules

A command constructor throws `{Domain}InvalidArgumentException` when:

- an actor, entity, subject, target or delivery ID is not [valid](#host-identifiers);
- a required text is blank: the action, target type and correlation ID in AuthoritativeAudit; the event key and entity type in AuditTrail; the signal type in SecuritySignals; the action in BehaviorTrace; the event key in DiagnosticsTelemetry; the channel, operation type and status in DeliveryOperations;
- a DeliveryOperations attempt number is negative.

In the five fail-open domains `record()` catches this exception. Code that constructs a command itself receives it.

### Host identifiers

The IDs of actors, entities, subjects and targets, and the `deliveryId` of DeliveryOperations, come from the host. They have no foreign keys, and these rules apply in all six domains:

- An ID is an integer from 1, or text of 1 to 64 visible ASCII characters without spaces, such as a UUID or a ULID. Another value is rejected. A float and a bool, such as `1.0` or `true`, are rejected as an invalid ID, whether or not the calling file declares `strict_types`. An ID is never cut.
- An integer is stored as its decimal text, so `123` and `"123"` are the same ID. Text is not read as a number, so `"0123"` is another ID.
- An ID that the package returns, serializes or passes to a custom writer is always text or null.
- IDs are compared exactly, including letter case. The host must always write an ID in the same form.

The row ID and the cursor belong to the package and are integers. The `id` filter of DeliveryOperations rejects a float and a bool in the same way.

### Text limits

Text is cut to its column size, counted in characters:

| Text | Characters |
|---|---|
| Actor type | 32 |
| Correlation ID | 36 |
| Request ID | 64 |
| Route name | 255 |
| IP address | 45 |
| User agent | 512 |
| Entity, subject and target type | 64 |
| AuthoritativeAudit and BehaviorTrace action | 128 |
| AuditTrail and DiagnosticsTelemetry event key | 255 |
| AuditTrail referrer route name and host | 255 |
| AuditTrail referrer path | 1024 |
| SecuritySignals signal type | 100 |
| SecuritySignals and DiagnosticsTelemetry severity | 16 |
| DeliveryOperations channel, status | 32 |
| DeliveryOperations operation type, provider, error code | 64 |
| DeliveryOperations provider message ID | 128 |
| DeliveryOperations error message | 16,383 |

- The five fail-open recorders replace invalid UTF-8 with `?`.
- AuthoritativeAudit does not repair text. The database in strict SQL mode rejects invalid UTF-8 that remains after the cut, and the storage exception reaches the caller. It rejects a blank or longer actor type instead of cutting it.
- The BehaviorTrace and DiagnosticsTelemetry recorders store the actor type and severity exactly as the policy returns them. The default policies fit them to their columns, and a custom policy must do the same.

### Actor types, severities and risk levels

Under the default policies:

| Value | Domains | Unlisted value |
|---|---|---|
| Actor type | AuditTrail, SecuritySignals | Kept and uppercased. A blank value becomes `ANONYMOUS` |
| Actor type | BehaviorTrace, DiagnosticsTelemetry | Kept. It is uppercased, and characters other than `A-Z`, `0-9`, `_`, `.`, `:` and `-` become `_`. An empty value becomes `ANONYMOUS` |
| Actor type | AuthoritativeAudit, DeliveryOperations | Kept and uppercased. An empty DeliveryOperations actor type is recorded as null |
| Severity | SecuritySignals | Kept and uppercased. A blank value becomes `INFO` and is reported to the fallback logger |
| Severity | DiagnosticsTelemetry | Kept. Text is uppercased; the value of a severity object keeps its letter case |
| Risk level | AuthoritativeAudit | Rejected. Only `LOW`, `MEDIUM`, `HIGH` and `CRITICAL` are supported, in any letter case |

DeliveryOperations stores the channel, operation type and status as given. Its [enums](#enum-values) list common values and do not restrict text.

A DiagnosticsTelemetry duration that is negative or above 4,294,967,295 milliseconds is recorded as null and reported to the fallback logger. A DeliveryOperations attempt number above 4,294,967,295, or a date that the database does not accept, such as one whose UTC year is below 0 or above 9999, has no safe replacement, so the event is not stored.

### Enum values

The value of a case is also its name, except in `TrendIntervalEnum`, whose names are in capital letters:

| Enum | Values |
|---|---|
| `AuthoritativeAuditRiskLevelEnum` | `LOW`, `MEDIUM`, `HIGH`, `CRITICAL` |
| `AuditTrailActorTypeEnum` | `SYSTEM`, `ADMIN`, `USER`, `SERVICE`, `API_CLIENT`, `ANONYMOUS` |
| `SecuritySignalActorTypeEnum` | `SYSTEM`, `ADMIN`, `USER`, `SERVICE`, `API_CLIENT`, `ANONYMOUS` |
| `SecuritySignalSeverityEnum` | `INFO`, `WARNING`, `ERROR`, `CRITICAL` |
| `BehaviorTraceActorTypeEnum` | `SYSTEM`, `ADMIN`, `USER`, `SERVICE`, `API_CLIENT`, `ANONYMOUS` |
| `DiagnosticsTelemetryActorTypeEnum` | `SYSTEM`, `ADMIN`, `USER`, `SERVICE`, `API_CLIENT`, `ANONYMOUS` |
| `DiagnosticsTelemetrySeverityEnum` | `INFO`, `WARNING`, `ERROR`, `CRITICAL` |
| `DeliveryChannelEnum` | `EMAIL`, `SMS`, `PUSH`, `WEBHOOK`, `QUEUE` |
| `DeliveryOperationTypeEnum` | `NOTIFICATION`, `JOB`, `EXPORT`, `WEBHOOK_DISPATCH`, `IMPORT` |
| `DeliveryStatusEnum` | `QUEUED`, `SENDING`, `SENT`, `DELIVERED`, `FAILED`, `RETRYING`, `FAILED_PERMANENT` |
| `TrendIntervalEnum` | `hour`, `day`, `week`, `month` |

### Metadata and secrets

The host must not pass secrets. The package recognizes them only by array key, including the keys of nested arrays. It does not inspect other values, free text or objects, although JSON encoding can include the properties of an object.

- **The five fail-open domains** replace a value with `[redacted]` when its key contains `password`, `token`, `secret`, `key`, `authorization` or `cookie`, in any letter case, or names a one-time code or a session secret.
- **AuthoritativeAudit** stores the payload as given. Its default policy rejects a payload when a key contains `password`, `secret` or `token`, in any letter case, when a key names a one-time code or a session secret, or when the arrays have more than 31 nested levels, as an array that contains itself always has. The exception says which of these rules was broken. It names the key when that has up to 64 characters and only ASCII letters, digits, `_`, `.` and `-`, and it never contains a value. A policy of the host gives no such reason.

#### Names of one-time codes and session secrets

A key names such a secret when its last words are in this table. Words can be joined, or separated by any character that is not an ASCII letter or digit, or by letter case: `session_id`, `sessionId`, `SESSION-ID` and `sessionid` are the same. A number at the end is ignored. A word in front of the name must be separated from it: `user_otp` and `userOtp` are recognized, but `userotp` is not. Add such a key as an [extra secret key](#extra-secret-keys).

| Secret | Last words of the key |
|---|---|
| One-time code | `otp`, `totp`, `hotp`, `pin`, `passcode`, `pass code`, `one time code`, `one time pass`, `one time pin` |
| One-time code | `code` after `otp`, `pin`, `verification`, `verify`, `confirmation`, `confirm`, `authentication`, `auth`, `authorization`, `login`, `sign in`, `access`, `security`, `recovery`, `backup`, `reset`, `activation`, `sms`, `mfa`, `2fa`, `tfa`, `two fa`, `two factor` or `step up` |
| Session | `session`, or `id`, `key` or `cookie` after `session`, `sess`, `phpsess`, `phpsession`, `jsess` or `jsession` |
| Session | `sid`, `connect sid`, `cookie` or `set cookie`, only as the whole key |

- The plural counts too, except `sessions` and the names in the last row. The two words of `connect sid` and `set cookie` cannot be joined.
- Words after the secret make another name: `otp_attempts`, `session_count` and `sessions_ended` are kept.
- A boolean or null is not a secret under a name of this table, so `require_otp => true` is kept. This does not apply to the words above the table: a key that contains `password`, `token` or `secret` counts with every value. The five fail-open domains redact `password_changed => true`, and AuthoritativeAudit rejects it. In the fail-open domains, the same is true for `key`, `authorization` and `cookie`.
- `code` alone, and any other name, is not recognized.
- A public reference to a session needs a name that is not in the table, such as `session_ref`.

#### Extra secret keys

A host adds the names of its own secrets with `$extraSecretKeys`, such as `['national_id', 'iban']`. They only add to the names above and never replace them.

- **The five fail-open domains** redact the value of a matching key, including keys of nested arrays.
- **AuditTrail** also redacts the one segment of the referrer path after a matching segment, such as `/national-id/123`. A name inside the credentials of a URL does not count.
- **AuthoritativeAudit** rejects the payload with `AuthoritativeAuditInvalidArgumentException`, which names the key as described above. This also applies to a policy of the host, after the policy has accepted the payload. With extra names, a payload of more than 31 nested levels is always rejected.
- A key or segment matches when it contains the name. Only letters and digits count, in any letter case, so `national_id` matches `nationalId`, `NATIONAL-ID` and `customer_national_id_2`. An accent that is stored as a separate character is ignored, but `é` as one character is another letter than `e`. If your keys can have both forms, list the name with and without the accent. A short name matches more than expected: `card` also matches `discard_reason`.
- A boolean or null is not a secret, so `iban_verified => true` is kept. Every other value counts, also a number and an array.
- `MetadataSanitizer` and `UrlSanitizer` do not know these names when the host calls them itself.
- The list is checked when the recorder is created. An entry that is no text, or has no letter or digit, throws `{Domain}InvalidArgumentException`. With the provider factory, this is the exception of any domain, and all of them implement `EventLoggingExceptionInterface`. With the container definitions, it is thrown when the container creates the recorders.

#### Limits

The default policies accept up to 65,535 bytes of encoded metadata in AuditTrail and SecuritySignals, and 65,536 bytes in BehaviorTrace, DiagnosticsTelemetry and DeliveryOperations. Whatever the policy allows, metadata may have at most 31 nested levels, which is the lowest limit of the supported databases, and 100,000 values in its arrays. What is under a redacted key does not count. Values that objects encode to count toward the nested levels and the encoded size, but not toward the 100,000 values. The package cannot protect the process from metadata whose JSON does not fit in memory. Metadata that exceeds a limit, contains itself, or cannot be encoded, for example because an object in it throws, is replaced as a whole with an object that has an `error` key. The event is still recorded, and the fallback logger receives a warning. Missing or empty metadata is returned as an empty array. When a custom policy accepts metadata with a key longer than 65,535 bytes, MySQL rejects it and the event is not stored. MariaDB accepts it.

AuthoritativeAudit has no size limit of its own, but on MySQL, a payload with a key longer than 65,535 bytes fails as a storage failure. `max_allowed_packet` of the server also limits a payload, both as JSON text and in the form in which MySQL stores it. MariaDB stores the text itself, so only the text counts there. The stored form of MySQL, which `JSON_STORAGE_SIZE()` measures, can be several times larger than the text when the payload has many small values. Recording a larger payload fails. MySQL returns JSON with added spaces, so a payload just below the limit can be stored and still be too large to read. MySQL then cuts it without an error, and `changes` is null although the payload is stored, until the limit is raised. MariaDB adds no spaces and returns such a payload whole. Keep payloads well below the limit. The time and memory that a payload needs grow with its complete JSON, in which an array that is used several times appears each time.

MySQL sorts the events of AuditTrail, SecuritySignals, BehaviorTrace and DiagnosticsTelemetry together with their metadata. A custom policy that accepts more metadata than the default must therefore keep each event below `sort_buffer_size` of the server, 256 KB by default. Otherwise reading that domain can fail with a storage exception, also for other events. The stored form counts here too, not the length of the JSON text that the policy receives. MariaDB has no such limit. This does not apply to the payload of AuthoritativeAudit or the metadata of DeliveryOperations, which are read after the sort.

AuditTrail passes `referrerPath` through `UrlSanitizer::sanitizePath()` with the default markers.

## 7. Failure behavior

**AuthoritativeAudit fails closed.** Every failure reaches the caller, and there is no fallback logger. An exception from a custom policy, writer or clock arrives unchanged.

The host must record inside the transaction of the audited change, on the same connection, and roll back when recording throws. The event is then stored only if the change is. Recording and reading never start, commit or roll back a transaction. Only the [outbox worker](#outbox-worker), the [delivery retries](#delivery-retries) and the [archivers](#archiving-and-retention) run their own.

**The other five domains fail open.** `record()` and `recordCommand()` never throw, except as described below for arguments of the wrong type. When an event cannot be stored, they return normally and report the failure to the fallback logger as an error. Without a logger, the event is lost silently. A failure of the logger itself is ignored. PHP can still run a destructor of a host object, such as a custom exception, after the recorder has finished. What that destructor throws is outside this rule.

PHP checks the types of the arguments before a recorder runs. An argument that does not have the declared type, such as an array for an ID, therefore throws PHP's `TypeError` in every domain, and nothing is reported.

A report describes a failure by these context keys:

| Key | Value |
|---|---|
| `exception_class` | The class of the exception that the recorder caught |
| `exception_code` | Its code, when it is an integer |
| `sqlstate` | The SQLSTATE of the `PDOException` behind it, when there is one |
| `driver_code` | The error number of the database from the same `PDOException`, when it has one |

These other keys can appear:

| Key | Domain | Value |
|---|---|---|
| `reason` | All five | Why `record()` rejected the event, such as `Audit trail event key must not be empty.` It is a fixed text of the package that names the argument and never its value |
| `request_id`, `correlation_id` | All five | The identifiers of the event as they are stored, also when they come from the [request context](#request-context). Missing when there are none |
| `event_key` | AuditTrail, DiagnosticsTelemetry | The event key |
| `signal_type` | SecuritySignals | The signal type |
| `action` | BehaviorTrace | The action |
| `size` | All five | Size in bytes of metadata that exceeded the limit |
| `severity`, `recorded_severity` | SecuritySignals | The severity that the policy replaced, and the one that was recorded |
| `duration_ms` | DiagnosticsTelemetry | The duration that is out of range |

DeliveryOperations reports carry no name of the event, only its identifiers. In AuditTrail, an error names it only when the writer failed. In BehaviorTrace and DiagnosticsTelemetry, an error names it only when the writer failed, or `value()` of an actor type or severity from a custom policy. In every domain, an event that `record()` rejects as invalid has no name in its report, only the `reason`. The host must not put secrets in these fields. Apart from the `reason`, a report never contains the message of an exception. It never contains the trace or the exception itself, because these can include values of the event.

This limit applies only to reports. An exception that reaches the host, from AuthoritativeAudit, a writer, a read method, the delivery retries or an archiver, can contain the text of the database or of the host's own code, such as an object in a payload that throws. The host must not show it to users or copy it into a log that must not contain event data.

Fail-open behavior belongs to the recorder. The writers, all read methods, the delivery retries and the archivers throw.

### Writers

A writer is an implementation of the domain's storage interface: `AuthoritativeAuditOutboxWriterInterface`, or `{Domain}WriterInterface` in the other five domains. Its only method, `write()`, stores one DTO that the recorder has already prepared.

- The MySQL writers do not create event IDs, cut or repair text, apply the policy, redact secrets or limit metadata. A host that calls a writer directly must do this itself.
- They convert dates to UTC. In the five fail-open domains, `metadata` of the DTO is the JSON text that the recorder redacted and checked, and it is stored unchanged. The outbox writer encodes the payload itself, and also adds the event to the pending table.
- They throw `{Domain}StorageException` when the database fails, which includes text that is not valid JSON, or when the payload cannot be encoded. This includes the writers of the fail-open domains: only the recorder catches the exception and reports it.

## 8. Cursor reads

`{Domain}QueryInterface::find({Domain}QueryDTO $query)` returns an array of events, newest first (`occurred_at DESC, id DESC`). It suits exports, migrations and other sequential work with many events. For anything else, [Admin Query](#9-admin-query) is easier to use.

| Domain | Filters | Item |
|---|---|---|
| AuthoritativeAudit | actor, target, `action`, `correlationId` | `AuthoritativeAuditViewDTO` |
| AuditTrail | actor, `eventKey`, entity, subject, `requestId`, `correlationId` | `AuditTrailViewDTO` |
| SecuritySignals | actor, `signalType`, `severity`, `requestId`, `correlationId` | `SecuritySignalsViewDTO` |
| BehaviorTrace | actor, `action`, entity, `requestId`, `correlationId` | `BehaviorTraceViewDTO` |
| DiagnosticsTelemetry | actor, `eventKey`, `severity`, `requestId`, `correlationId` | `DiagnosticsTelemetryViewDTO` |
| DeliveryOperations | actor, target, `channel`, `operationType`, `status`, `deliveryId`, `requestId`, `correlationId` | `DeliveryOperationsViewDTO` |

- Actor, entity, subject and target each have a type filter and an ID filter, such as `actorType` and `actorId`. An ID filter, `deliveryId` included, accepts an integer or text. An ID that is not [valid](#host-identifiers) throws `{Domain}InvalidArgumentException`.
- Every query also accepts `after` and `before`, which are inclusive. Filters compare the whole value and are combined with AND.
- A date or cursor time whose UTC year is below 0 or above 9999 throws `{Domain}InvalidArgumentException`, because the database cannot compare it.
- Other text is compared with the collation of the shipped tables, `utf8mb4_unicode_ci`. It ignores letter case, accents and spaces at the end, so `admin` finds `ADMIN`. It also treats some other different characters as equal, such as two emoji, or a full-width and an ordinary letter, and it ignores some invisible characters. A result can therefore contain a value that differs from the filter.
- To continue with older events, pass the time and ID of the last event as `cursorOccurredAt` and `cursorId`. A query with only one of them throws `{Domain}InvalidArgumentException`.
- The default `limit` is 50. A limit below 1 becomes 1, and there is no upper limit.
- Name the arguments of the query. Their order differs between the domains, and so does that of the [Admin Query request](#request).

`{Domain}QueryInterface::read(?{Domain}CursorDTO $cursor, int $limit = 100)` returns events oldest first (`occurred_at ASC, id ASC`), starting after the cursor or at the oldest event. The query runs while the result is iterated, so a failure can also appear there. The result can be iterated only once. A limit below 1 becomes 1, and there is no upper limit.

The cursor is the time and ID of the last event that was read: `new {Domain}CursorDTO(DateTimeImmutable $lastOccurredAt, int $lastId)`. To save it, keep both values, and the time with its microseconds. Without them, `read()` returns events again. A time whose UTC year is below 0 or above 9999 throws `{Domain}InvalidArgumentException`.

### Consistency of cursor reads

The order is deterministic. Over events that do not change, following the cursor returns each matching event once.

A cursor is a position in time, not a record of what was read. The event time comes from the host's clock before the event is stored, so events do not become visible in time order: a transaction can commit late, and the clocks of two servers can differ. Therefore, while events are being written:

- a traversal can miss an event that appears at a position it has already passed, and can include one that appears ahead of it;
- `read()` with a saved cursor never returns an event that appears later with a time at or before that cursor, unless it has the same time and a higher ID.

Cursor reads are therefore not exactly-once processing or complete incremental delivery. For one consistent traversal, the host can run all its reads in one `REPEATABLE READ` transaction. Between runs, the host owns the checkpoint, the overlap with the previous run and the detection of repeated events by event ID.

## 9. Admin Query

`{Domain}AdminQueryInterface::paginate({Domain}AdminQueryRequestDTO $request)` returns one page of events with totals. It is the normal way to read, such as for administrative screens.

### Request

| Domain | Filters |
|---|---|
| AuthoritativeAudit | `eventId`, `actorType`, `actorId`, `targetType`, `targetId`, `action`, `correlationId`, `after`, `before` |
| AuditTrail | `actorType`, `actorId`, `eventKey`, `entityType`, `entityId`, `subjectType`, `subjectId`, `requestId`, `correlationId`, `after`, `before` |
| SecuritySignals | `actorType`, `actorId`, `signalType`, `severity`, `requestId`, `correlationId`, `after`, `before` |
| BehaviorTrace | `actorType`, `actorId`, `action`, `entityType`, `entityId`, `requestId`, `correlationId`, `after`, `before` |
| DiagnosticsTelemetry | `actorType`, `actorId`, `eventKey`, `severity`, `requestId`, `correlationId`, `after`, `before` |
| DeliveryOperations | `id`, `eventId`, `channel`, `operationType`, `actorType`, `actorId`, `targetType`, `targetId`, `status`, `deliveryId`, `correlationId`, `requestId`, `provider`, `providerMessageId`, `errorCode`, `after`, `before`, and the filters below |

The constructor of the request throws `{Domain}AdminQueryInvalidArgumentException` for invalid filters:

- Text is compared as in [cursor reads](#8-cursor-reads), except in [`search` and `contains`](#text-search) and the DeliveryOperations filters `errorMessageLike` and `metadataFilters`.
- Text is trimmed, and blank text means no filter. Text that is longer than its column or not valid UTF-8 is rejected.
- An ID that is not [valid](#host-identifiers), a reversed range and a date whose UTC year is below 0 or above 9999 are rejected. `after` and `before` are inclusive and may be equal.
- In AuditTrail and BehaviorTrace, an ID filter requires its type filter. In the other domains the two are independent.
- The indexes for actors, entities, subjects and targets start with the type. Pass the type with the ID. With the ID alone, the database can read many more rows, at worst the whole table, also in `find()` and in the [reports](#reports). If you search large tables by an ID alone, add your own index on the ID column and `occurred_at`, to the archive table too if you read it.

#### Text search

All six requests also have these two filters. They combine with each other and with the other filters, such as `after` and `before`.

| Filter | Meaning |
|---|---|
| `search` | Text that at least one field of the event contains |
| `contains` | Array from field name to the text that this field contains. All entries must match |

- The fields are every [field of an event](#fields-of-an-event) of the domain except its times. `{Domain}AdminQueryRequestDTO::SEARCHABLE_FIELDS` lists their names. Times have the range filters.
- Each text has at most 255 characters. It is trimmed, and blank text means no filter. An unknown field name and a value that is neither text nor null are rejected.
- `%` and `_` have no special meaning. Text is compared as `errorMessageLike` compares it: letter case and accents that are part of their character are ignored, and separate marks count, such as Arabic diacritics. This also applies to IDs. Numbers are searched as text, so `5` also finds `15`.
- `metadata` and `changes` are searched as stored JSON text, keys included, and MySQL puts its own blanks between the parts. Search for a part of one key or one value. MariaDB stores the text as PHP wrote it, with letters outside ASCII as escapes. There, letter case and accents are not ignored for these letters, so `cafe` does not find `café`, and a term such as `u06` can match an escape.
- No index serves these filters. The database reads every row that the other filters leave, so give a date range on a large table. The host decides who may search, because `search` also reaches metadata and payloads.

DeliveryOperations has these additional filters:

| Filter | Meaning |
|---|---|
| `attemptNoMin`, `attemptNoMax` | Inclusive range of attempt numbers. A negative number and a reversed range are rejected |
| `scheduledAfter`, `scheduledBefore`, `completedAfter`, `completedBefore` | Inclusive date ranges. A reversed range is rejected |
| `errorMessageLike` | Text of up to 128 characters that the error message contains. `%` and `_` have no special meaning. Characters are compared one by one: letter case, full-width forms and an accent that is part of its character, such as `é`, are ignored. Two emoji differ, `ß` does not match `ss`, and invisible characters and separate marks count, such as Arabic diacritics |
| `metadataFilters` | Array of up to five entries, from JSON path to the value to match |
| `nullStateFilters` | Array from field name to `true`, which requires SQL `NULL`, or `false`, which requires a stored value. Another field or a value that is not a boolean is rejected. Fields: `actorType`, `actorId`, `targetType`, `targetId`, `deliveryId`, `scheduledAt`, `completedAt`, `correlationId`, `requestId`, `provider`, `providerMessageId`, `errorCode`, `errorMessage` |

Rules for `metadataFilters`:

- A path is `$` followed by one to five keys, each written as `.` and then letters `A-Z` or `a-z`, digits or `_`, such as `$.order.id`. It has at most 64 bytes. Every part is an object key, so array positions, wildcards and keys such as `a-b` are not supported.
- The value is a string, integer, float, boolean or null that can be encoded as JSON. Arrays, objects, invalid UTF-8, `INF` and `NAN` are rejected.
- The path must exist, and its value must contain the filter value in the sense of the database's `JSON_CONTAINS()`. A scalar matches an equal scalar, or an array that has it as an element, directly or in a nested array. The text `'1'` does not match the number `1`, but `1.0` does. Text matches only the same characters, including letter case, accents and spaces, and not a part of a longer string.
- The value null matches a JSON `null` that is stored at the path. It does not match a missing path or an event without metadata. SQL `NULL` in a column is a different state, which only `nullStateFilters` tests.

Some of these columns have no index. The host decides who may run such a query on a large table.

### Page and order

| Field | Rule |
|---|---|
| `page` | A missing, invalid or lower value becomes 1. A page after the last one returns the first |
| `perPage` | A missing or invalid value becomes 20. Other values are limited to 1 to 200 |
| `sortBy` | Only `occurred_at` is supported. Another key is replaced by it |
| `sortDirection` | `ASC` or `DESC`, in any letter case. A missing or another value becomes `DESC` |

`sortBy` and `sortDirection` fall back separately, so an unsupported key with `ASC` returns the oldest events first. A sort key of more than 64 characters, a direction of more than 4, and invalid UTF-8 are rejected. Events with the same time are ordered by `id` in the same direction.

### Result

`{Domain}AdminPageResultDTO` has these fields, in this order: `items`, `page`, `perPage`, `total`, `filtered`, `totalPages`, `hasNext`, `hasPrevious`, `sortBy`, `sortDirection`. Its items have the same type as in cursor reads. `total` counts all events that the reader reads, which is the whole table, or both tables with the [archive](#archiving-and-retention). `filtered` counts the matching events. Without matches, `page` is 1 and `totalPages` is 0. The result can be iterated, which yields its items.

The counts and the events are separate reads, so concurrent writes can make them disagree. When they must agree, the host must call `paginate()` in a transaction whose isolation level gives all reads one snapshot, such as `REPEATABLE READ`. An open transaction alone does not guarantee that.

### Reports

`{Domain}ReportInterface` counts events for dashboards, as [EL-DEC-019](docs/decisions/EL-DEC-019-REPORTS.md) decided.

| Method | Result |
|---|---|
| `summarize({Domain}AdminQueryRequestDTO $request, int $top = 10)` | `{Domain}SummaryDTO`: totals and the most frequent values |
| `trend({Domain}AdminQueryRequestDTO $request, TrendIntervalEnum $interval, DateTimeZone $timeZone)` | A list of `TrendPointDTO`, one for each period, oldest first |

- Both use the filters of the [request](#request), which decide the same events as for a page. `after` and `before` are required here. `page`, `perPage`, `sortBy` and `sortDirection` have no effect.
- `$top` is the longest length of each list, from 1 to 100.
- A missing date, an invalid `$top` or a trend of more than 1000 periods throws `{Domain}AdminQueryInvalidArgumentException` before any query.
- Reports only read, and they use no transaction of their own. The totals and lists of a summary are separate reads, so the rule for [counts that must agree](#result) applies.
- In AuthoritativeAudit, a report counts an event only after the [outbox worker](#outbox-worker) has copied it, like [every other read](#10-stored-events).
- A report reads every matching event. The host decides which ranges it offers on a large table.

**Summary.** A `{Domain}SummaryDTO` starts with two totals:

| Field | Meaning |
|---|---|
| `events` | Number of matching events, equal to `filtered` of a page |
| `actors` | Number of different actors, by type and ID. The events of one actor type without an ID count as one actor. A DeliveryOperations event without an actor type and ID has no actor |

The lists of the most frequent values follow, in this order:

| Domain | Lists |
|---|---|
| AuthoritativeAudit | `topActions`, `topRiskLevels`, `topActors`, `topTargetTypes` |
| AuditTrail | `topEventKeys`, `topActors`, `topEntityTypes` |
| SecuritySignals | `topSignalTypes`, `topSeverities`, `topActors`, `topIpAddresses` |
| BehaviorTrace | `topActions`, `topActors`, `topEntityTypes` |
| DiagnosticsTelemetry | `topEventKeys`, `topSeverities`, `topRouteNames` |
| DeliveryOperations | `topStatuses`, `topChannelStatuses`, `topProviderStatuses`, `topErrorCodes` |

`topActors` is a list of `ActorCountDTO` with `actorType`, `actorId` and `events`. `actorId` is null for events without an ID. The other lists, except the three below, contain `ValueCountDTO` with `value` and `events`. `value` is null for SecuritySignals events without an IP address, for BehaviorTrace events without an entity type, for DiagnosticsTelemetry events without a route name and for DeliveryOperations events without an error code.

In DiagnosticsTelemetry, `topEventKeys` contains `DiagnosticsTelemetryEventKeyCountDTO`, which has two more fields after `value` and `events`:

| Field | Meaning |
|---|---|
| `averageDurationMs` | Average `durationMs` of the matching events with this key, rounded to whole milliseconds |
| `longestDurationMs` | Longest `durationMs` of these events |

Events without a duration count in `events` but not in the average. Both fields are null when no event of the key has a duration.

In DeliveryOperations, two lists count each combination of two fields:

| List | Entries |
|---|---|
| `topChannelStatuses` | `DeliveryOperationsChannelStatusCountDTO` with `channel`, `status` and `events` |
| `topProviderStatuses` | `DeliveryOperationsProviderStatusCountDTO` with `provider`, `status` and `events`. `provider` is null for events without a provider |

DeliveryOperations reports count events and not messages. A message that was queued, sent and delivered can have three events.

A list starts with the highest count, and equal counts are ordered by value, null first. Values that the [collation of the tables](#8-cursor-reads) treats as equal, such as `View` and `view`, are counted together under one of their spellings. IDs are compared exactly.

**Trend.** A `TrendPointDTO` has `start`, a date in the given time zone, and `events`. Each period ends where the next one starts.

- The periods are those of the clock and calendar of the time zone: `HOUR`, `DAY`, `WEEK` from Monday, and `MONTH`. A day on which the clock changes is shorter or longer than 24 hours, usually 23 or 25, and it starts later than 00:00 when the clock skips midnight. An hour that happens twice gives two periods.
- Rarely, a clock changes in the middle of an hour, or goes back to midnight or to the day before. An event close to such a change can be counted in the period before or after, but no event is lost or counted twice.
- The first period contains `after` and the last one contains `before`. The `start` of the first one can be earlier than `after`, but only events inside the range are counted. A period without events has 0.
- The database has no 29 February in the year 0. A trend counts events from January and February of that year one day too late.

## 10. Stored events

**AuthoritativeAudit reads only `maa_event_logging_authoritative_audit_log`,** and its [archive table](#archiving-and-retention) if the host wants it. The recorder writes to the outbox, which is the authoritative record. `find()`, `read()` and `paginate()` return an event only after the [outbox worker](#outbox-worker) has copied it, and `summarize()` and `trend()` do not count it before that. The payload is then in `changes`, and `ipAddress` and `userAgent` are null, because the outbox does not have them.

Dates are stored, filtered and compared in UTC, whatever timezone they carry.

Reading a row follows these rules:

- A missing required value, a host identifier that is neither text nor an integer, a number that does not fit a PHP `int`, or a date that does not exist raises the domain's storage exception. The value is never replaced.
- JSON objects and lists become arrays. Scalar or corrupt JSON becomes null, and so does SQL `NULL` in the DiagnosticsTelemetry `metadata` column. The package never writes such a `NULL`.
- Text, including the actor type and the severity, is returned exactly as it is stored. A policy applies only to recording, so reading never calls it.

### Outbox worker

`AuthoritativeAuditOutboxWorker` copies AuthoritativeAudit events from the outbox to the log. The host runs it, such as from cron.

| Method | Result |
|---|---|
| `run(int $limit = 500)` | Copies up to `$limit` events that are due. A lower limit than 1 becomes 1. Returns an `AuthoritativeAuditOutboxRunResultDTO` with `copied`, `failed` and `status` |
| `status()` | An `AuthoritativeAuditOutboxStatusDTO`: `pending`, the events that wait; `setAside`, the events that are no longer tried; `oldestPendingSeconds`, the age of the oldest event that waits, or null |
| `retrySetAside()` | Returns all events that were set aside to the queue with new attempts, and returns their number |

- Copying an event twice leaves one row in the log, and several workers can run at the same time. An event that another worker holds is skipped and counts neither as copied nor as failed.
- The worker never changes the outbox.
- An event that cannot be copied does not stop the others. It is tried again after 1 minute, and the wait doubles up to 60 minutes. When it has failed `$maxAttempts` times, it is set aside.
- The pending table keeps the class and codes of the last failure, or a fixed text of the package, and never the message of the database.
- `run()` throws `AuthoritativeAuditStorageException` when a database cannot be reached or the pending table cannot be used. This does not count as an attempt. Events that were already copied stay copied.
- Each event has its own transaction. Both connections must therefore be in autocommit mode without an open transaction. Otherwise `run()` and `retrySetAside()` throw before they change anything.
- With `$logPdo`, the log can be in another database. The outbox and the pending table are always on `$pdo`. An event that is larger than `max_allowed_packet` of the log's server allows then counts as a failed attempt, with the text `The event is larger than max_allowed_packet of the log allows.` The limit of the `$pdo` server applies too. An event that MySQL cannot return whole also counts as a failed attempt, with the codes `22032 3140`. MariaDB returns it whole.
- The database account of the worker needs `SELECT` on the outbox, `SELECT`, `UPDATE` and `DELETE` on the pending table, and `SELECT`, `INSERT` and `UPDATE` on the log. The recorder needs only `INSERT` on the outbox and the pending table.
- One worker copies events in the order in which they were recorded, and those that wait for another attempt come after the others. Events that `retrySetAside()` returned take their original place again. Several workers together keep no order. An event that is copied late can lie behind the cursor of a [cursor read](#8-cursor-reads).

### Delivery retries

`DeliveryOperationsRetries` tells the host when to try a failed delivery again, as [EL-DEC-021](docs/decisions/EL-DEC-021-DELIVERY-RETRIES.md) decided. The host sends, and keeps the content of the message.

All events of one delivery have the same `deliveryId`, which the host chooses. The last stored event of a delivery is its state: a delivery waits while this event is `RETRYING`, and an attempt runs while it is `SENDING`. There is one exception: a `RETRYING` or `SENDING` event with a lower attempt number than an earlier event of the delivery does not count, so a late failure of an older attempt cannot start a finished delivery again. A `RETRYING` event with the same or a higher number starts it again while attempts are left, so do not record a failure after a success of the same attempt. An event without a `deliveryId` is never retried.

| Method | Result |
|---|---|
| `afterFailure(int $attemptNo)` | A `DeliveryOperationsRetryDTO` with the `status` and `scheduledAt` to record after this attempt failed: `RETRYING` with the time of the next attempt, or `FAILED_PERMANENT` without a time when no attempt is left. Nothing is stored. A number below 1 throws `DeliveryOperationsInvalidArgumentException` |
| `claimDue(int $limit = 100, int $claimSeconds = 600)` | The deliveries whose `scheduledAt` has come, the longest waiting first, each with the number of the attempt to make now. `$limit` is the most deliveries that a call looks at, and a lower one than 1 becomes 1. `$claimSeconds` must be from 1 to 31,536,000; another value throws `DeliveryOperationsInvalidArgumentException` |
| `failedPermanently(int $limit = 100, ?DeliveryOperationsCursorDTO $cursor = null)` | The `FAILED_PERMANENT` events of the deliveries with this state, newest first. To get older ones, pass the time and ID of the last event. An event without a `deliveryId` stands for itself. A lower limit than 1 becomes 1 |

- By default, a delivery has five attempts, and the waits between them are 1, 5, 15 and 60 minutes. `$waits` of the factory sets others, in seconds. There is one attempt more than there are waits. Each wait must be an integer from 1 to 31,536,000 and longer than the one before, or the factory throws `DeliveryOperationsInvalidArgumentException`.
- `claimDue()` works while its result is iterated, which is possible only once. Before it returns a delivery, it stores an event with the status `SENDING`, the next attempt number and the end of the claim as `scheduledAt`. This event has the channel, operation type, actor, target, delivery ID, correlation ID, request ID, provider and metadata of the last one, and it is what the host gets.
- When this event cannot be stored, `claimDue()` throws and does not return the delivery. A database that refuses writes therefore stops the attempts and does not repeat them.
- The host records the result with `record()`. The next attempt gets the details of this event, not of earlier ones, so record again what it needs, such as the metadata. When no result is stored within `$claimSeconds`, the attempt counts as failed and the delivery is due again.
- When the last attempt has no result, or the delivery already had as many attempts as the host now allows or more, `claimDue()` stores `FAILED_PERMANENT` and does not return the delivery. The event keeps the error code and message of the last one. When the last one is a `SENDING` event without a message, as after a claim without a result, the message is a fixed text of the package.
- Attempt numbers only grow, so `claimDue()` never returns a delivery more often than there are attempts. To begin again after a permanent failure, use a new `deliveryId`.
- Several runs can work at the same time, and only one of them gets a delivery while its claim lasts. A run skips a delivery while an archiver holds one of its events, or when the host has just recorded another one. The next run decides by the state that the delivery has then, and gets it if it is still due. A message can still be sent twice when it was sent but its result was not stored before the claim ended. The next attempt can then run at the same time, and its failure starts another one even when the late result was a success. Choose `$claimSeconds` safely longer than the longest attempt, and give the provider the `deliveryId` as idempotency key if it accepts one.
- Recording fails open. When the event of a failure that the host records itself is lost, the package does not know about it. `claimDue()` can return the first attempt as well: record `RETRYING` with `attemptNo` 0 and the time at which it is due.
- Each claim has its own transaction. The connection must be in autocommit mode without an open transaction. Otherwise `claimDue()` throws `DeliveryOperationsStorageException` while it is iterated, and claims nothing more. The connection must also reach the database that records the events, not a replica.
- The database account needs `SELECT`, `INSERT` and `UPDATE` on `maa_event_logging_delivery_operations`. `UPDATE` is only for the lock, which MariaDB also allows without it, and no event is changed. `failedPermanently()` needs only `SELECT`.
- When the server writes a binary log, its `binlog_format` must be `ROW` or `MIXED`. Every supported version has one of them as its default. With `STATEMENT`, `claimDue()` throws and claims nothing.
- Archived events are not looked at. Moving or deleting events of a delivery that still waits can end its retries or repeat an attempt, so archive only events that are older than all attempts of a delivery take.
- `claimDue()` looks at all past `RETRYING` and `SENDING` events in the table, so it takes longer as they grow in number. The [archiver](#archiving-and-retention) keeps the table small.

### Archiving and retention

An archiver moves old events of its domain to an archive table and deletes events that are no longer needed, as [EL-DEC-020](docs/decisions/EL-DEC-020-ARCHIVING-AND-RETENTION.md) decided. Every domain has its own `{Domain}Archiver`. They work in the same way, but `AuthoritativeAuditArchiver` has only `archive()`, because the package never deletes an audit event. It moves events of the log and never touches the outbox. Nothing is moved or deleted until the host calls a method, such as once a day from cron.

| Domain | Original table | Archive table |
|---|---|---|
| AuthoritativeAudit | `maa_event_logging_authoritative_audit_log` | `maa_event_logging_authoritative_audit_log_archive` |
| AuditTrail | `maa_event_logging_audit_trail` | `maa_event_logging_audit_trail_archive` |
| SecuritySignals | `maa_event_logging_security_signals` | `maa_event_logging_security_signals_archive` |
| BehaviorTrace | `maa_event_logging_behavior_trace` | `maa_event_logging_behavior_trace_archive` |
| DiagnosticsTelemetry | `maa_event_logging_diagnostics_telemetry` | `maa_event_logging_diagnostics_telemetry_archive` |
| DeliveryOperations | `maa_event_logging_delivery_operations` | `maa_event_logging_delivery_operations_archive` |

| Method | Effect |
|---|---|
| `archive(int $olderThanDays, int $limit = 10000)` | Moves events from the original table to the archive table, unchanged and with their `id` |
| `deleteArchived(int $olderThanDays, int $limit = 10000)` | Permanently deletes events from the archive table |
| `deleteWithoutArchiving(int $olderThanDays, int $limit = 10000)` | Permanently deletes events from the original table. It does not need or use the archive table |

- The age of an event is counted from `occurred_at` to the time of the host's clock, in days of 24 hours. `$olderThanDays` must be from 1 to 36500; another value throws `{Domain}InvalidArgumentException`. An event of exactly this age stays. In DeliveryOperations, each step of a delivery is an event with its own age, so a run can move or delete the first steps and leave the later ones. Some events with a `deliveryId` stay longer, so that archiving never makes a finished delivery due again or adds it to the permanent failures. An event with another status than `RETRYING` or `SENDING` leaves the original table only after all events of its delivery with these two statuses, and after an earlier `FAILED_PERMANENT`. A `RETRYING` or `SENDING` event leaves it only after the later ones of its delivery that have a lower attempt number.
- A run handles up to `$limit` events, the oldest first. A lower limit than 1 becomes 1.
- Each method returns a `RetentionRunResultDTO`: `events`, the number of events moved or deleted, and `hasMore`, whether events older than this age are still there when the run ends. The cause can be the limit, another run or transaction that holds an event, or in DeliveryOperations an event that waits for others of its delivery.
- The archive table is optional. Create it from its own file, `schema/schema.{archive table}.sql`, in the database of the original table. When it is missing, or when the names, types, collations or nullability of its columns differ from the original table, `archive()` throws `{Domain}StorageException` and moves nothing. A host that changes one of the tables must therefore change both.
- Events are handled in batches of up to 1000, each with its own transaction, so a failure or a crash leaves every event in exactly one table. When a run fails, it throws, the batches before the failure stay done, and the next run continues. The connection must be in autocommit mode without an open transaction. Otherwise the methods throw before they change anything.
- Several runs can work at the same time. A recorder does not wait for a run.
- The database account needs `SELECT` and `DELETE` on both tables, and `INSERT` on the archive table. In AuthoritativeAudit, it needs no `DELETE` on the archive table.
- When the server writes a binary log, its `binlog_format` must be `ROW` or `MIXED`. Every supported version has one of them as its default. With `STATEMENT`, every run throws and changes nothing.
- Do not empty the original table with `TRUNCATE`. It restarts the IDs, and an event whose ID the archive already has cannot be moved.
- The outbox worker can copy an AuthoritativeAudit event to the log again after it was archived, such as when the host [rebuilds the log](docs/architecture/AUTHORITATIVE_AUDIT_PIPELINE.md#maintenance). When `archive()` reaches such an event, by the same age and limit as any other, it only removes the event from the log, counts it in `events`, and leaves the archived one as it is. Until then, a reader that includes the archive returns and counts the event twice.

A reader from `{Domain}Factory::createReader($pdo, includeArchive: true)` reads both tables as if they were one: `paginate()` and its totals, `find()`, `read()`, `summarize()` and `trend()`. The archive table must then exist. Without the option, a reader uses only the original table, and an event disappears from its results when it is moved. A late page takes longer with the archive, because the database first collects all events up to that page from both tables.

### DTOs

Every domain uses separate types for the event to store and the stored event. Only the stored event has an `id`.

An event has these kinds of fields:

- **Identity:** `event_id` identifies the event. The package assigns it, and it is unique in its table. An event in the AuthoritativeAudit log keeps the `event_id` that it has in the outbox. `id` is the key of the row in one table. An archived event keeps both.
- **Order:** `occurred_at` and then `id`. In the AuthoritativeAudit outbox, the time of the event is `created_at`.
- **Content:** all other fields.

No field is mutable, and an event has no lifecycle of its own. The package never updates an event. It moves or deletes one only when the host runs an [archiver](#archiving-and-retention). The rows of the pending table are not events. In DeliveryOperations, `delivery_id` connects the events of one delivery. `status`, `attempt_no`, `scheduled_at` and `completed_at` describe the delivery at the time of the event, and a new state is a new event with its own `event_id`.

DTOs are immutable and implement `JsonSerializable`:

- The JSON has the constructor parameters of the DTO as keys, in the same order. They are also its public properties.
- Stored values are kept as they are.
- Dates become ISO 8601 with microseconds and offset (`Y-m-d\TH:i:s.uP`), so a cursor can be rebuilt from them.
- No labels, translations, HTML, links or other display fields are added.

### Fields of an event

A read method returns the `{Domain}ViewDTO` of the domain, with these fields in this order:

| Class | Fields |
|---|---|
| `AuthoritativeAuditViewDTO` | `id`, `eventId`, `actorType`, `actorId`, `action`, `targetType`, `targetId`, `riskLevel`, `ipAddress`, `userAgent`, `correlationId`, `changes`, `occurredAt` |
| `AuditTrailViewDTO` | `id`, `eventId`, `actorType`, `actorId`, `eventKey`, `entityType`, `entityId`, `subjectType`, `subjectId`, `referrerRouteName`, `referrerPath`, `referrerHost`, `correlationId`, `requestId`, `routeName`, `ipAddress`, `userAgent`, `metadata`, `occurredAt` |
| `SecuritySignalsViewDTO` | `id`, `eventId`, `actorType`, `actorId`, `signalType`, `severity`, `correlationId`, `requestId`, `routeName`, `ipAddress`, `userAgent`, `metadata`, `occurredAt` |
| `BehaviorTraceViewDTO` | `id`, `eventId`, `action`, `entityType`, `entityId`, `actorType`, `actorId`, `correlationId`, `requestId`, `routeName`, `ipAddress`, `userAgent`, `metadata`, `occurredAt` |
| `DiagnosticsTelemetryViewDTO` | `id`, `eventId`, `eventKey`, `severity`, `actorType`, `actorId`, `correlationId`, `requestId`, `routeName`, `ipAddress`, `userAgent`, `durationMs`, `metadata`, `occurredAt` |
| `DeliveryOperationsViewDTO` | `id`, `eventId`, `channel`, `operationType`, `actorType`, `actorId`, `targetType`, `targetId`, `status`, `attemptNo`, `deliveryId`, `scheduledAt`, `completedAt`, `correlationId`, `requestId`, `provider`, `providerMessageId`, `errorCode`, `errorMessage`, `metadata`, `occurredAt` |
| `AuthoritativeAuditOutboxWriteDTO` | `eventId`, `actorType`, `actorId`, `action`, `targetType`, `targetId`, `riskLevel`, `payload`, `correlationId`, `createdAt` |

- `occurredAt`, `createdAt`, `scheduledAt` and `completedAt` are `DateTimeImmutable`. A read method returns them in UTC. `metadata`, `changes` and `payload` are arrays.
- In an event that was read, a field is null when the event has no value for it. Only `metadata` is then an empty array, and `attemptNo` is 0. In AuthoritativeAudit, `ipAddress`, `userAgent`, `correlationId` and `changes` can be null as well, and `changes` is the payload.
- A custom [writer](#writers) receives the last class of the table in AuthoritativeAudit, and in the other five domains `AuditTrailRecordDTO`, `SecuritySignalRecordDTO`, `BehaviorTraceRecordDTO`, `DiagnosticsTelemetryRecordDTO` or `DeliveryOperationRecordDTO`. These five have the fields of the view without `id`, and their `metadata` is JSON text.

## 11. Exceptions

| Exception | Raised when |
|---|---|
| `{Domain}InvalidArgumentException` | A command, a cursor query, the age given to an archiver or an [extra secret key](#extra-secret-keys) is invalid. In AuthoritativeAudit also when the recorder rejects the payload, the risk level or the actor type, and when the outbox worker gets a maximum of attempts below 1. In DeliveryOperations also when the [retries](#delivery-retries) get invalid waits, an invalid attempt number or an invalid length of a claim |
| `{Domain}StorageException` | The database fails, including during pagination, a stored row is invalid, or the outbox writer cannot encode the payload. Also when the outbox worker, an archiver or `claimDue()` gets a connection with an open transaction or without autocommit, when the archive table is missing, and when `archive()` finds different columns in it |
| `{Domain}AdminQueryInvalidArgumentException` | An Admin Query request is invalid, or a [report](#reports) gets an invalid argument or a request without its dates |
| `{Domain}AdminQueryExecutionException` | `maatify/php-persistence` rejects the pagination configuration or the query definition, before the database is involved |

The static methods that this package declares in these classes, such as `invalidId()`, are for the package only and are not part of the public contract. They can change in any release.

All these exceptions implement `EventLoggingExceptionInterface`. The storage and execution exceptions keep the original failure as `getPrevious()`: a `PDOException`, a `JsonException`, an exception of `maatify/php-persistence`, or an internal exception of this package for an invalid row or an unsuitable archive table. When an object in an AuthoritativeAudit payload throws something other than a `JsonException`, that exception is the `getPrevious()` of the `JsonException`. When the package finds the problem itself, there can be no `getPrevious()`, such as for a connection that the outbox worker cannot use.

Two calls throw an exception of PHP itself, which does not implement the interface: `MetadataSanitizer::sanitize()` throws `JsonException` for an array above its limits, which the recorders handle, and the definitions of `EventLoggingBindings` throw `LogicException` when the container has no `get()` method.

The package does not wrap what the host's own code throws, such as a policy, clock, writer or container. An object that throws while the outbox writer encodes the payload is the exception: it leads to `AuthoritativeAuditStorageException`. Where such a throwable reaches the caller, it arrives as the same object. It implements the interface only if the host chose such a type, so code that must handle every failure cannot rely on the interface alone.

Database failures become storage exceptions under every PDO error mode, including a fetch that fails part-way. Storage exceptions use the `MAATIFY_ERROR` code, because the cause is not always the connection. Their message includes the message of the original failure, so the [rule for exceptions that reach the host](#7-failure-behavior) applies.

## 12. Database schema

The package supports MySQL from version 8.0 and MariaDB from version 11.4, as [EL-DEC-023](docs/decisions/EL-DEC-023-MARIADB-SUPPORT.md) decided. It is tested on MySQL 8.0 and 8.4, and on MariaDB 11.4, 11.8 and 12.3. MySQL 5.7 and older versions of MariaDB are not supported. Both databases use the same files, and the host configures nothing for either. The package has one SQL file per domain in `schema/`, and one for each optional [archive table](#archiving-and-retention). `schema/basic-tables.sql` creates the tables of all six domains, without the archives. The [schema index](schema/README.md) lists the files and tables. The host applies them with its own migration tool, because the package never changes the database structure. The connection must use the `utf8mb4` character set and strict SQL mode, `STRICT_TRANS_TABLES` or `STRICT_ALL_TABLES`. Strict mode is the default of all supported versions. Without it, the database changes a value that does not fit its column and stores it without an error. Neither the fallback logger nor AuthoritativeAudit can notice that.

The columns of [host identifiers](#host-identifiers) are `VARCHAR(64)` with the collation `utf8mb4_bin`. All other text uses `utf8mb4_unicode_ci`.

### Required indexes

The archivers and the [delivery retries](#delivery-retries) name these indexes in their queries. Keep them and their names, or these calls throw a storage exception. The index of an archive table is needed for `deleteArchived()`:

| Domain | Index of the table | Index of the archive table |
|---|---|---|
| AuthoritativeAudit | `idx_auth_audit_log_time` | None |
| AuditTrail | `idx_el_audit_trail_time` | `idx_el_audit_trail_archive_time` |
| SecuritySignals | `idx_el_security_signals_time` | `idx_el_security_signals_archive_time` |
| BehaviorTrace | `idx_el_behavior_trace_time` | `idx_el_behavior_trace_archive_time` |
| DiagnosticsTelemetry | `idx_diag_telemetry_time` | `idx_diag_telemetry_archive_time` |
| DeliveryOperations | `idx_delivery_ops_delivery`, `idx_delivery_ops_time` | `idx_delivery_ops_archive_time` |

### Differences between MariaDB and MySQL

A host can notice these differences between MariaDB and MySQL:

- MariaDB keeps a JSON value as the text that the package wrote. MySQL sorts the keys of an object, so the keys of `metadata` and `changes` can have another order.
- The size limits for [keys, stored payloads and sorting](#limits) apply only to MySQL.
- In a [metadata filter](#request), MariaDB compares numbers only approximately. Numbers that differ by less than about 0.000000000001 are equal to it, so `0` also matches `0.0000000000001`. Neighboring integers above 9,007,199,254,740,992, or below the same negative number, can be equal to it as well.
- MariaDB 11.4 and 11.8 find text in a metadata filter only when it was stored with the same JSON escapes. The package always uses the default escapes of `json_encode()`, so this matters only for rows that something else wrote.

## 13. Extension points

| Extension | Domains |
|---|---|
| `{Domain}PolicyInterface` | All six |
| `AuthoritativeAuditActorTypeInterface`, `BehaviorTraceActorTypeInterface`, `DiagnosticsTelemetryActorTypeInterface`, `DeliveryActorTypeInterface` | The matching domain |
| `DiagnosticsTelemetrySeverityInterface` | DiagnosticsTelemetry |
| The storage and query interfaces in `Repository`, except the internal queue, retries and archive | All six |
| `AuthoritativeAuditReportInterface`, `AuditTrailReportInterface`, `SecuritySignalsReportInterface`, `BehaviorTraceReportInterface`, `DiagnosticsTelemetryReportInterface`, `DeliveryOperationsReportInterface` | The matching domain |
| Subclasses of `{Domain}DefaultPolicy` and `{Domain}Recorder` | All six |

Every other class is `final`. To replace storage or reading, implement the interface.

### Policies

A recorder calls the policy of its domain before it stores an event. Reading never calls it. A policy only checks and returns values: it does not use storage and has no side effects.

| Method | Domains | Called for | What it returns |
|---|---|---|---|
| `normalizeActorType()` | All six | The actor type, as text or an object of the domain's type. In DeliveryOperations only when there is one | The actor type to record: an actor type object in BehaviorTrace and DiagnosticsTelemetry, text in the other four |
| `normalizeSeverity()` | SecuritySignals, DiagnosticsTelemetry | The severity, as text or an object of the domain's type | The severity to record: text in SecuritySignals, a severity object in DiagnosticsTelemetry |
| `validateMetadataSize()` | All except AuthoritativeAudit | Metadata that is not empty, as JSON text, after the package has redacted it and checked the [fixed limits](#limits) | `false` replaces the metadata with an object that has an `error` key and sends a warning to the fallback logger. The event is still recorded |
| `validatePayload()` | AuthoritativeAudit | The payload as given, also when it is empty | `false` rejects the event with `AuthoritativeAuditInvalidArgumentException` |

- [Text limits](#text-limits) says what happens to an actor type or severity that is too long for its column.
- The recorder of AuthoritativeAudit makes no other check of the payload, except for the [extra secret keys](#extra-secret-keys) of the host. A custom policy that must reject secrets or deep nesting, as the default does, has to check both itself.
- An exception from a policy reaches the caller in AuthoritativeAudit. In the other five domains, the event is not stored and the fallback logger receives an error. Only a `JsonException` from `validateMetadataSize()` has another effect: the metadata is replaced as if it could not be encoded, the event is recorded, and the logger receives a warning.

A custom writer must throw when it cannot store the event, in every domain. In a fail-open domain, a writer that hides its failure also hides it from the fallback logger. An AuthoritativeAudit writer must also write inside the caller's transaction. The outbox worker copies only events that are in the outbox and in the pending table. The [delivery retries](#delivery-retries) read and store events only in the package's own table, without the recorder, its policy or a custom writer.

## 14. Package boundaries

The package does not provide:

- a generic logger, recorder, repository or table, or anything that works across domains. The exceptions are only types: a [request context](#request-context) gives several domains the same request data, the [reports](#reports) share the types of their counts and periods, and the [archivers](#archiving-and-retention) share the type of their result;
- controllers, routes, middleware, permissions, user interfaces, exports or translated text. It does not find out who the actor is, and knows no names behind IDs;
- dashboards, search across domains, arbitrary filters or expressions, analysis across systems or orchestration that is specific to one host;
- a scheduler that runs the outbox worker, the delivery retries or an archiver, or a retention period. The host sets the period;
- sending a message. The [retries](#delivery-retries) only tell the host what to send and when.

Under the engineering standards, Operational Read / Reporting is **In Scope**, because the package owns the stored events of its six domains. Its current read contracts are the [cursor reads](#8-cursor-reads), [Admin Query](#9-admin-query) and [reports](#reports) of each domain.

## 15. Package-specific decisions

- The six logging domains are the public boundary, so there is no Admin and Customer split.
- Every domain keeps its own exceptions instead of one shared hierarchy, because their failure behavior differs.
- Container definitions are optional plain closures.
- No SQL file lives under `src/`.

## 16. Supporting documentation

- [README](README.md): overview.
- [Usage Guide](docs/guides/USAGE_GUIDE.md) and [examples](examples/): how to use the package.
- [Schema index](schema/README.md): SQL files and tables.
- [Logging domain rules](docs/architecture/LOGGING_DOMAIN_RULES.md): how to classify an event.
- [Authoritative audit pipeline](docs/architecture/AUTHORITATIVE_AUDIT_PIPELINE.md): the outbox and the log.
- [Storage and schema](docs/architecture/STORAGE_AND_SCHEMA.md), [logging architecture](docs/architecture/LOGGING_ARCHITECTURE.md), [cursor read design](docs/architecture/PRIMITIVE_READ_QUERY_SUPPORT_DESIGN.md) and [Admin Query architecture](docs/architecture/ADMIN_QUERY_API_ARCHITECTURE.md): design background.
- [Testing strategy](TESTING_STRATEGY.md): quality gates.
