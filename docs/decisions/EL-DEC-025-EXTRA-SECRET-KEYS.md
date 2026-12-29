# EL-DEC-025: Extra secret keys

- **Decision ID:** EL-DEC-025
- **Status:** ACTIVE
- **Date:** 2026-12-29
- **Decision Authority:** Project Owner
- **Supersedes:** —
- **Scope / Concern:** How a host adds the names of its own secrets to those that the package recognizes
- **Canonical Contract / Current Owner:** [Package Reference §6](../../EVENT_LOGGING_PACKAGE_REFERENCE.md#extra-secret-keys)

## Context

The package recognizes secrets by the name of an array key, from its own list. A host has other names, such as `national_id` or `iban`. Until now it had to clean the metadata before each call and write its own policy for the payload of AuthoritativeAudit. One forgotten call stored the value.

## Decision

1. The host gives its names once, as the last and optional argument `extraSecretKeys` of the provider factory, the domain factories, the recorders and the container definitions. They apply to all domains that are created with them.
2. The names are added to the rules of the package. No option removes or replaces a built-in rule in a recorder.
3. Each domain treats them like the built-in names. The five fail-open domains redact the value, AuditTrail also the referrer path segment after such a name, and AuthoritativeAudit rejects the payload.
4. A key matches when it contains the name, in any letter case and without regard to separators. A boolean or null is not a secret.
5. The recorder applies the names itself. A policy of the host does not switch them off.
6. A name that is no text, or has no letter or digit, throws when the recorder is created.

## Rationale

- One place for all domains leaves no call that can be forgotten.
- Names that are only added cannot weaken the protection by mistake.
- A key that contains the name covers `customerIban` and `iban_2` without a list of every spelling. A value that is redacted by mistake is noticed and corrected. A stored secret is not.
- A wrong list that is accepted would protect nothing, and nobody would notice.

## Consequences

- A short name can match other keys: `card` also matches `discard_reason`. The documents recommend specific names.
- A new name can make AuthoritativeAudit reject an event that it accepted before. The host checks its payloads before it adds a name.
- Events that are already stored do not change, and a redacted value cannot be recovered.
- The limits of recognition stay: values, free text and objects are not inspected.
