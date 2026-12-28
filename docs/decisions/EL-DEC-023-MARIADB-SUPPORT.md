# EL-DEC-023: MariaDB support

- **Decision ID:** EL-DEC-023
- **Status:** ACTIVE
- **Date:** 2026-12-28
- **Decision Authority:** Project Owner
- **Supersedes:** required item 3 of [EL-DEC-009](EL-DEC-009-FIRST-RELEASE-SCOPE.md), which named only MySQL
- **Scope / Concern:** Which databases the package supports, and how they stay equal for the host
- **Canonical Contract / Current Owner:** [Package Reference §12](../../EVENT_LOGGING_PACKAGE_REFERENCE.md#12-database-schema)

## Context

Many PHP applications run on MariaDB, and the package was written for MySQL only. On MariaDB, it lost events with deeply nested metadata, some queries of DeliveryOperations read the whole table, and two archive runs did not share their work.

## Decision

1. The package supports MySQL from version 8.0 and MariaDB from version 11.4, before the first release.
2. Both use the same code, the same schema files and the same public API. The host has nothing to configure.
3. Metadata and payloads may have at most 31 nested levels on every database. This is the limit of MariaDB 11.4 and 11.8.
4. Queries choose an index with `FORCE INDEX`, which both databases follow, and not with optimizer hints, which MariaDB 11.4 ignores.
5. CI runs the Integration suite on MySQL 8.0 and 8.4 with every supported PHP version, and on MariaDB 11.4, 11.8 and 12.3 with the lowest one.
6. The outbox worker, the archivers and the delivery retries start a transaction of their own again when the database refuses it only because of another connection. MariaDB does this more often than MySQL from version 11.8 on.
7. The Package Reference names each difference that a host can notice.

## Rationale

- One limit for the nested levels means that an event that is stored on one database is also stored on the other. Metadata with more than 31 levels is not expected in practice. A fail-open domain still records such an event, with an error marker in place of the metadata.
- MariaDB 11.4 and later are the versions that were tested. Older ones may work, but nothing proves it.
- The code for PHP does not depend on the database, so one PHP version is enough for MariaDB.

## Consequences

- The archivers and the delivery retries need the indexes `idx_*_time` and `idx_delivery_ops_delivery` of the schema files under these names. Without them, they fail instead of being slow.
- A version of MariaDB that appears later is added to CI before the documents name it as tested.
