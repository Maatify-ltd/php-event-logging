# Pre-RC Release Closure Sequence

- **Status:** Completed Release-Closure Program. It also owns the gate list of a release
- **Package:** `maatify/php-event-logging`
- **Current lifecycle:** Pre-Stable. `1.0.0-rc.1` was published on 2026-12-29
- **Current active phase:** None. Phases A to F are complete

> This document defined the mandatory work before the first release, which is finished. Its goal, its recommended sequence and its restart instructions are the record of that work and start no new work. Phase F stays the list of the gates that a release passes.

---

## 1. Release-Closure Goal

**Met for `1.0.0-rc.1`.**

Before the first RC/release action for `maatify/php-event-logging`, the package must reach a closed current-release scope:

- current Runtime/public surface intentionally consolidated;
- package-owned documentation reduced to current durable value;
- Engineering Standards adoption refreshed from the central standards repository using the canonical Adoption procedure;
- the resulting exact adopted standards set applied in a fresh full-library review;
- every confirmed standards finding remediated;
- every previously defined current-release roadmap commitment either completed or explicitly removed/reclassified by an Owner decision;
- no forgotten `Not Started`, `Pending`, partial, recommended-before-release, or silently deferred work remains in the current release scope;
- final verification is run against the exact final repository state.

The goal is not to preserve every historical suggestion. The goal is to prove that the package has **zero unresolved current-release commitments** before release authorization is considered.

---

## 2. Governing Principle

Git/PR history owns execution chronology. Active package documentation owns current truth, durable decisions, architecture, usage/integration, and explicitly approved future scope.

Each phase below must follow `AGENTS.md` and the pinned GitHub Phase Stack workflow:

`Blueprint → Work Units → Verification → Documentation Sweep → Final Review → Ready → Owner-controlled merge`

No later phase may be treated as implicitly complete because an earlier CI run or historical review passed.

---

## 3. Ordered Program

### Phase A — Pre-RC Contract & Documentation Consolidation

**Complete.** Every public contract was classified, the approved changes are in `main`, and every document that the package owns was reviewed. The Owner approved all recommendations of the classification on 2026-12-24. These permanent links show the evidence, and none of them is a current rule:

