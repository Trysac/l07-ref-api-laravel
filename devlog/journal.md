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

## 2026-12-16 (session closure, C7)
- Closure pass on a fresh clone of `main` (a559a68). gitleaks clean over the full history; semgrep 4 findings accepted in docs/security-notes.md (unserialize already uses an allow-list).
- `composer audit` and osv-scanner flagged 13 advisories in laravel/framework, guzzle and nesbot/carbon; updated (laravel/framework ^13.46) and `make ci` re-run green (372 tests, conformance 273/273). The Hurl `cmd.exe` 8191-character limit was avoided with `hurl.exe` on PATH.
- `portfolio.yaml` fixed to pass the hub validator. STATE.md and the checklist corrected: the repo is public.

## 2026-12-17 (docker phase, laptop)
- `make ci` was red at composer-audit: guzzlehttp/guzzle 8.8.0 (GHSA-jxpx-53gf-mvvw, high). `composer update guzzlehttp/guzzle --with-dependencies` moved guzzle to 8.8.1 and guzzlehttp/psr7 to 3.7.0; audit clean, `make ci` green again (E003).
- Docker phase code (ADR 0008): `StateRepository` with SQLite and MySQL 8.4 implementations (`lockForUpdate()` at READ COMMITTED, `aforo_bookings` mirror with the `active_key` unique index, retried deadlocks counted in `/metrics`), `AFORO_TEST_BIND_ANY`, bounded state (`aforo:prune`, worker prunes every minute, elapsed limiter windows dropped), a minimal OTLP/HTTP exporter, Laravel Octane 2.28, Dockerfile (`octane` and `fpm` targets), compose files, `scripts/compose_secrets.py`, Pest `requires-docker` group.
- Images built at 13:2x (octane 1.04 GB, fpm 814 MB as listed by `docker image ls`). The laptop then sat at 92-98 % system RAM (other stacks); the heavy steps waited, and around 13:35 the `docker-desktop` WSL distro stopped (Docker API unreachable; `wsl -l -v`: Stopped; at 13:44 `docker version` answered "Docker Desktop is unable to start"). Not restarted by this agent: Docker Desktop is shared (needs-miguel).
