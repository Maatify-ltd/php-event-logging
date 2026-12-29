# Testing Strategy

This document describes every verification gate of `maatify/php-event-logging`, the local command that runs it,
and the job in [`.github/workflows/ci.yml`](https://github.com/Maatify-ltd/php-event-logging/blob/main/.github/workflows/ci.yml)
that runs the same command.

The repository is a reusable Composer library and deliberately does not track `composer.lock`. Dependency
resolution therefore uses `composer update`; the generated lock file is temporary and must not be committed.

## Prerequisites

- PHP 8.4, 8.5 or 8.6 with `ext-json`, `ext-mbstring` and `pdo_mysql`.
- Composer 2.10 or later. CI pins 2.11.3.
- Docker with Docker Compose, for the gates that use a database: Integration, Coverage, Mutation testing and the Consumer
  Verification Harness. The PHP test runner itself never runs in Docker.
- Xdebug, for the Coverage and Mutation testing gates only, and `ext-pcntl` for Mutation testing.
- `actionlint` for the workflow gate.

## Gates

Run the commands from the repository root, after
`composer update --no-interaction --prefer-dist --no-progress`.

| Gate | Local command | CI job |
|---|---|---|
| Composer manifest | `composer validate --strict` | Quality |
| Platform requirements | `composer check-platform-reqs` | Every PHP job; the Harness checks its own consumer project |
| PSR-4 autoload | `composer dump-autoload --optimize --strict-psr` | Quality |
| PHP syntax | `find src tests examples .php-cs-fixer.dist.php -type f -name '*.php' -print0 \| xargs -0 -n 1 php -l` | Quality |
| PHP style, without changing files | `composer format:check` | Quality |
| PHPStan, level max, on `src`, `tests` and `examples` | `composer analyse` | Quality, Latest, Lowest |
| Dependency audit | `composer audit --no-interaction --abandoned=fail` | Quality |
| Unit | `composer test:unit` | Latest, Lowest |
| Regression, including the schema and PHP range checks | `composer test:regression` | Latest, Lowest |
| Integration on real MySQL and MariaDB | `composer test:integration` | Integration, Lowest |
| [Coverage](#coverage-and-mutation-testing) of all suites | `composer test:coverage` | Coverage |
| [Mutation testing](#coverage-and-mutation-testing), for each part of `src/` | `composer test:mutation -- <part>` | Mutation Testing |
| Consumer Verification Harness and examples | `composer test:consumer` | Consumer Verification Harness |
| Workflow lint | `actionlint`, which checks every workflow file | Workflow Lint |
| Whitespace | `git diff --check <base-sha> <head-sha>` | Whitespace |
| Release artifact, only for a release | `composer verify:release -- <version> <full-commit-sha>` | [Release Artifact Verification](#release-artifact-verification), started by hand |
| Published artifact, only after a release | `composer verify:published -- <version> <full-commit-sha> <qualification-file> <acceptance-file>` | None, run by hand as [Published Artifact Verification](#published-artifact-verification) |

`composer format` applies the style with PHP CS Fixer and the non-risky ruleset in
[`.php-cs-fixer.dist.php`](https://github.com/Maatify-ltd/php-event-logging/blob/main/.php-cs-fixer.dist.php).

`composer test` runs Unit, Regression and Integration.

The `CI Gate` job is the only check that branch protection needs. It fails when any required job fails, is
cancelled, or is skipped although the change is relevant.

## What the tests must prove

These rules apply to every change. A new domain, filter, exception or extension point needs the tests of its row.

| Subject | The tests must prove |
|---|---|
| Commands and request DTOs | Required fields, rejection of invalid values and structures, limits, and immutability |
| Result DTOs | Construction, null handling, date format, and the exact JSON keys and values |
| Policies and sanitizers | Allowed and normalized values, rejected input, metadata size limits, and the treatment of secrets that the [Package Reference](EVENT_LOGGING_PACKAGE_REFERENCE.md#metadata-and-secrets) gives each domain in metadata, payloads, URL queries and URL paths |
| Recorders | Both ways to record, one-time codes and session secrets that never reach a writer, the injected clock, the policy and sanitizers applied before writing, and the DTO that reaches the writer |
| Factories, providers and container definitions | In all six domains, each one builds the right reader, which reads the table of its domain on the host's connection. Each one also builds the right recorder and passes on the host's connection, clock and policy, where it accepts one. The five fail-open domains also receive the optional logger, and AuthoritativeAudit accepts none |
| Outbox worker | On a real database: a recorded event becomes readable with every value unchanged, no committed event is missed, copying twice leaves one row, a failed event is tried again and then set aside without stopping the others, a held event is skipped, an unreachable database counts no attempt, the outbox and the pending table stay on their own connection when the log is in another database, an account needs exactly the documented privileges, an event that MySQL cannot return whole counts as a failed attempt when the log has its own connection, and `max_allowed_packet` also limits the form in which MySQL stores a payload |
| Archiving and retention | On a real database: only events older than the given age are moved or deleted, a moved event keeps every value, a failed batch changes nothing and keeps the batches before it, nothing is moved to an archive table with different columns, a held event is skipped, two runs at the same time share the events, neither a run nor a recorder waits for the other, an account needs exactly the documented privileges, and a run throws and changes nothing without the named index or with a binary log of statements. A reader that includes the archive returns the same pages, cursor reads and reports as before the events were moved. In AuthoritativeAudit, the outbox stays unchanged, an event that was copied again after it was archived only leaves the log, and one large payload does not stop reading |
| Delivery retries | On a real database: the waits and the number of attempts are kept, only the last event of a delivery counts, a late failure of an older attempt starts nothing and adds no attempt, archiving makes no finished delivery due again, a claim keeps every detail of the delivery and changes no event, one of two runs at the same time starts an attempt and never both, when the host records another event of the delivery during a claim at most one does and a later run gets the delivery only if it is still due, a delivery whose claim cannot be stored is not returned, a claim without a result ends and counts as an attempt, permanent failures are found, an account needs exactly the documented privileges, and a missing index or a binary log of statements claims nothing |
| Upgrade from `maatify/event-logging` 1.0.0 | On a real database, with the statements that the tests read from the [guide](docs/guides/UPGRADE_FROM_EVENT_LOGGING_1.0.md) itself: every stored value and ID is kept, local times become UTC, the log gets its risk level, the worker copies only what the log does not have, a log that is not copied is filled by the worker and gets the events that only the old log has, a failed copy changes nothing, going back restores the old tables, the time zone check has the answers that the guide names, and the PHP examples run. Without a database: the table of names leads from every type of that version to exactly its new name, and `record()`, the commands and the query DTOs keep the name of every argument |
| AuthoritativeAudit failures | Invalid input and every storage failure reach the caller as the documented exception, nothing is swallowed, and there is no fallback logger |
| Failures in the other five domains | The recorder never throws, whatever the failure. Only PHP itself rejects an argument of the wrong type before the recorder runs. A fallback logger that is present receives the expected report, with the right level and content, for a failed recording and for dropped or replaced data. The formatted output of a real logger contains no message or trace of the exception or of those before it, except the fixed reason of an event that the package's own command rejects, and only the codes that the [Package Reference](EVENT_LOGGING_PACKAGE_REFERENCE.md#7-failure-behavior) allows. Recording also stays fail-open when there is no logger and when the logger itself fails. The report never causes another recording. A repository that is called directly still throws |
| Repositories, without a database | SQL and parameters, filters, cursor conditions, order, and the translation of database failures |
| Repositories, on a real database | The shipped `schema/*.sql` files, writing and reading in all six domains, every kind of filter, date boundaries, cursor order when events share a time, limits, corrupt JSON, the caller's transaction and storage failures |
| Admin Query | [Agreement between counts, filters and events](docs/architecture/ADMIN_QUERY_API_ARCHITECTURE.md#design-rules) in every domain, what a metadata filter matches for each kind of value, and the documented differences between MariaDB and MySQL |
| Reports | On a real database: the same number of events as a page with the same filters, for every filter; both ends of the range; events without an actor, an actor ID, an entity type, an IP address, a route name, a provider or an error code; the average and longest duration, with and without events that have none; AuthoritativeAudit events before and after the worker has copied them; every interval when the clock changes, in a session with another time zone; periods without events; and the longest trend. Without a database: time zones that skip or repeat midnight, an hour or a day, and rejection of invalid arguments before any query |
| Architecture | No generic logger, recorder, event DTO, reader, repository or table, no host or framework code, no routes or user interface, only typed accessors in the providers, apart from `withRequestContext()` in the one for recording, and isolated domains |
| Public contract | Signatures, factory and accessor names, exception classes and the root namespace change only on purpose. `read()` stays covered in every domain. [`public-contract.txt`](tests/Fixtures/public-contract.txt) holds every public signature as PHP declares it, with what the host can inherit but without PHPDoc types, and a change of the contract updates it in the same pull request. The Package Reference lists every public type and names every method of the interfaces |

- A mocked connection is enough for SQL, parameters and exception translation. It cannot replace a real database for the schema, JSON functions, native prepared statements or indexes.
- Recorders, readers, factories, the providers and repositories are the critical path and must always be covered.
- Package behavior must not change only to make a test easier.
- Tests and examples stay at package level and use no framework or host application.
- Until the first Stable release, the contract tests describe the current contract, and a change that [EL-DEC-008](docs/decisions/EL-DEC-008-PRE-STABLE-CONTRACT-FREEDOM.md) allows updates them in the same pull request. After that release they protect the released contract.

Test classes end with `Test`. Test methods start with `test` or use the `#[Test]` attribute.

## Coverage and mutation testing

[EL-DEC-022](docs/decisions/EL-DEC-022-COVERAGE-AND-MUTATION-TESTING.md) sets both minimums. Neither gate replaces the
table above: a line that runs, or a changed line that a test notices, does not prove that the behavior is right.

**Coverage.** `composer test:coverage` runs Unit, Regression and Integration together, and fails when they run less than
95% of the lines in `src/`. Test classes use no `#[CoversClass]` or `#[CoversNothing]`, because these attributes hide
lines that a test really runs, and mutation testing then leaves this test out.

**Mutation testing.** [Infection](https://infection.github.io/) makes one small change at a time to a covered line, such
as `<` instead of `<=`, and runs the tests that cover the line. When no test fails, the change *escaped*, and a check is
probably missing. The gate fails when the tests notice less than 95% of the changes in one part.
[`infection.json5`](infection.json5) holds this minimum, and says why the changes that still escape need no test.

A change can make a loop endless, so it also counts as noticed when one test then runs longer than a minute, or when its
tests together run far longer than they normally do. The gate also fails when the result cannot be trusted: when a test
process cannot connect to its database, or when a change could not be judged because its tests normally need longer than the `timeout`
in `infection.json5`.

Tests use no `#[RunInSeparateProcess]` or similar attribute. Such a test always fails in mutation testing, so every change
would look noticed. A test that needs a new PHP process starts it itself.

A part is the directory of one domain, or `Shared` for all other directories of `src/`:

```bash
composer test:mutation -- AuditTrail
```

The output shows every change that escaped. Options for Infection can follow the part, for example `--threads=2`
to use less of the computer.

In a pull request, every escaped change on a line that the pull request adds or changes is reviewed, even when the gate
passes. It gets a test, unless it does not change what the code does.

## Before a release

This gate applies to every release, an RC included, as [EL-DEC-027](docs/decisions/EL-DEC-027-GATE-BEFORE-EVERY-RELEASE.md) decides. All gates above must pass on the exact commit to be released, including Integration on real MySQL and MariaDB and every example. CI skips the jobs that test the package when a commit changes no file that they use. If these jobs were skipped for the commit to be released, start the CI workflow by hand on `main`, which runs every job. The documentation must match the code, and the public contract must have no unintended change. The [release closure sequence](https://github.com/Maatify-ltd/php-event-logging/blob/main/docs/blueprints/PRE_RC_RELEASE_CLOSURE_SEQUENCE.md) owns the full list. Passing the gates does not authorize a release.

The evidence stays in Git and pull requests. It does not become a document in this repository.

## Real database servers

`composer test:integration`, `composer test:coverage`, `composer test:mutation` and `composer test:consumer` start
their own database server and need no setup. All use
[`tests/Infrastructure/with-mysql.sh`](tests/Infrastructure/with-mysql.sh) and [`compose.yaml`](tests/Infrastructure/compose.yaml), which:

1. check the prerequisites;
2. start MySQL 8.0.46, or the image that `EVENT_LOGGING_TEST_DATABASE` names, under a unique Compose project, on a free loopback port, with a random password,
   in-memory storage, a binary log in the default format of the server, and `max_allowed_packet` of 8 MB;
3. wait until the test user can run a query;
4. print the version of the server and run the command;
5. fail if the command left a table behind, or if the server refused a connection because too many were open;
6. remove the server, whether the command passed or failed.

Mutation testing runs several test processes at the same time. [`tests/bootstrap.php`](tests/bootstrap.php) gives each of
them its own new database on the same server. Step 5 does not look for tables in these databases, because a change that
is tried can stop a test before it removes them.

Set `EVENT_LOGGING_TEST_DATABASE` to run against another Docker image of MySQL or MariaDB:

```bash
EVENT_LOGGING_TEST_DATABASE=mariadb:11.4.14 composer test:integration
```

The Integration job of CI runs on `mysql:8.0.46` and `mysql:8.4.13` with every PHP version, and on `mariadb:11.4.14`,
`mariadb:11.8.10` and `mariadb:12.3.4` with PHP 8.4. The other jobs run on `mysql:8.0.46`. A test that expects a
difference between the databases asks `MysqlTestDatabase::isMariaDb()`.

The script gives the command `EVENT_LOGGING_TEST_MYSQL_DSN`, `EVENT_LOGGING_TEST_MYSQL_USER` and
`EVENT_LOGGING_TEST_MYSQL_PASSWORD`. A test that finds one of them missing fails, and PHPUnit treats a skipped or
incomplete test as a failure, so missing infrastructure can never look like a pass.

To run part of the suite, pass PHPUnit options after `--`:

```bash
composer test:integration -- --filter RecorderToMysqlTest
```

## Consumer Verification Harness

`composer test:consumer` creates a clean Composer project twice, each time with a new database server, and installs
the package in it as a dependency. In each run:

- `composer check-platform-reqs` checks the dependencies installed in the consumer project;
- `verify.php` records a `DeliveryOperations` command through its own factory and compares the returned DTO
  with the values it sent;
- `verify.php` records all six domains through `EventLoggingProviderFactory` and through `EventLoggingBindings`,
  reads the events of the five fail-open domains back through the readers that each of them gives, and finds the
  `AuthoritativeAudit` event in the outbox, runs the outbox worker, and reads the event back as well. It also checks that
  `AuthoritativeAudit` fails closed and the other domains fail open when storage is gone;
- `verify.php` also records `AuthoritativeAudit` inside a transaction that the consumer owns, and checks from a second
  connection that the event is stored on commit, discarded on rollback, and that a failed write leaves the
  transaction open for the consumer;
- `verify.php` also starts four processes with `worker.php`, which copy audit events, claim deliveries and archive events
  from the same tables at the same time, and checks that together they handle each event exactly once;
- `examples.php` creates the tables from `basic-tables.sql` and the files of the archives. It runs the script of the
  [quick start](docs/guides/USAGE_GUIDE.md#quick-start) as it is in the guide, with another connection, and checks that
  the jobs of example 21 delete only the events that are older than their period;
- `examples.php` runs every file in `examples/` and checks its output and the rows it stores, then checks that
  the examples that store or read events exit with an error when the tables are missing. An example that is
  not listed there fails the run;
- `examples.php` copies examples 20 and 24 as their comments say, and checks the answers of the copies on a web server,
  also for invalid requests and without the tables.

## Release Artifact Verification

`composer verify:release -- <version> <full-commit-sha>` checks what a consumer would receive for one exact version,
such as `1.0.0-rc.1`. The checkout must be clean and at that commit. The command needs Git, `tar` and Composer, and no
network, database or `vendor/`. The workflow `Release Artifact Verification` runs the same command on `main`.

It builds the `git archive` and the `composer archive` of the commit, prints their SHA-256 hashes and those of the
release files, and checks the obligations that the pinned Library Presentation Standard §20.2 names:

| Obligation | The command checks |
|---|---|
| `RP-MANIFEST` | `composer.json` is valid, names this package and declares no other version |
| `RP-FILES` | Both archives contain every file of the commit except those that are only for the repository, all required files, and no secrets or development files |
| `RP-DIST` | Every file is identical to the commit, and no relative link in the documents is broken |
| `RP-CL-STRUCT` | `CHANGELOG.md` has one undated section for the version, and it is the newest |
| `RP-ID-TARGET`, `RP-INSTALL` | `README.md` names the version and shows how to install exactly that version |
| `RP-SEC-LIFECYCLE` | `SECURITY.md` names the version |

A pass is only the mechanical part. For `RP-ID-TARGET`, `RP-INSTALL`, `RP-SEC-LIFECYCLE`, `RP-NO-FALSE-PUB`,
`RP-TIME-SCOPE` and `RP-CL-SEMANTIC`, the Lead reads the release files and records the acceptance for the same commit and
version. The command fails for a version that the release files do not name.

Keep the output of the command and the acceptance. The next check needs both.

## Published Artifact Verification

After a version is published, this command checks that Packagist delivers exactly the qualified commit:

```bash
composer verify:published -- 1.0.0-rc.1 <full-commit-sha> qualification.txt acceptance.txt
```

- `qualification.txt` is the output of `composer verify:release` for this version and commit.
- `acceptance.txt` is the record in which the Lead accepted them. It must name the version and the full commit SHA. The
  command cannot judge what else it says.

The command needs Git, Composer, the network, a full clone that has the commit, not a shallow one, and a PHP version that
the package supports. It uses no settings of the user, no cache and no proxy. It installs the version in a new project and
checks that:

- the qualification is one complete and passed run for this version and commit, and its hashes of the release files match
  the commit. The hashes of the two archives only have to be there, because an archive can get another hash each time it is
  built;
- the acceptance names both in its own words. Lines that it shares with the qualification do not count. When one of the two
  files fails, nothing is installed;
- the release tag on GitHub is at the commit;
- Composer installed this version from the `dist` archive, and the reference is the commit. No decision allows a release
  that offers only the source, so the `dist` archive is required;
- the installed package has every file that the commit ships, each one identical, and no other file.

GitHub builds the `dist` archive from the commit of the tag, so the files are compared with the `git archive` of the qualification.

The output shows the evidence and `PASS` or `NOT PASS`. Keep it with the release. Each problem has a cause:

| Cause | Meaning | What to do |
|---|---|---|
| `INPUT` | A file is missing, incomplete or for another version or commit, or the clone does not have the commit or is shallow | Correct the input and run the command again |
| `CHANNEL` | The tag is correct, but the channel delivers something else | Correct the channel and run the command again. No new version is needed |
| `CONTENT` | The tag is at another commit | Publish a new version. Never move a tag |
| `UNDETERMINED` | Something failed, such as the network, or the tag was not found | Check whether the version is published, find the cause, and run the command again |

While the tag is wrong or cannot be read, every problem with the installed package has the cause of the tag. An
installation that fails is always `UNDETERMINED`.

A pass says nothing about whether the package works in an application. The Consumer Verification Harness checks that.

## Dependency and PHP versions

CI tests PHP 8.4, 8.5 and 8.6. Each job first runs
[`check-php.php`](tests/Infrastructure/check-php.php), which prints the installed PHP version and fails if it is not
a Stable release of the expected minor version.

The Latest, Integration, Coverage, Mutation Testing and Quality jobs resolve dependencies for the PHP version they run
on. `composer.json` sets `config.platform.php` to the minimum version, so these jobs remove that setting first. To do the same, work in
a disposable copy of the repository:

```bash
composer config --unset platform
composer update --no-interaction --prefer-dist --no-progress
```

These jobs and the Lowest job keep Composer's downloaded archives in a cache between runs, so that GitHub does not
refuse repeated downloads. The cache holds no `vendor/` directory, does not affect which versions are chosen, and is
not needed for a run to pass. The Consumer Verification Harness does not use it.

The Lowest job keeps the setting and resolves the oldest supported dependencies on PHP 8.4:

```bash
composer update --prefer-lowest --prefer-stable --no-interaction --prefer-dist --no-progress
composer check-platform-reqs
composer analyse
composer test
```

A local run proves only the PHP version it ran on.
