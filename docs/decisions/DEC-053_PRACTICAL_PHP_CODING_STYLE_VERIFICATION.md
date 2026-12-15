# DEC-053 — Practical PHP Coding Style Verification Baseline

## Decision ID

DEC-053

## Status

ACTIVE

## Date

2026-12-14

## Scope / Concern

Repository-wide PHP coding-style verification

## Decision Authority

Lead technical decision within the Owner-authorized pre-U6 selective pinned standards upgrade (#378)

## Context

`DEC-002` required the repository-owned PER-CS 3.1 delta script (`scripts/ci/check-per-cs-31-delta.php`) and pipe-control verifier alongside `php-cs-fixer/shim` (`@PER-CS3x0`) under `PHP_CODING_STYLE_STANDARD.md` 1.0.3.

Upgrading the pinned standards to `9dcad5d50792a52ae3855c3c015efd92e7ecc81c` adopts `PHP_CODING_STYLE_STANDARD.md` 1.1.0 (central `DEC-067`), which permits the supported non-risky `@PER-CS3x0` practical formatter baseline without maintaining bespoke repository-local PER-CS 3.1 delta machinery.

## Decision

- Base verifier: `php-cs-fixer/shim ^3.95` configured in `.php-cs-fixer.dist.php`.
- Base ruleset: supported non-risky `@PER-CS3x0` practical formatter baseline (without `method_argument_space.on_multiline=ignore`).
- Complete non-mutating verification entry point: `composer format:check` (`php-cs-fixer check --config=.php-cs-fixer.dist.php`).
- Formatting entry point: `composer format` (`php-cs-fixer fix --config=.php-cs-fixer.dist.php`).
- Retire the obsolete repository-local PER-CS 3.1 delta verifier (`scripts/ci/check-per-cs-31-delta.php`), pipe-control script (`scripts/ci/test-per-cs-pipe-controls.php`), and their exclusive unit test/fixtures from active tooling and CI.
- Preserve existing PHP syntax, PHPStan max, behavioral tests, and aggregate CI quality gates without mass reformatting or adding a replacement custom style checker.

## Consequences

- `DEC-002` is superseded while historical records `DEC-001` and `DEC-002` remain intact with symmetric supersession links.
- `composer format:check` and the CI `coding-style` job enforce the supported `@PER-CS3x0` baseline directly through `php-cs-fixer/shim`.
- No repository-local custom PER-CS 3.1 delta script or pipe-control harness is maintained going forward.

## Supersedes

DEC-002

## Superseded By

None

## Canonical Contract / Current Owner

`docs/php-engineering-standards/standards/php/PHP_CODING_STYLE_STANDARD.md`
