# Upgrade from `maatify/event-logging` 1.0.0

This guide moves an application from `maatify/event-logging` `v1.0.0` to `maatify/php-event-logging` and keeps every stored event. The new package has the same six domains, but other names, tables and requirements.

You change the code first, test it, and then move the data while the application is stopped. The old tables stay under another name until you delete them, so you can go back.

## 1. Check the requirements

- PHP 8.4 or later with the extensions `mbstring` and `pdo_mysql`.
- MySQL 8.0 or later, or MariaDB 11.4 or later. Upgrade an older server first.
- A connection with strict SQL mode. The [Package Reference](../../EVENT_LOGGING_PACKAGE_REFERENCE.md#12-database-schema) describes what the package expects of the database.
- The new package has another [license](../../LICENSE). It is free of charge, but you need written authorization before you use it.

## 2. Replace the package

First, change every call of `record()` and of the command constructors to named arguments, while the old package is still installed. The names stay, but the order changes, and PHP does not report every wrong place:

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

Both packages use the namespace `Maatify\EventLogging`, so Composer refuses to install them together. Remove the old one, and then install the new one:

```bash
composer remove maatify/event-logging
composer require maatify/php-event-logging:1.0.0-rc.1
```

`1.0.0-rc.1` is a release candidate of the new package. The command works after that version is published on [Packagist](https://packagist.org/packages/maatify/php-event-logging). Use it to prepare and test the upgrade. A release candidate can still change before `1.0.0`, so test it before you move your production data.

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

- **`record()` and the commands** keep the names of their arguments, but not the order. The [first step](#2-replace-the-package) covers this.
- **Actor, entity, subject and target IDs** are text when you read them: `42` became `'42'`, also in JSON. Change comparisons with `===` and typed properties. When you record or filter, you can still pass an integer.
- **`createLogger()` and `createWriter()`** of the factories are gone. Call the constructor of the writer instead, such as `new AuditTrailWriterMysqlRepository($pdo)`.
- **To read events,** use the [readers](USAGE_GUIDE.md#get-the-readers). The query repositories and `find()` still work, but those of BehaviorTrace and DiagnosticsTelemetry no longer take a policy.
- **Your own policy, writer or subclass of a recorder** must match the new interfaces. A writer of a fail-open domain receives the metadata as JSON text. An `AuthoritativeAuditOutboxWriterInterface` must also write to the [pending table](../architecture/AUTHORITATIVE_AUDIT_PIPELINE.md#the-tables), in the same transaction.
- **Your own SQL** that reads these tables still finds every table and column. If your clock was not in UTC, [its times change](#the-time-zone). Do not add events yourself: a recorded audit event now needs a second row, and the log a risk level. Pass the IDs as text, such as `actor_id = '42'`. With a number, the database cannot use the index of the column. Replace every copy of the old table definitions in your application, such as in migrations for tests.

Static analysis, such as PHPStan, finds the names that you missed.

### Behavior

These changes give no error in your code, or only when an event is recorded. The [changelog](../../CHANGELOG.md) lists the others.

- **A change with an audit event can now fail.** AuthoritativeAudit throws an exception, and your transaction then rolls back, when:
  - the risk level is not `LOW`, `MEDIUM`, `HIGH` or `CRITICAL`, in any letter case;
  - the actor type is blank or longer than 32 characters;
  - a key of the payload names a one-time code or a session secret, such as `otp`, `pin` or `session_id`. `v1.0.0` rejected only `password`, `secret` and `token`;
  - the payload has more than 31 nested levels.
- **Metadata of the other five domains is now redacted.** `v1.0.0` stored it as you passed it. Now a value becomes `[redacted]` when its key contains `password`, `token`, `secret`, `key`, `authorization` or `cookie`, or names a one-time code or a session secret. This also affects harmless names: `keyword` contains `key`. Rename such a key if you need its value. The [Package Reference](../../EVENT_LOGGING_PACKAGE_REFERENCE.md#metadata-and-secrets) has the exact rules. The referrer path of AuditTrail follows [similar rules](../../EVENT_LOGGING_PACKAGE_REFERENCE.md#url-and-metadata-sanitizers).
- **Invalid arguments** throw `{Domain}InvalidArgumentException` and no longer PHP's own `InvalidArgumentException`. Change every `catch` for it, also around AuthoritativeAudit.
- **An error message** of DeliveryOperations is cut to 16,383 characters. `v1.0.0` stored longer ones, up to 65,535 bytes.
- **The reports to your logger** no longer contain the messages of exceptions, and their keys have other names.
- **Dates in JSON** have microseconds.

### The outbox worker

`v1.0.0` left it to you to copy AuthoritativeAudit events from the outbox to the log. The new package has a [worker](USAGE_GUIDE.md#make-authoritative-audit-events-readable) for it. Remove your own code for this, because it fails on the new log table, and prepare the worker in its place.

## 4. Check the old events

### The time zone

The new package stores and returns every time in UTC. In `v1.0.0`, AuditTrail, SecuritySignals, BehaviorTrace and DiagnosticsTelemetry stored the time of the clock that you passed, in the time zone of that clock, and returned it as if it were UTC. Find that time zone in your old code:

- With `new SystemClock()` or a UTC clock, the times are already in UTC. Nothing changes.
- With another clock, such as `new SystemClock(new DateTimeZone('Africa/Cairo'))`, the next section converts the old times. Your application must then change as well:
  - Convert `occurredAt` to the time zone of the user before you show it. Remove code that corrected the wrong time zone.
  - Your own SQL gets other results from conditions such as `occurred_at >= '2026-07-10 00:00:00'` and from `DATE(occurred_at)`. Use the limits of the day in UTC.
  - The dates that you pass to `find()` need the right time zone, because they are now converted to UTC.

If your own code filled the AuthoritativeAudit log, find out which time zone it used as well. The outbox and DeliveryOperations always used UTC.

If a time zone is not UTC, check that the database knows its rules. Use your time zone, with one summer date and one winter date:

```sql
SELECT CONVERT_TZ('2026-07-10 12:00:00', 'Africa/Cairo', '+00:00') AS summer,
       CONVERT_TZ('2026-01-10 12:00:00', 'Africa/Cairo', '+00:00') AS winter;
```

For Cairo, the right answers are `09:00:00` in summer and `10:00:00` in winter. If the answer is `NULL` or wrong by an hour, the time zone tables of the server are missing or too old. Load them again, as the manual of [MySQL](https://dev.mysql.com/doc/refman/8.4/en/time-zone-support.html) or [MariaDB](https://mariadb.com/docs/server/reference/data-types/string-data-types/character-sets/internationalization-and-localization/time-zones) describes. An offset such as `+02:00` works without these tables, but it is right only if the clock always had this offset.

### The AuthoritativeAudit log

Skip this part if your application never wrote to the table `maa_event_logging_authoritative_audit_log`.

If the log is in the same database as the outbox, count the events of the log that the outbox does not know:

```sql
SELECT COUNT(*) AS only_in_log
FROM maa_event_logging_authoritative_audit_log l
LEFT JOIN maa_event_logging_authoritative_audit_outbox o ON o.event_id = l.event_id
WHERE o.event_id IS NULL;
```

- **`0`, or only events whose outbox rows you deleted:** Copy the log as section 5 shows. An event without its outbox row gets the risk level `UNKNOWN`, because `v1.0.0` stored it only in the outbox.
- **Your code gave the log its own event IDs:** Do not copy the log, or each of these events appears twice. Follow [the next part](#let-the-worker-fill-the-log).

If the log is in another database, on the same server or on another one, follow the next part as well.

If you deleted old rows of the log but kept them in the outbox, the worker brings them back. To prevent this, add a date to the last statement of the copy, such as `AND o.created_at >= '2026-01-01'`.

### Let the worker fill the log

In the two cases above, the worker fills the new log from the outbox, and these steps change section 5:

1. In the copy, leave out the statement for the log. In step 5, leave out the last row.
2. If the log is in another database:
   - Leave the log out of the `RENAME`. In its own database, rename the old log and create the new table from the same schema file.
   - In the database of the outbox, drop the empty log table that step 3 creates.
   - In the last statement of the copy, replace the line `WHERE l.event_id IS NULL` with `WHERE TRUE`, and remove the line `LEFT JOIN`.
   - Give the worker the connection to the log as `logPdo:`, and create the reader with the same connection, as the [Usage Guide](USAGE_GUIDE.md#make-authoritative-audit-events-readable) shows.
3. If you ever deleted outbox rows, their events are only in the old log, and the worker cannot copy them. Copy them after step 5 and before you start the application. First [run the worker](#6-run-the-outbox-worker) until `$worker->status()` shows no waiting and no set aside event. Then run the next block in the database of the log. Replace the first `+00:00` with the time zone of your log, and run it from a file, as the copy in section 5:

```sql
SET SESSION sql_mode = CONCAT_WS(',', NULLIF(@@SESSION.sql_mode, ''), 'STRICT_TRANS_TABLES');

INSERT INTO maa_event_logging_authoritative_audit_log
      (event_id, actor_type, actor_id, action, target_type, target_id, risk_level, changes, ip_address,
       user_agent, correlation_id, occurred_at)
SELECT l.event_id, l.actor_type, l.actor_id, l.action, l.target_type, l.target_id, 'UNKNOWN', l.changes, l.ip_address,
       l.user_agent, l.correlation_id, CONVERT_TZ(l.occurred_at, '+00:00', '+00:00')
FROM old_maa_event_logging_authoritative_audit_log l
LEFT JOIN maa_event_logging_authoritative_audit_log n ON n.event_id = l.event_id
WHERE n.event_id IS NULL
ORDER BY l.id;
```

   If your code gave the log its own event IDs, the database cannot know which events the worker has already copied. Add a condition that selects only the events without an outbox row, such as `AND l.occurred_at < '2026-01-01'` if you deleted the rows by age. Without it, events appear twice.

   When you run the block again, it must copy no event. With the same event IDs in the log and the outbox, this shows that the new log has every event.

These events get a new `id`. Keep the old log for good if you need the IP addresses and user agents of the others, because the outbox does not have them.

To go back with a log in another database, leave the log out of the `RENAME` in section 7 as well. In its own database, drop the new log and give the old one its name back.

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

**3.** Create the new tables from the files of your domains in [`schema/`](../../schema/README.md). If you changed the old tables yourself:

- **Columns and indexes:** Add them to the new tables now, and the columns also to the statements of the copy.
- **Triggers:** They moved with the old tables. Remove them there, and create them on the new tables only after step 5, or they run for every copied event.
- **Foreign keys on an ID column,** such as `actor_id`: They are no longer possible, because these columns are now text.
- **Foreign keys on a column that you added:** Create them on the new table now, under another constraint name, because the old table keeps the old one.
- **Foreign keys of other tables to an event table:** They now lead to the `old_` table. After step 5, remove them and create them again for the new table.

**4.** Copy the events. Save this block as a file, set the two time zones in it, `+00:00` for UTC or the one that you found in section 4, and run the file in one session with a tool that stops at the first error, such as `mysql your_database < copy.sql`. Do not paste it into an interactive client: that continues after an error and stores an incomplete copy.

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

If a domain had another clock, write its time zone directly into the statement of that domain. If your clock changed its time zone at some point, copy the events before and after that point with two statements that differ in the time zone and have a `WHERE occurred_at < …` and a `WHERE occurred_at >= …`.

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

If the copy failed or a number differs, start again: drop the new tables, which are those without `old_` in their names, correct the cause and repeat steps 3 to 5. The old tables are unchanged.

**6.** Start the application with the new code, and [run the worker](#6-run-the-outbox-worker).

What to know about the copied events:

- They keep their `id` and `event_id`, except in a log that the worker filled.
- When clocks went back, one hour of local time happened twice. For these events the database has to choose one of the two, so they can be one hour off.
- A saved position of `read()` stays valid if the time zone was UTC. Otherwise convert its time as well.
- The stored metadata does not change. `v1.0.0` redacted nothing in the five domains other than AuthoritativeAudit, and removed only the query from the referrer path of AuditTrail. If your application recorded passwords, tokens, one-time codes, session IDs or links with a secret in their path, remove them from the old and the new tables.

## 6. Run the outbox worker

The first runs also copy the old events that the log does not have. Until then, a reader does not show them. Repeat the first run until no event is due:

```php
do {
    $result = $worker->run(limit: 500);
} while ($result->copied + $result->failed > 0);
```

A failed event is tried again later. From now on, run the worker regularly, and watch `$worker->status()`, as the [Usage Guide](USAGE_GUIDE.md#make-authoritative-audit-events-readable) shows.

## 7. Finish, or go back

When everything works, delete the `old_` tables. If the worker filled your log, read [what only the old log has](#let-the-worker-fill-the-log) first.

To go back, stop the application, drop the new tables, which are those without `old_` in their names, give the old ones their names back, and deploy the old code with the old package. If you moved triggers or foreign keys of other tables to the new tables, remove those foreign keys before you drop the tables, and create both again for the old tables at the end. Events that were recorded after the upgrade are only in the new tables, so save them first.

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
