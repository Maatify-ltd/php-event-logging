# Admin Query API Roadmap

This document records the last two phases of the Admin Query work and the rules for further work. Phases 0 to 6 are complete: all six logging domains have Admin Query and reports, and the use by a host is documented and checked. The [architecture](../architecture/ADMIN_QUERY_API_ARCHITECTURE.md) describes the result.

Nothing here authorizes an implementation, a tag or a release. [EL-DEC-017](../decisions/EL-DEC-017-NOTHING-MOVES-PAST-THE-FIRST-RELEASE.md) required both phases before the first release.

## Phase 5 — Reporting and dashboard summary contracts

**Status:** Complete. The Owner approved the design for all six domains in [EL-DEC-019](../decisions/EL-DEC-019-REPORTS.md).

It covered the [reports](../architecture/ADMIN_QUERY_API_ARCHITECTURE.md#reports) of all six domains: counts, trends and summaries that fit each domain.

The work proceeded one domain at a time, each with its own implementation, tests, documentation and review:

1. AuditTrail: implemented
2. BehaviorTrace: implemented
3. SecuritySignals: implemented
4. AuthoritativeAudit: implemented
5. DiagnosticsTelemetry: implemented
6. DeliveryOperations: implemented

A query across domains needs a separate architecture decision. Reporting must not be mixed into changes of Admin Query pagination.

## Phase 6 — Host integration documentation and validation

**Status:** Complete. The documentation and the check of the host repositories are part of the closure work in EL-DEC-017.

- The [Usage Guide](../guides/USAGE_GUIDE.md#show-events-in-your-application) and [example 20](../../examples/20-admin-endpoint.php) show how a host authorizes, filters, sorts, pages and exposes Admin Query and the reports. Controllers, routes, permissions, screens, translated text and exports stay with the host.
- The maintained host repositories were searched for the [removed pagination wrapper](../architecture/ADMIN_QUERY_API_ARCHITECTURE.md#the-earlier-pagination-wrapper-stays-removed) on 2026-12-28. None uses it, so nothing has to move to Admin Query.
- None of them uses this package yet. Those that log events use `maatify/event-logging` `v1.0.0`, and record DeliveryOperations events through its recorder. The [upgrade guide](../guides/UPGRADE_FROM_EVENT_LOGGING_1.0.md) covers every type of that version. Each host moves in its own repository.

## Rules for both phases

1. The work stays separate from recording and from cursor reads, and does not change them as a side effect.
2. Every contract change is intentional, tested and listed in `CHANGELOG.md`, within the limits of [EL-DEC-008](../decisions/EL-DEC-008-PRE-STABLE-CONTRACT-FREEDOM.md).
3. Schema changes need separate approval.
4. The six domains stay isolated. AuthoritativeAudit stays fail-closed, and the other five stay fail-open at the recorder.
