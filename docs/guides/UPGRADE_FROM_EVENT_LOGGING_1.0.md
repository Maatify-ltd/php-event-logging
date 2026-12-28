# Upgrade from `maatify/event-logging` 1.0.0

This guide moves an application from `maatify/event-logging` `v1.0.0` to `maatify/php-event-logging` and keeps every stored event. The new package has the same six domains, but other names, tables and requirements.

You change the code first, test it, and then move the data while the application is stopped. The old tables stay under another name until you delete them, so you can go back.

## 1. Check the requirements

- PHP 8.4 or later with the extensions `mbstring` and `pdo_mysql`.
- MySQL 8.0 or later, or MariaDB 11.4 or later. Upgrade an older server first.
- A connection with strict SQL mode. The [Package Reference](../../EVENT_LOGGING_PACKAGE_REFERENCE.md#12-database-schema) describes what the package expects of the database.
- The new package has another [license](../../LICENSE). It is free of charge, but you need written authorization before you use it.

## 2. Replace the package

Remove `maatify/event-logging`, and then install the new package as the [Usage Guide](USAGE_GUIDE.md#install) shows. Both packages use the namespace `Maatify\EventLogging`, so Composer refuses to install them together.

```bash
composer remove maatify/event-logging
```

## 3. Change the code

### Names

The namespace `Maatify\EventLogging` stays. `{Domain}` is one of `AuditTrail`, `AuthoritativeAudit`, `BehaviorTrace`, `DeliveryOperations`, `DiagnosticsTelemetry` and `SecuritySignals`. When two rows fit a name, use the upper one. A name that no row fits has not changed.

| In `v1.0.0` | Now |
|---|---|
| `Common\SystemClock` | `\Maatify\SharedCommon\Infrastructure\SystemClock`, whose time zone is required |
| `Bootstrap\EventLoggingBindings` | `Adapter\EventLoggingBindings` |
| `Provider\EventLoggingProvider` | `Facade\EventLoggingProvider` |
| `Provider\EventLoggingProviderFactory` | `Factory\EventLoggingProviderFactory` |
| `Factory\{Domain}Factory` | `{Domain}\Factory\{Domain}Factory` |
| `{Domain}\Recorder\*` | `{Domain}\Service\*` |
| `{Domain}\Contract\{Domain}PolicyInterface` | `{Domain}\Service\{Domain}PolicyInterface` |
| `{Domain}\Contract\{Domain}LoggerInterface` | `{Domain}\Repository\{Domain}WriterInterface` |
| `{Domain}\Contract\*` | `{Domain}\Repository\*` |
| `{Domain}\Infrastructure\Mysql\{Domain}LoggerMysqlRepository` | `{Domain}\Repository\Mysql\{Domain}WriterMysqlRepository` |
| `{Domain}\Infrastructure\Mysql\*` | `{Domain}\Repository\Mysql\*` |
| `{Domain}\DTO\{Domain}QueryDTO` | `{Domain}\Criteria\{Domain}QueryDTO` |
| `{Domain}\DTO\{Domain}CursorDTO` | `{Domain}\Criteria\{Domain}CursorDTO` |
| `{Domain}\DTO\{Domain}EventDTO` | `{Domain}\DTO\{Domain}ViewDTO` for a stored event, `{Domain}\DTO\{Domain}RecordDTO` for an event to store |
| `{Domain}\DTO\{Domain}ContextDTO` | Its fields are now in `{Domain}\DTO\{Domain}ViewDTO` and `{Domain}\DTO\{Domain}RecordDTO` themselves |

### Calls

- **`record()` and the commands** keep the names of their arguments, but not the order. PHP does not report every wrong place. Use named arguments for every call, best before you replace the package:

```php
$auditTrail->record(
    eventKey: 'customer.view',
    actorType: 'ADMIN',
    actorId: 15,
    entityType: 'customer',
    entityId: 42,
    correlationId: $correlationId,
);
```

- **Actor, entity, subject and target IDs** are text when you read them: `42` became `'42'`, also in JSON. Change comparisons with `===` and typed properties. When you record or filter, you can still pass an integer.
- **`createLogger()` and `createWriter()`** of the factories are gone. Call the constructor of the writer instead, such as `new AuditTrailWriterMysqlRepository($pdo)`.
- **To read events,** use the [readers](USAGE_GUIDE.md#get-the-readers). The query repositories and `find()` still work, but those of BehaviorTrace and DiagnosticsTelemetry no longer take a policy.
- **Your own policy, writer or subclass of a recorder** must match the new interfaces. A writer of a fail-open domain receives the metadata as JSON text. An `AuthoritativeAuditOutboxWriterInterface` must also write to the [pending table](../architecture/AUTHORITATIVE_AUDIT_PIPELINE.md#the-tables), in the same transaction.
- **Your own SQL** that reads these tables keeps working, because no table or column has another name. Do not write to them yourself: a recorded audit event now needs a second row, and the log a risk level. Pass the IDs as text, such as `actor_id = '42'`. With a number, the database cannot use the index of the column. Replace every copy of the old table definitions in your application, such as in migrations for tests.

The [changelog](../../CHANGELOG.md) lists every change of behavior, such as events that AuthoritativeAudit now rejects, the format of dates in JSON, and the keys of the reports to your logger. Static analysis, such as PHPStan, finds the names that you missed.

## 4. Find the time zone of the old events

The new package stores every time in UTC. In `v1.0.0`, AuditTrail, SecuritySignals, BehaviorTrace and DiagnosticsTelemetry stored the time of the clock that you passed, in the time zone of that clock. Find that time zone in your old code:

- With `new SystemClock()` or a UTC clock, the times are already in UTC.
- With another clock, such as `new SystemClock(new DateTimeZone('Africa/Cairo'))`, the next step converts them. Without the conversion, every old event would be shown at the wrong time.

If your own code filled the AuthoritativeAudit log, check which time zone it used as well. The outbox and DeliveryOperations always used UTC.

## 5. Move the data

Try these steps on a copy of your database first. They need free disk space for a second copy of the events, and time: in a test, 300,000 events of one table took about 8 to 15 seconds. In every statement, remove the domains that you do not use.

**1.** Make a backup, and stop everything that records or reads events. In a fail-open domain, an event is lost if it is recorded while its table is missing.

**2.** Keep the old tables under another name:

```sql
RENAME TABLE
    maa_event_logging_audit_trail TO old_maa_event_logging_audit_trail,
    maa_event_logging_security_signals TO old_maa_event_logging_security_signals,
    maa_event_logging_behavior_trace TO old_maa_event_logging_behavior_trace,
    maa_event_logging_diagnostics_telemetry TO old_maa_event_logging_diagnostics_telemetry,
    maa_event_logging_delivery_operations TO old_maa_event_logging_delivery_operations,
    maa_event_logging_authoritative_audit_outbox TO old_maa_event_logging_authoritative_audit_outbox,
    maa_event_logging_authoritative_audit_log TO old_maa_event_logging_authoritative_audit_log;
```

**3.** Create the new tables from the files of your domains in [`schema/`](../../schema/README.md). If you added columns, indexes, foreign keys or triggers of your own, add them again, and the columns also to the next statements.

**4.** Copy the events in one session. Set the two time zones first: `+00:00` for UTC, or the name or offset that you found in section 4.

```sql
SET SESSION sql_mode = CONCAT_WS(',', NULLIF(@@SESSION.sql_mode, ''), 'STRICT_TRANS_TABLES');

-- The clock of AuditTrail, SecuritySignals, BehaviorTrace and DiagnosticsTelemetry
SET @v1_time_zone = '+00:00';
-- Your code that filled the AuthoritativeAudit log
SET @v1_log_time_zone = '+00:00';

START TRANSACTION;

-- AuditTrail
INSERT INTO maa_event_logging_audit_trail
      (id, event_id, actor_type, actor_id, event_key, entity_type, entity_id, subject_type, subject_id,
       referrer_route_name, referrer_path, referrer_host, correlation_id, request_id, route_name, ip_address,
       user_agent, metadata, occurred_at)
SELECT id, event_id, actor_type, actor_id, event_key, entity_type, entity_id, subject_type, subject_id,
       referrer_route_name, referrer_path, referrer_host, correlation_id, request_id, route_name, ip_address,
       user_agent, metadata, CONVERT_TZ(occurred_at, @v1_time_zone, '+00:00')
FROM old_maa_event_logging_audit_trail;

-- SecuritySignals
INSERT INTO maa_event_logging_security_signals
      (id, event_id, actor_type, actor_id, signal_type, severity, correlation_id, request_id, route_name,
       ip_address, user_agent, metadata, occurred_at)
SELECT id, event_id, actor_type, actor_id, signal_type, severity, correlation_id, request_id, route_name,
       ip_address, user_agent, metadata, CONVERT_TZ(occurred_at, @v1_time_zone, '+00:00')
FROM old_maa_event_logging_security_signals;

-- BehaviorTrace
INSERT INTO maa_event_logging_behavior_trace
      (id, event_id, actor_type, actor_id, action, entity_type, entity_id, metadata, correlation_id, request_id,
       route_name, ip_address, user_agent, occurred_at)
SELECT id, event_id, actor_type, actor_id, action, entity_type, entity_id, metadata, correlation_id, request_id,
       route_name, ip_address, user_agent, CONVERT_TZ(occurred_at, @v1_time_zone, '+00:00')
FROM old_maa_event_logging_behavior_trace;

-- DiagnosticsTelemetry
INSERT INTO maa_event_logging_diagnostics_telemetry
      (id, event_id, event_key, severity, actor_type, actor_id, correlation_id, request_id, route_name,
       ip_address, user_agent, duration_ms, metadata, occurred_at)
SELECT id, event_id, event_key, severity, actor_type, actor_id, correlation_id, request_id, route_name,
       ip_address, user_agent, duration_ms, metadata, CONVERT_TZ(occurred_at, @v1_time_zone, '+00:00')
FROM old_maa_event_logging_diagnostics_telemetry;

-- DeliveryOperations
INSERT INTO maa_event_logging_delivery_operations
      (id, event_id, channel, operation_type, actor_type, actor_id, target_type, target_id, status, attempt_no,
       scheduled_at, completed_at, correlation_id, request_id, provider, provider_message_id, error_code,
       error_message, metadata, occurred_at)
SELECT id, event_id, channel, operation_type, actor_type, actor_id, target_type, target_id, status, attempt_no,
       scheduled_at, completed_at, correlation_id, request_id, provider, provider_message_id, error_code,
       error_message, metadata, occurred_at
FROM old_maa_event_logging_delivery_operations;

-- AuthoritativeAudit: the outbox
INSERT INTO maa_event_logging_authoritative_audit_outbox
      (id, event_id, actor_type, actor_id, action, target_type, target_id, risk_level, payload, correlation_id,
       created_at)
SELECT id, event_id, actor_type, actor_id, action, target_type, target_id, risk_level, payload, correlation_id,
       created_at
FROM old_maa_event_logging_authoritative_audit_outbox;

-- AuthoritativeAudit: the log
INSERT INTO maa_event_logging_authoritative_audit_log
      (id, event_id, actor_type, actor_id, action, target_type, target_id, risk_level, changes, ip_address,
       user_agent, correlation_id, occurred_at)
SELECT l.id, l.event_id, l.actor_type, l.actor_id, l.action, l.target_type, l.target_id,
       COALESCE(o.risk_level, 'UNKNOWN'), l.changes, l.ip_address, l.user_agent, l.correlation_id,
       CONVERT_TZ(l.occurred_at, @v1_log_time_zone, '+00:00')
FROM old_maa_event_logging_authoritative_audit_log l
LEFT JOIN maa_event_logging_authoritative_audit_outbox o ON o.event_id = l.event_id;

-- AuthoritativeAudit: the events that the log does not have yet
INSERT INTO maa_event_logging_authoritative_audit_pending (event_id, created_at)
SELECT o.event_id, o.created_at
FROM maa_event_logging_authoritative_audit_outbox o
LEFT JOIN maa_event_logging_authoritative_audit_log l ON l.event_id = o.event_id
WHERE l.event_id IS NULL
ORDER BY o.id;

COMMIT;
```

If a statement fails, run `ROLLBACK`, fix the cause and run the whole block again. Nothing was copied until then. The error `Column 'occurred_at' cannot be null` means that the server does not know the name of the time zone. Load the time zone tables of the server, as the manual of [MySQL](https://dev.mysql.com/doc/refman/8.4/en/time-zone-support.html) or [MariaDB](https://mariadb.com/docs/server/reference/data-types/string-data-types/character-sets/internationalization-and-localization/time-zones) describes. An offset such as `+02:00` works without them, but it is right only if the clock never changed between summer and winter time.

**5.** Compare the number of events. Both numbers must be equal in every row:

```sql
SELECT 'maa_event_logging_audit_trail' AS table_name, (SELECT COUNT(*) FROM old_maa_event_logging_audit_trail) AS old_events, (SELECT COUNT(*) FROM maa_event_logging_audit_trail) AS new_events
UNION ALL
SELECT 'maa_event_logging_security_signals', (SELECT COUNT(*) FROM old_maa_event_logging_security_signals), (SELECT COUNT(*) FROM maa_event_logging_security_signals)
UNION ALL
SELECT 'maa_event_logging_behavior_trace', (SELECT COUNT(*) FROM old_maa_event_logging_behavior_trace), (SELECT COUNT(*) FROM maa_event_logging_behavior_trace)
UNION ALL
SELECT 'maa_event_logging_diagnostics_telemetry', (SELECT COUNT(*) FROM old_maa_event_logging_diagnostics_telemetry), (SELECT COUNT(*) FROM maa_event_logging_diagnostics_telemetry)
UNION ALL
SELECT 'maa_event_logging_delivery_operations', (SELECT COUNT(*) FROM old_maa_event_logging_delivery_operations), (SELECT COUNT(*) FROM maa_event_logging_delivery_operations)
UNION ALL
SELECT 'maa_event_logging_authoritative_audit_outbox', (SELECT COUNT(*) FROM old_maa_event_logging_authoritative_audit_outbox), (SELECT COUNT(*) FROM maa_event_logging_authoritative_audit_outbox)
UNION ALL
SELECT 'maa_event_logging_authoritative_audit_log', (SELECT COUNT(*) FROM old_maa_event_logging_authoritative_audit_log), (SELECT COUNT(*) FROM maa_event_logging_authoritative_audit_log);
```

**6.** Start the application with the new code.

What to know about the copied events:

- They keep their `id` and `event_id`.
- When clocks went back, one hour of local time happened twice. For these events the database has to choose one of the two, so they can be one hour off.
- A saved position of `read()` stays valid if the time zone was UTC. Otherwise convert its time as well.
- An event of the AuthoritativeAudit log that the outbox does not have gets the risk level `UNKNOWN`, because `v1.0.0` stored it only in the outbox.
- The stored metadata does not change. `v1.0.0` did not recognize one-time codes and session IDs as secrets. If your application recorded them, remove them from the old and the new tables.

## 6. Run the outbox worker

`v1.0.0` left it to you to copy AuthoritativeAudit events from the outbox to the log. Delete that code. The new package has a [worker](USAGE_GUIDE.md#make-authoritative-audit-events-readable) for it. Run it regularly from now on. Its first runs also copy the old events that the log did not have, and until then a reader does not show them. If there are many, repeat the first run until nothing is left to copy:

```php
do {
    $result = $worker->run(limit: 500);
} while ($result->copied > 0);
```

## 7. Finish, or go back

When everything works, delete the seven `old_` tables.

To go back, stop the application, drop the new tables, give the old ones their names back, and deploy the old code. Events that were recorded after the upgrade are only in the new tables, so save them first.

```sql
RENAME TABLE
    old_maa_event_logging_audit_trail TO maa_event_logging_audit_trail,
    old_maa_event_logging_security_signals TO maa_event_logging_security_signals,
    old_maa_event_logging_behavior_trace TO maa_event_logging_behavior_trace,
    old_maa_event_logging_diagnostics_telemetry TO maa_event_logging_diagnostics_telemetry,
    old_maa_event_logging_delivery_operations TO maa_event_logging_delivery_operations,
    old_maa_event_logging_authoritative_audit_outbox TO maa_event_logging_authoritative_audit_outbox,
    old_maa_event_logging_authoritative_audit_log TO maa_event_logging_authoritative_audit_log;
```
