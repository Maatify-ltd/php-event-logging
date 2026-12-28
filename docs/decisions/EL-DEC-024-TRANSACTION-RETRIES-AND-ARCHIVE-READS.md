# EL-DEC-024: Own transactions and reads with an archive

- **Decision ID:** EL-DEC-024
- **Status:** ACTIVE
- **Date:** 2026-12-28
- **Decision Authority:** Project Owner
- **Supersedes:** —
- **Scope / Concern:** Which transaction and pagination mechanics stay in this package although `maatify/php-persistence` owns the shared ones
- **Canonical Contract / Current Owner:** [Package Reference §2](../../EVENT_LOGGING_PACKAGE_REFERENCE.md#2-runtime-dependencies)

## Context

The pinned Package Building Standard §11 gives reusable transaction and pagination mechanics to `maatify/php-persistence`. A local implementation needs an approved decision that names what the library lacks. This package had its own transaction runner, and two needs that version 1.2 of the library does not cover:

1. **Conflicts with another connection.** [EL-DEC-023](EL-DEC-023-MARIADB-SUPPORT.md) item 6 requires that the outbox worker, the archivers and the delivery retries start such a transaction again. The library's runner does this only for a deadlock (error 1213) in the work itself, and at most three times. It does not do it for the error 1020 of MariaDB or for a conflict at the `COMMIT`, and it cannot set `READ COMMITTED` before each try.
2. **One page from two tables.** A page that includes the archive reads two tables, and the library's paginator adds its order and limit only to the merged result. Without a limit for each table, the server would have to read and sort every event of both tables for each page.

## Decision

1. `maatify/php-persistence` starts, commits and rolls back every transaction that this package owns. The package never calls these methods of PDO itself.
2. The package keeps only the loop around it: up to five tries in all, only for the errors 1020 and 1213, with `READ COMMITTED` set before each try where a job needs it. The runner's own retries stay off, so that only one of the two repeats the work. There is no further try when the transaction is still open after the rollback, or when PDO reports a failed start or `COMMIT` only as `false`, which names no error.
3. The package never joins a transaction of the host in these jobs. It checks this itself, because the runner would join it.
4. The package keeps the limit for the rows that a page takes from each table. The paginator still decides the page and applies the final order, limit and offset.
5. When a released version of the library covers one of these needs, the package uses it and removes its own code.

## Rationale

- These two needs come from how this package shares work between runs, and from its archive tables. They are therefore outside the scope of the shared library.
- With one owner of the transaction control, a correction there reaches this package with an update.

## Consequences

- The storage exception keeps the library's `TransactionExecutionException` as its previous exception when PDO reports a failed start or `COMMIT` only as `false`, and when an archiver or the delivery retries get a connection with an open transaction or without autocommit. A `PDOException` that PDO throws stays the previous exception. The outbox worker checks its connections itself, and its storage exception for them has no previous one.
- A change of the library's page size rules needs the same change in the limit for each table.
