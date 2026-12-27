# EL-DEC-021: Delivery retries

- **Decision ID:** EL-DEC-021
- **Status:** ACTIVE
- **Date:** 2026-12-27
- **Decision Authority:** Project Owner, who left the choice of the design to the implementation: easy to use, robust, and true to the idea of the package
- **Supersedes:** for DeliveryOperations, the statement in the second item of [EL-DEC-020](EL-DEC-020-ARCHIVING-AND-RETENTION.md) that a run takes every event older than the given number of days
- **Scope / Concern:** How a host retries a failed delivery with the help of DeliveryOperations
- **Canonical Contract / Current Owner:** [Package Reference §10](../../EVENT_LOGGING_PACKAGE_REFERENCE.md#delivery-retries)

## Context

[EL-DEC-017](EL-DEC-017-NOTHING-MOVES-PAST-THE-FIRST-RELEASE.md) requires that the package computes the next attempt and finds the deliveries that are due and those that failed permanently, while the host sends. The events of one delivery had nothing reliable in common: the correlation ID is optional, and several deliveries of one request share it.

## Decision

1. A DeliveryOperations event can have a `delivery_id`, which the host chooses and gives to every event of one delivery. Without it, a delivery is not retried.
2. After a failed attempt, `afterFailure()` returns the status and time to record: `RETRYING` with the time of the next attempt, or `FAILED_PERMANENT` when no attempt is left. The host records them with `record()`.
3. By default, a delivery has five attempts, the first one included, with waits of 1, 5, 15 and 60 minutes. The host can give other waits. Each wait must be longer than the one before, and their number sets the number of attempts.
4. `claimDue()` returns the deliveries whose time has come. Before it returns one, it stores a new event with the status `SENDING` and the number of the attempt. When this event cannot be stored, the delivery is not returned.
5. A claim ends after a time that the host can set, 10 minutes by default. When no result was recorded until then, the delivery is due again, as the next attempt. After the last attempt, the package records `FAILED_PERMANENT` instead.
6. `failedPermanently()` returns the deliveries whose state is `FAILED_PERMANENT`.
7. The last event of a delivery is its state. Only a `RETRYING` or `SENDING` event with a lower attempt number than an earlier event does not count, because it is the late result of an old attempt. No event is changed, and there is no queue table.
8. Archiving never makes a finished delivery due again, and never adds it to the permanent failures. Where the retries need an event to see that its delivery is finished, this event leaves the original table after the others, even when it is old enough. The Package Reference has the exact rule.

## Rationale

- Recording in this domain fails open. If the next attempt depended only on the events of the host, a database that accepts no events would let the host send the same message again and again. A claim that must be stored first keeps the number of attempts limited.
- The claim also keeps two runs from sending the same delivery while it lasts.
- A late failure of an old attempt that counted would start a delivery again that was already sent, and would add attempts beyond the limit. An archive that kept `SENDING` without its result would do the same.
- A queue table would be a second source for the state of a delivery, and hosts that need a queue have one.

## Consequences

- The package never begins a finished delivery again by itself. A `RETRYING` event that the host records after the result, with the same or a higher attempt number, does while attempts are left. To send a delivery again after a permanent failure, the host uses a new `delivery_id`, which starts with all attempts.
- Sending stays with the host, and so does the content of the message.
- A message can still be sent twice, when it was sent but the result was not recorded before the claim ended. A claim must therefore be longer than the longest attempt. Only an idempotency key at the provider prevents that.
- `claimDue()` runs its own transactions, like the outbox worker and the archivers.
