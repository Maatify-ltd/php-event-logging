# EL-DEC-027: The release gate applies before every release

- **Decision ID:** EL-DEC-027
- **Status:** ACTIVE
- **Date:** 2026-12-29
- **Decision Authority:** Project Owner
- **Supersedes:** Nothing
- **Scope / Concern:** Which releases must pass the release gate of the testing strategy
- **Canonical Contract / Current Owner:** this record for the scope of the gate; the [testing strategy](../../TESTING_STRATEGY.md#before-a-release) for the gate itself

## Context

The testing strategy required the gate for the first versioned release. That release, `1.0.0-rc.1`, is published, and no record said whether a later release passes the same gate.

## Decision

The gate applies before every release, a release candidate included.

## Rationale

A later release reaches users as the first one did, so it needs the same evidence.

## Consequences

- Each release runs the checks on its own exact commit.
- This decision does not authorize a merge, a tag or a release.
