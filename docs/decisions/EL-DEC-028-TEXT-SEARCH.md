# EL-DEC-028: Text search over every field

- **Decision ID:** EL-DEC-028
- **Status:** ACTIVE
- **Date:** 2027-01-01
- **Decision Authority:** Project Owner
- **Supersedes:** The part of "Narrower filters in SecuritySignals and DiagnosticsTelemetry" in the [Admin Query architecture](../architecture/ADMIN_QUERY_API_ARCHITECTURE.md#owner-decisions) that excluded route name, metadata, free text, IP address, user agent and duration
- **Scope / Concern:** How an administrative screen finds events by a part of their text, in all six domains
- **Canonical Contract / Current Owner:** [Package Reference §9](../../EVENT_LOGGING_PACKAGE_REFERENCE.md#text-search)

## Context

Admin Query filtered by exact values only, except the error message of DeliveryOperations. A screen with a search box, or a filter by a part of an action or an IP address, had to query the tables of the package itself.

## Decision

1. Every domain has `search`, which matches a part of any field of an event, and `contains`, which matches a part of one chosen field. Every field is offered, and the host decides which ones its users see.
2. Dates are not text. They keep their range filters, which combine with both.
3. The exact filters stay as they are.
4. The host gives dates in any time zone. No time zone of a host is built in.

## Rationale

- A choice of fields in the package would leave the next screen with its own SQL again.
- Separate names keep the exact filters, which use the indexes, apart from the ones that do not.

## Consequences

- No index serves these filters, so the database reads every row that the other filters leave. The schema does not change.
- `search` also reads the metadata and the payloads. A user who may search can learn from it what these contain, so the host decides who may search.
- The reports take the same filters.
