# Aforo API Laravel — state

Last update: 2026-11-30 (v1.0.1 released; local-lite closed)
Phase: closed — v1.0.1 (phases 1-4 done; docker phase waits on Miguel)

## Waiting on Miguel
- Decide when to make the repository public (since 2026-11-30; ref odd/tasks/l07-aforo-api.md T10)
- Authorize Docker for MySQL 8.4, the image, ZAP, the Octane vs FPM bench, the MySQL race profile and bounded state (since 2026-11-30; ref odd/tasks/docker-phase.md D1-D7)

## Blocked
none

## Next step
- Follow-ups any agent can take: T12 (Larastan level max), T13 (Pest coverage 46.4 % → 85 %).
- Docker phase (D1-D7) once Miguel authorizes it.
- Evidence: coverage 46.4 % lines, 96.6 % app/Domain with pcov 1.0.12 (`evidence/2026-11-30/coverage-L07.md`);
  ADRs 0001-0007 accepted (agent review, v1.0.1); e2e full 379/379 (`evidence/2026-11-30/conformance-L07.json`).
- CI log: runs go to git-ignored `devlog/ci.pending.jsonl`, consolidated into `devlog/ci.jsonl` by the pre-commit hook.

## Blocks
| Block | Content | Status | Verify |
|---|---|---|---|
| B1 | Full Aforo contract 2.0.0 in Laravel 13 on SQLite (local-lite), green on the conformance suite | done (v1.0.1) | `python scripts/run_ci.py ci && python scripts/run_ci.py e2e` |
| DP | Docker phase (MySQL 8.4, image, ZAP, Octane vs FPM bench, MySQL race, bounded state) | needs-miguel | `odd/tasks/docker-phase.md` |
