# EL-DEC-026: Every merge into `main` is a squash merge

- **Decision ID:** EL-DEC-026
- **Status:** ACTIVE
- **Date:** 2026-12-29
- **Decision Authority:** Project Owner
- **Supersedes:** [EL-DEC-004](EL-DEC-004-SQUASH-DELIVERY-TO-MAIN.md), item 1
- **Scope / Concern:** How every pull request reaches `main`, before and after the first release
- **Canonical Contract / Current Owner:** this record for the way of merging; the pinned GitHub Phase Stack Workflow for merge gates

## Context

EL-DEC-004 requires a squash merge, but its scope is the work before the first release candidate. No record said how a pull request reaches `main` after it.

## Decision

Every pull request to `main` is merged with squash, whatever its size, before and after the first release.

## Rationale

The history of `main` stays uniform, with one commit for each pull request.

## Consequences

- The commits and reviews of a Work Unit remain in its pull request.
- The other item of EL-DEC-004 stays in force.
- This decision does not authorize a merge, a tag or a release.
