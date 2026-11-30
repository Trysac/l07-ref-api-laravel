# Aforo API Laravel — state

Last update: 2026-11-30 (v1.0.0 released; local-lite closed)
Phase: closed — v1.0.0 (phases 1-4 done; docker phase waits on Miguel)

## Waiting on Miguel
- Review ADRs 0001-0007 tagged revisable-por-miguel (since 2026-11-30; ref odd/tasks/l07-aforo-api.md T9)
- Decide when to make the repository public (since 2026-11-30; ref odd/tasks/l07-aforo-api.md T10)
- Approve the pcov download for coverage (since 2026-11-30; ref odd/tasks/l07-aforo-api.md T11)
- Authorize Docker for MySQL 8.4, the image, ZAP, the Octane vs FPM bench, the MySQL race profile and bounded state (since 2026-11-30; ref odd/tasks/docker-phase.md D1-D7)

## Blocked
none

## Next step
- None on local-lite. Next work is the docker phase (D1-D7) once Miguel authorizes it.
- Evidence: main 94367c7 `make ci` green (Pest 99/99, conformance fast 273/273); e2e full 379/379
  (`evidence/2026-11-30/conformance-L07.json`); reviews in `docs/reviews/README.md`.

## Blocks
| Block | Content | Status | Verify |
|---|---|---|---|
| B1 | Full Aforo contract 2.0.0 in Laravel 13 on SQLite (local-lite), green on the conformance suite | done (v1.0.0) | `python scripts/run_ci.py ci && python scripts/run_ci.py e2e` |
| DP | Docker phase (MySQL 8.4, image, ZAP, Octane vs FPM bench, MySQL race, bounded state) | needs-miguel | `odd/tasks/docker-phase.md` |
