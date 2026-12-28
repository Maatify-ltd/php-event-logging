# Deferred Scope

This document owns the capabilities that the package does not have yet. [EL-DEC-017](../decisions/EL-DEC-017-NOTHING-MOVES-PAST-THE-FIRST-RELEASE.md) requires all of them before the first release and sets their order. Nothing here is implemented, except where a section says so. Nothing here authorizes an implementation: the Owner approves the design of each item first.

## Reporting and dashboards

All six domains have [reports](../../EVENT_LOGGING_PACKAGE_REFERENCE.md#reports), as [EL-DEC-019](../decisions/EL-DEC-019-REPORTS.md) decided. A query across domains would need its own Owner decision.

## Archiving and retention

All six domains have an [archive](../../EVENT_LOGGING_PACKAGE_REFERENCE.md#archiving-and-retention), as [EL-DEC-020](../decisions/EL-DEC-020-ARCHIVING-AND-RETENTION.md) decided. In AuthoritativeAudit, only the log can be moved and nothing is deleted. The outbox stays the authoritative record, so losing the archive loses no audit evidence.

The package works correctly without archiving. Archiving to MongoDB is rejected, and partitioning is not part of the design.

The host sets the retention period, and can change it at any time without a schema change. These are starting points, not rules:

| Domain | Days | Reason |
|---|---|---|
| AuthoritativeAudit | Never deleted by the package | Legal and compliance duties |
| AuditTrail | 90 | High volume |
| SecuritySignals | 180 | Security investigations |
| BehaviorTrace | 180 | Accountability |
| DiagnosticsTelemetry | 30 | Short technical value |
| DeliveryOperations | 180 | Disputes with providers |

When a person asks for erasure, prefer to anonymize events in the five fail-open domains, and do not remove governance history. The host must document its own policy, because the legal duty depends on where it operates.

## Delivery retries

DeliveryOperations has [retries](../../EVENT_LOGGING_PACKAGE_REFERENCE.md#delivery-retries), as [EL-DEC-021](../decisions/EL-DEC-021-DELIVERY-RETRIES.md) decided. Sending stays with the host. A queue table and message content are not part of the design.

## Further test measurements

The required gates measure [coverage and mutation score](../../TESTING_STRATEGY.md#coverage-and-mutation-testing), as [EL-DEC-022](../decisions/EL-DEC-022-COVERAGE-AND-MUTATION-TESTING.md) decided. One step is missing: the tests that raise the mutation score of every part to 95%, and then this minimum in the gate.

## Never part of this package

These always belong to the host:

- controllers, routes, middleware and user interfaces, including every dashboard and report screen;
- permissions for viewing events, and finding out who the actor is;
- exports, translated text, and the names behind actor IDs;
- orchestration that is specific to one host, and analysis across systems.
