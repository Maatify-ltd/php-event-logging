# Storage and Schema

This document owns the design rules for storage. The [schema index](../../schema/README.md) lists the files and tables, and the header of each SQL file records the policies of its tables.

## Database

- MySQL and MariaDB are the only supported storage, in production and in tests. SQLite, MongoDB and Redis are not supported. The package does not write to two databases at once, with one exception: the outbox worker can copy AuthoritativeAudit events to a [log in another database](AUTHORITATIVE_AUDIT_PIPELINE.md#a-log-in-another-database).
- The minimum versions are MySQL 8.0 and MariaDB 11.4, as [EL-DEC-023](../decisions/EL-DEC-023-MARIADB-SUPPORT.md) decided. Both use the same schema files and the same queries. The [testing strategy](../../TESTING_STRATEGY.md#real-database-servers) names the exact versions that CI tests. MySQL 5.7, which earlier documents named, is not supported.
- The host creates and configures the `PDO` connection. The package never opens a connection or changes the database structure.

## Tables

- The prefix `maa_event_logging_` is mandatory. It keeps the package's tables apart from the host's.
- Every table belongs to one domain. A domain may have several tables, and AuthoritativeAudit has three. Every domain has an optional archive table with the suffix `_archive`, which must be in the same database as the original, so that an event moves in one transaction. There is no shared or generic event table.
- Fields that a search uses are typed columns. JSON holds only the additional details of an event.
- A domain stores only the context that its schema defines. AuthoritativeAudit, for example, has no request ID.
- Identifiers of actors, targets, entities, subjects and deliveries have no foreign keys, because the host owns those records. They are text that is compared exactly, as [EL-DEC-012](../decisions/EL-DEC-012-HOST-IDENTIFIERS-AS-TEXT.md) decided.
- Times are stored in UTC with microseconds. Converting them for display belongs to the host.
- Every table of events and every archive table has an index on time and ID, which the archivers need. The other indexes follow the way events are investigated: by actor, event name or kind, and correlation ID, and where the domain has them by entity, subject, target, request or severity, and DiagnosticsTelemetry also by route. DeliveryOperations has two more for its [retries](../../EVENT_LOGGING_PACKAGE_REFERENCE.md#delivery-retries): one for the last event of a delivery, and one for the events that are due.

## Reading rows

PDO can return a numeric column as text. A row mapper must accept such a value and convert it safely instead of requiring a PHP integer.

Every read uses one domain's tables. The [cursor design](PRIMITIVE_READ_QUERY_SUPPORT_DESIGN.md) and the [Admin Query architecture](ADMIN_QUERY_API_ARCHITECTURE.md) own the two ways to read. The latter also owns the reports.

The [Package Reference](../../EVENT_LOGGING_PACKAGE_REFERENCE.md#archiving-and-retention) describes archiving and retention, and the [Usage Guide](../guides/USAGE_GUIDE.md#choose-how-long-to-keep-events) suggests periods. The package works correctly without an archive. Partitioned tables are not part of the design.
