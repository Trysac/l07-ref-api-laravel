# L07 Aforo API in Laravel

Objective: Implement the full Aforo contract 2.0.0 on Laravel 13 (PHP 8.4), green on the shared conformance suite, without Docker.
Branch: `main`
Delivery: short `feat/*` branches merged `--no-ff` to main after local `make ci` (protocol §2.1, no pull requests)
Runner: `python scripts/run_ci.py ci`

## Specs
Sources: `00a/01-planificacion/27b-portafolio-fichas/L07-ref-api-laravel.md` (piece), `R1-comun.md` (family), contract `r1-aforo-spec` tag `v2.0.0`.
- S1 Repo per protocol §2: `l07-ref-api-laravel`, MIT, private; ports `20700–20799` on 127.0.0.1.
- S2 Stack: PHP 8.4, Laravel 12 or 13 if stable (ADR 0005), Pest + arch, Larastan max, Pint, firebase/php-jwt, no Sanctum.
- S3 Concurrency: `lockForUpdate` inside `DB::transaction(attempts: 3)` at READ COMMITTED; generated column `active_key` unique (ADR 0001, 0002).
- S4 Outbox on the database queue with backoff 60, 120, 240, 480, 960, 1920 s.
- S5 Query budget: `GET /events` at most 4 queries.
- S6 ADRs: lockForUpdate + READ COMMITTED, generated-column index, Octane vs FPM (ADR 0003).
- S7 Protocol obligations: devlog v1, seguimiento-v2, `portfolio.yaml`, `aforo.impl.yaml`, local gates, §9.

## Tasks
| ID | Task | Specs | Route | Status | Commit |
|---|---|---|---|---|---|
| T1 | Toolchain per user, keystone, Laravel skeleton | S1, S2 | inline | done | 3114f7a, ef0241f |
| T2 | Phase 1: SPEC, ADRs 0001-0005, tracking | S6, S7 | inline | done | |
| T3 | Phase 2 RED: Pest tests and failing conformance | S2 | inline | done | 45ee6df |
| T4 | Phase 3 GREEN: all 45 operations, outbox worker, seed (ADR 0006 snapshot store) | S3, S4, S5 | inline | done | 59887eb |
| T5 | CI runner, hooks, conformance fast and full green | S7 | inline | done | 3686451, ea0d049 |
| T6 | Reviews (code, security, architecture), README EN/ES, release v1.0.0 | S7 | inline | done | e873e77, v1.0.0 |
| T9 | Review ADRs 0001-0007 | S6 | inline | done (accepted by agent review, delegated by Miguel) | 253f16e |
| T10 | Make the repository public when decided | S1 | user | needs-miguel (repos stay private until Miguel says) | |
| T11 | Coverage driver (pcov) for the per-user PHP, measured coverage | S2 | inline | done (46.4 % lines, 96.6 % Domain; v1.0.1) | d84bf79 |
| T12 | Larastan level max: typed accessors for validated request data (141 `mixed` casts) | S2 | inline | pending (follow-up) | |
| T13 | Pest coverage to 85 % lines: feature tests for operations covered only by conformance (Operations, Views, Webhooks, LoopbackServer) | S2 | inline | pending (follow-up) | |
| T14 | v1.0.1: pre-push leaves the tree clean (pending ci log + pre-commit consolidation) | S7 | inline | done | 4bd56d2, d84bf79 |

## Log
- L1 (2026-11-30) Brief from the portfolio manager (wave 4), verbatim: "php y composer no están instalados: decide con ADR si se instalan sin Docker (winget/scoop, a nivel usuario)".
- L2 (2026-11-30) GREEN: 99/99 Pest; Windows PHP has no openssl.cnf, so key generation uses `resources/openssl/openssl.cnf`. State kept as one SQLite snapshot (ADR 0006). Larastan pinned at level 8 (ADR 0005 amended).