- the [Consolidation Blueprint](https://github.com/Maatify-ltd/php-event-logging/blob/74705965f1e98b6f069eea2cafdcb94e65e72c6f/docs/blueprints/PRE_RC_CONTRACT_SURFACE_CONSOLIDATION_BLUEPRINT.md), with the steps and the Definition of Done;
- the [Contract Classification Matrix](https://github.com/Maatify-ltd/php-event-logging/blob/b287fe25d318ce846bf4efd247abb71d6a651ebe/docs/blueprints/PRE_RC_CONTRACT_CLASSIFICATION_MATRIX.md), which used the legacy surface at commit `9f15eab7840940898e420bffde9e491e8d800139` as its baseline;
- the [retention matrix](https://github.com/Maatify-ltd/php-event-logging/blob/b287fe25d318ce846bf4efd247abb71d6a651ebe/docs/audits/DOCUMENTATION_INVENTORY.md) of the documents.

The result is described by the documents that own it, and [EL-DEC-005](../decisions/EL-DEC-005-STORED-AND-RETURNED-EVENTS.md), [EL-DEC-006](../decisions/EL-DEC-006-STORAGE-WRITER-CONTRACT.md) and [EL-DEC-007](../decisions/EL-DEC-007-EXTENSIBLE-CLASSES.md) record its decisions. The final review of `main` found defects. [PR #50](https://github.com/Maatify-ltd/php-event-logging/pull/50) and [PR #52](https://github.com/Maatify-ltd/php-event-logging/pull/52) fixed them, and [PR #51](https://github.com/Maatify-ltd/php-event-logging/pull/51) closed gaps in the tests.

This phase does **not** itself authorize release.

---

### Phase B — Engineering Standards Adoption Refresh

**Complete.** By Owner decision of 2026-12-23 this phase ran before the remaining Phase A work, so that Phase A is reviewed against the refreshed standards. [PR #25](https://github.com/Maatify-ltd/php-event-logging/pull/25) adopted upstream commit `00b71f00231aaaca820703f40e429093cfebee2c`, and PR #23 brought the result into `main`. [PR #49](https://github.com/Maatify-ltd/php-event-logging/pull/49) added the Operational Skills of the same commit. The [Manifest](https://github.com/Maatify-ltd/php-event-logging/blob/main/docs/php-engineering-standards/STANDARDS_MANIFEST.md) records the adopted Standards and Skills.

On 2026-12-28 the adopted commit was still the latest one in `Maatify-ltd/php-engineering-standards`. Phase F compares them again at the release state. A further upgrade runs only if a pinned file, the applicable set, or the Skills that apply to this package have changed. An upgrade follows `standards/STANDARDS_ADOPTION_STANDARD_AR.md`, read from the exact upstream commit that is to be adopted. That file is the only owner of the procedure.

---

### Phase C — Fresh Full-Library Standards Review & Remediation

**Complete.** A full review of the library ran against the pinned standards after Phases A and B. [PR #54](https://github.com/Maatify-ltd/php-event-logging/pull/54) fixed its findings. The three findings that needed an Owner decision, about `AGENTS.md`, the contact address and the license, are resolved as [EL-DEC-009](../decisions/EL-DEC-009-FIRST-RELEASE-SCOPE.md) decided.

A change that comes after this review follows the pinned standards in its own pull request. Phase F reviews the exact state that is to be released.

---

### Phase D — Roadmap & Deferred-Commitment Closure

**Complete.** [EL-DEC-009](../decisions/EL-DEC-009-FIRST-RELEASE-SCOPE.md) records what the first release needs, and every item that it requires is implemented. The work on Admin Query is complete as well. The Owner accepted the failure reports after an independent review, and [issue #24](https://github.com/Maatify-ltd/php-event-logging/issues/24) holds the evidence.

[EL-DEC-017](../decisions/EL-DEC-017-NOTHING-MOVES-PAST-THE-FIRST-RELEASE.md) then added the work that EL-DEC-009 had moved to a later release. All of it is done:

| Item | State |
|---|---|
| Outbox worker | Implemented, as [EL-DEC-018](../decisions/EL-DEC-018-OUTBOX-WORKER.md) decided |
| Reports for each domain | Implemented, as [EL-DEC-019](../decisions/EL-DEC-019-REPORTS.md) decided |
| Archiving and retention | Implemented, as [EL-DEC-020](../decisions/EL-DEC-020-ARCHIVING-AND-RETENTION.md) decided |
| Delivery retries | Implemented, as [EL-DEC-021](../decisions/EL-DEC-021-DELIVERY-RETRIES.md) decided |
| Closure: test measurements | Implemented, as [EL-DEC-022](../decisions/EL-DEC-022-COVERAGE-AND-MUTATION-TESTING.md) decided |
| Closure: host integration documentation | Implemented in the [Usage Guide](../guides/USAGE_GUIDE.md#show-events-in-your-application) |
| Closure: check of the host repositories | Complete on 2026-12-28. No maintained host uses the [removed pagination wrapper](../architecture/ADMIN_QUERY_API_ARCHITECTURE.md#the-earlier-pagination-wrapper-stays-removed), and none uses this package yet. Those that log events use `maatify/event-logging` `v1.0.0`, and record DeliveryOperations events through its recorder. Each moves in its own repository |
| MariaDB support | Implemented, as [EL-DEC-023](../decisions/EL-DEC-023-MARIADB-SUPPORT.md) decided |
| Guide for the move from `maatify/event-logging` `v1.0.0` | Implemented in the [upgrade guide](../guides/UPGRADE_FROM_EVENT_LOGGING_1.0.md) |

A commitment that appears later needs a classification by the Owner.

---

### Phase E — Current-Release Scope Closure Audit

**Complete.** The audit ran on 2026-12-28 at commit `218507da90681214c46fe1fbfea220ead655c056`, after the work that EL-DEC-017 added. It found no unfinished Runtime work and no open issue or pull request. The documents that did not match the finished work were corrected together with this result. One question about the repository was open at that time, the protection of `main`. The Owner has decided it since, and Phase F describes the result. The audit searches the whole repository, with its issues and pull requests, for unfinished or postponed work, such as `TODO`, `Pending`, recommendations and open roadmap phases, and checks that the Package Reference covers every public class.

Phase F repeats this check on the exact state that is to be released.

#### Zero-open-commitment gate

Before final release readiness can pass:

- current-release required roadmap items = `0` incomplete;
- applicable standards findings = `0` unresolved;
- active current-release architectural decisions awaiting implementation = `0`;
- undocumented intentional public contracts = `0` known;
- obsolete historical Markdown retained without durable value = `0` known after the documentation rationalization gate;
- release-required verification gates not run/passing = `0`;
- ambiguous `Pending`/`Not Started` items without Owner disposition = `0`.

Explicit future-release scope may remain only when it is intentionally classified as future by Owner decision and does not masquerade as incomplete current-release work.

---

### Phase F — Final Release Readiness Certification

**Complete for `1.0.0-rc.1`.** The release was qualified and published on 2026-12-29 from commit `21bfa5a30844206aaa3453f6e04a834017334b59`, and [PR #109](https://github.com/Maatify-ltd/php-event-logging/pull/109) holds the evidence. A later release repeats the checks of this phase on its own exact state.

Only after Phases A–E are complete, perform the final exact-state release-readiness review.

Required checks include all applicable package gates at that future exact head, including:

- every gate of the [gate table](../../TESTING_STRATEGY.md#gates) that applies before a release, with Integration on real MySQL 8.0 and 8.4 with the supported PHP versions, and on real MariaDB 11.4, 11.8 and 12.3;
- lowest-dependency verification, as [Dependency and PHP versions](../../TESTING_STRATEGY.md#dependency-and-php-versions) describes it;
- [Release Artifact Verification](../../TESTING_STRATEGY.md#release-artifact-verification), including the review by the Lead, as the pinned CI Workflow Standard §2.5 requires;
- the Mandatory Pre-Release Strict Lead Acceptance of the pinned AI Collaboration Workflow §13.1.2;
- for the first Stable release, its gate in the pinned Library Presentation Standard §14.1;
- the CI Gate;
- current documentation/runtime alignment;
- release presentation/version/license consistency, including the install commands in the README, the Usage Guide and the [upgrade guide](../guides/UPGRADE_FROM_EVENT_LOGGING_1.0.md), which name the exact version of the release;
- the description, website and topics of the GitHub repository, as the Library Presentation Standard §19 requires. They are set since 2026-12-28;
- the protection of `main`. By the Owner's decision, it accepts since 2026-12-28 only squash merges of pull requests with a passing [`CI Gate`](../../TESTING_STRATEGY.md#gates), and no force push or deletion;
- the `dev-` versions on Packagist. It offers one for every branch on GitHub, so only `main` and the branches of open pull requests may exist. This is so since 2026-12-28, when the old branches were deleted. GitHub deletes a branch when its pull request is merged;
- final current-release commitment inventory with zero unresolved items.

All evidence must correspond to the exact release-candidate state. Historical green CI does not substitute for this gate.

Completion of Phase F means **release-ready**, not released. Tagging, RC publication, Stable publication, Packagist release handling, or GitHub Release creation still require explicit Owner authorization. After a version is published, [Published Artifact Verification](../../TESTING_STRATEGY.md#published-artifact-verification) must pass.

---

## 4. Git / Phase Sequencing

Work reaches `main` one reviewed Work Unit at a time, as [EL-DEC-004](../decisions/EL-DEC-004-SQUASH-DELIVERY-TO-MAIN.md) and [EL-DEC-026](../decisions/EL-DEC-026-SQUASH-EVERY-MERGE.md) decide.

Do not put Standards Adoption Refresh, Standards Review/Remediation, remaining roadmap feature implementation, and final release certification into one giant implementation PR merely because they are consecutive gates.

A phase gets its own collecting branch only when its Work Units cannot enter `main` separately.

The sequence that the work followed. All its steps are finished for `1.0.0-rc.1`:

1. Standards Adoption Refresh (Phase B), brought forward by Owner decision — complete;
2. Contract/Documentation Consolidation (Phase A) — complete;
3. Fresh Standards Review/Remediation (Phase C) — complete;
4. Roadmap/Deferred Commitment Closure (Phase D) — complete;
5. Current-Release Scope Closure Audit (Phase E) — complete;
6. Final Release Readiness Certification — complete for `1.0.0-rc.1`;
7. Owner release authorization — given for `1.0.0-rc.1`, and requested separately for each later release.

The merge of PR #23, or of any later Work Unit, into `main` does **not** satisfy Phase F and does not authorize an RC/Stable release. A later release starts from whatever exact live `main` state exists at that time, and does not reuse the SHAs recorded in earlier phases.

---

## 5. Restart Instructions

**Finished.** No session continues this program. These instructions applied while it was open:

A new Lead/chat session continuing the release-closure program had to:

1. read `AGENTS.md`;
2. fetch latest exact `main` and open PR state;
3. read this `PRE_RC_RELEASE_CLOSURE_SEQUENCE.md` completely;
4. identify the last completed Phase from merged GitHub state, not chat memory;
5. if entering Standards Adoption Refresh, fetch the intended exact upstream `Maatify-ltd/php-engineering-standards` commit and read that commit's `standards/STANDARDS_ADOPTION_STANDARD_AR.md` before doing any adoption work;
6. if entering Standards Review, use only the freshly resolved local applicable Standards set;
7. read EL-DEC-009 and EL-DEC-017, and ask the Owner to classify every commitment that appeared after EL-DEC-017;
8. continue from the first incomplete mandatory gate.

---

## 6. Definition of Release-Closure Completion

The release-closure program is complete only when the repository can prove all of the following at one exact final state:

- current contract surface is intentional;
- current documentation is concise and authoritative;
- standards adoption is fresh and pinned;
- full-library compliance against that adoption is clean;
- all current-release roadmap commitments are complete or explicitly removed/moved by Owner decision;
- no previously planned current-release work is silently forgotten;
- all release-required tests/verification pass;
- no known current-release suggestion, recommendation, pending phase, or implementation gap remains open;
- package is ready for an Owner-controlled release decision.
