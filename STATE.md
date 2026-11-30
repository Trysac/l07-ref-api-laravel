# Aforo API Laravel — state

Last update: 2026-11-30 (phase 1 spec closed; phase 2 RED next)
Phase: F2 — RED tests for contract 2.0.0

## Waiting on Miguel
- Review ADRs 0001-0005 tagged revisable-por-miguel (since 2026-11-30; ref odd/tasks/l07-aforo-api.md T9)
- Decide when to make the repository public (since 2026-11-30; ref odd/tasks/l07-aforo-api.md T10)
- Authorize Docker for MySQL 8.4, the image, ZAP and the Octane vs FPM bench (since 2026-11-30; ref odd/tasks/docker-phase.md D1-D5)

## Blocked
none

## Next step
- Phase 2 RED: Pest tests and the conformance fast profile failing, committed before any feat commit.

## Blocks
| Block | Content | Status | Verify |
|---|---|---|---|
| B1 | Full Aforo contract 2.0.0 in Laravel 13 on SQLite (local-lite), green on the conformance suite | in progress | `python scripts/run_ci.py ci && python scripts/run_ci.py e2e` |
| DP | Docker phase (MySQL 8.4, image, ZAP, Octane vs FPM bench) | needs-miguel | `odd/tasks/docker-phase.md` |
