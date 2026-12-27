# EL-DEC-021: Delivery retries

- **Decision ID:** EL-DEC-021
- **Status:** ACTIVE
- **Date:** 2026-12-27
- **Decision Authority:** Project Owner, who left the choice of the design to the implementation: easy to use, robust, and true to the idea of the package
- **Scope / Concern:** How a host retries a failed delivery with the help of DeliveryOperations
- **Canonical Contract / Current Owner:** [Package Reference §10](../../EVENT_LOGGING_PACKAGE_REFERENCE.md#delivery-retries)

## Context

[EL-DEC-017](EL-DEC-017-NOTHING-MOVES-PAST-THE-FIRST-RELEASE.md) requires that the package computes the next attempt and finds the deliveries that are due and those that failed permanently, while the host sends. The events of one delivery had nothing reliable in common: the correlation ID is optional, and several deliveries of one request share it.

## Decision

1. A DeliveryOperations event can have a `delivery_id`, which the host chooses and gives to every event of one delivery. Without it, a delivery is not retried.
2. After a failed attempt, `afterFailure()` returns the status and time to record: `RETRYING` with the time of the next attempt, or `FAILED_PERMANENT` when no attempt is left. The host records them with `record()`.
3. By default, a delivery has five attempts, the first one included, with waits of 1, 5, 15 and 60 minutes. The host can give other waits. Each wait must be longer than the one before, and their number sets the number of attempts.
4. `claimDue()` returns the deliveries whose time has come. Before it returns one, it stores a new event with the status `SENDING` and the number of the attempt. When this event cannot be stored, the delivery is not returned.
5. A claim ends after a time that the host can set, 10 minutes by default. When no other event of the delivery was recorded until then, it is due again, as the next attempt. After the last attempt, the package records `FAILED_PERMANENT` instead.
6. `failedPermanently()` returns the deliveries whose last event has the status `FAILED_PERMANENT`.
7. The last event of a delivery is its state. No event is changed, and there is no queue table.

## Rationale

- Recording in this domain fails open. If the next attempt depended only on the events of the host, a database that accepts no events would let the host send the same message again and again. A claim that must be stored first keeps the number of attempts limited.
- The claim also keeps two runs from sending the same delivery.
- A queue table would be a second source for the state of a delivery, and hosts that need a queue have one.

## Consequences

- Sending stays with the host, and so does the content of the message.
- A message can still be sent twice, when it was sent but the result was not recorded before the claim ended. Only an idempotency key at the provider prevents that.
- `claimDue()` runs its own transactions, like the outbox worker and the archivers.
