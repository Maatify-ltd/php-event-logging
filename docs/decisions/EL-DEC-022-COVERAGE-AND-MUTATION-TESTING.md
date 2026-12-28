# EL-DEC-022: Coverage and mutation testing

- **Decision ID:** EL-DEC-022
- **Status:** ACTIVE
- **Date:** 2026-12-28
- **Decision Authority:** Project Owner
- **Supersedes:** —
- **Scope / Concern:** Minimum coverage and mutation score of the tests
- **Canonical Contract / Current Owner:** [Testing Strategy](../../TESTING_STRATEGY.md#coverage-and-mutation-testing)

## Context

[EL-DEC-017](EL-DEC-017-NOTHING-MOVES-PAST-THE-FIRST-RELEASE.md) requires coverage and mutation testing in CI before the first release, and left the tools and the minimums open.

## Decision

1. All suites together, Integration on real MySQL included, run at least 95% of the lines in `src/`. There is no separate minimum for branches.
2. Infection runs mutation testing with the tests of all suites. The tests notice at least 95% of the changes in covered lines, in each domain and in the shared code separately.
3. The 95% of item 2 is reached in two steps. The gate starts at 91%, the score of the weakest part when it was added, and rises to 95% once the missing tests exist. This happens before the first release.
4. Both are required gates in CI. Neither minimum is lowered without a new decision of the Owner.
5. Every change that escapes on a line that a pull request adds or changes is reviewed before the external review, even when the minimum is reached.
6. Infection is only a development dependency. A host that installs the package does not get it.
7. The tests use no coverage attributes.

## Rationale

- Coverage shows only that a line runs. Mutation testing shows that a test notices when the line is wrong, and it checks conditions more strictly than branch coverage.
- One score for the whole package would let a well tested domain hide a weak one.
- A minimum of 100% would need an exception for every change that makes no difference to the behavior, and no test can notice such a change.
- The coverage attributes hid lines that the tests really run.

## Consequences

- CI takes longer than before. The domains run in separate jobs to limit this.
- New code needs tests that check its limits and conditions, and not only tests that run it.
