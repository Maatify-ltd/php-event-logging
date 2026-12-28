# Event Logging Schema Layout

[Storage and Schema](../docs/architecture/STORAGE_AND_SCHEMA.md) explains the design rules, and the [Package Reference](../EVENT_LOGGING_PACKAGE_REFERENCE.md#archiving-and-retention) covers archiving and retention.

This directory holds one SQL file per logging domain, and one for each optional archive table. Each file's header records the policies of its tables. [`basic-tables.sql`](basic-tables.sql) is a copy of the six domain files in one, for a new database.

## Canonical table names

| Domain | Schema file | Table |
| --- | --- | --- |
| AuthoritativeAudit | [`schema.maa_event_logging_authoritative_audit.sql`](schema.maa_event_logging_authoritative_audit.sql) | `maa_event_logging_authoritative_audit_outbox`, `maa_event_logging_authoritative_audit_pending`, `maa_event_logging_authoritative_audit_log` |
| AuditTrail | [`schema.maa_event_logging_audit_trail.sql`](schema.maa_event_logging_audit_trail.sql) | `maa_event_logging_audit_trail` |
| SecuritySignals | [`schema.maa_event_logging_security_signals.sql`](schema.maa_event_logging_security_signals.sql) | `maa_event_logging_security_signals` |
| BehaviorTrace | [`schema.maa_event_logging_behavior_trace.sql`](schema.maa_event_logging_behavior_trace.sql) | `maa_event_logging_behavior_trace` |
| DiagnosticsTelemetry | [`schema.maa_event_logging_diagnostics_telemetry.sql`](schema.maa_event_logging_diagnostics_telemetry.sql) | `maa_event_logging_diagnostics_telemetry` |
| DeliveryOperations | [`schema.maa_event_logging_delivery_operations.sql`](schema.maa_event_logging_delivery_operations.sql) | `maa_event_logging_delivery_operations` |
| AuthoritativeAudit log archive, optional | [`schema.maa_event_logging_authoritative_audit_log_archive.sql`](schema.maa_event_logging_authoritative_audit_log_archive.sql) | `maa_event_logging_authoritative_audit_log_archive` |
| AuditTrail archive, optional | [`schema.maa_event_logging_audit_trail_archive.sql`](schema.maa_event_logging_audit_trail_archive.sql) | `maa_event_logging_audit_trail_archive` |
| SecuritySignals archive, optional | [`schema.maa_event_logging_security_signals_archive.sql`](schema.maa_event_logging_security_signals_archive.sql) | `maa_event_logging_security_signals_archive` |
| BehaviorTrace archive, optional | [`schema.maa_event_logging_behavior_trace_archive.sql`](schema.maa_event_logging_behavior_trace_archive.sql) | `maa_event_logging_behavior_trace_archive` |
| DiagnosticsTelemetry archive, optional | [`schema.maa_event_logging_diagnostics_telemetry_archive.sql`](schema.maa_event_logging_diagnostics_telemetry_archive.sql) | `maa_event_logging_diagnostics_telemetry_archive` |
| DeliveryOperations archive, optional | [`schema.maa_event_logging_delivery_operations_archive.sql`](schema.maa_event_logging_delivery_operations_archive.sql) | `maa_event_logging_delivery_operations_archive` |

## Applying the schema

The package does not run migrations. Apply `basic-tables.sql`, or only the files of the domains you use, with your own migration tooling. An archive table is needed only to archive events. It must be in the database of its original table and always have the same columns. If you have tables of `maatify/event-logging` 1.0.0, follow the [upgrade guide](../docs/guides/UPGRADE_FROM_EVENT_LOGGING_1.0.md). AuthoritativeAudit needs the three tables of its first file. If its log is in another database, create that whole file there as well, or only the log table. The archive table then belongs there too.

## Ownership

Each domain has its own storage model and failure policy, so there is no shared generic log table. The files of the domains and archives are the source, and `basic-tables.sql` must always equal the domain files, which a test checks.
