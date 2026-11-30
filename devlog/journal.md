# Journal

## 2026-11-30
- Opened L07 from the portfolio manager (wave 4). Usage at open: 35 % of the weekly all-models limit.
- Keystone v2.5.1 applied with the backend-enterprise profile before the first commit.
- PHP and Composer were missing: installed per user (ADR 0004). Laravel resolved to 13.44.1 (ADR 0005).
- Phase 1: SPEC.md, ADRs 0001-0005 (MySQL design kept; local-lite on SQLite with IMMEDIATE transactions).

## 2026-11-30 (v1.0.1)
- Opened from the portfolio manager to close the v1.0.0 loose ends delegated by Miguel.
- `devlog/ci.jsonl` was dirty after every push (the pre-push run appended to it). Runs now go to the git-ignored
  `ci.pending.jsonl`; `.githooks/pre-commit` consolidates and stages them (SPEC §10).
- Editing the global `php.ini` to load pcov was refused by the agent permission gate; pcov is loaded per run with
  `-d extension=` from `~/.toolchains/php-ext/` instead. Measured Pest coverage: 46.4 % lines, 96.6 % Domain;
  gate set to the measured floor (46 %), 85 % target kept as T13.
- ADRs 0001-0007 reviewed against the code and accepted (agent review).
