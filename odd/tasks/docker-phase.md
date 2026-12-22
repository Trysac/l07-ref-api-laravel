# Docker phase

Objective: Run every check that needs containers once Miguel authorizes Docker for this repo.
Branch: `main`
Delivery: direct merge to main after local `make ci`
Runner: `docker compose -f compose.yaml -f compose.test.yaml up -d --wait`, then `AFORO_CONFORMANCE_TARGET=http://127.0.0.1:20790 AFORO_CONFORMANCE_RECEIVER_URL=http://host.docker.internal:29101 python scripts/conformance.py` (docs/docker-phase.md)

## Specs
- S1 Protocol §3.0.5: every task that needs Docker is listed here as `needs-miguel` with the RAM estimate.
- S2 Sheet L07: MySQL 8.4 with lockForUpdate at READ COMMITTED, generated column `active_key`, Octane (FrankenPHP) vs PHP-FPM numbers, OCI image.

## Tasks
| ID | Task | Specs | Route | Status | Commit |
|---|---|---|---|---|---|
| D1 | OCI image (FrankenPHP, non-root), size, Trivy scan (0 High/Critical) | S1, S2 | inline | done 2026-12-17: Alpine FrankenPHP image 447 MB, non-root, read-only; Trivy image 0 High/Critical (both images), fs 0 (bookworm had 197, E006); disk incident 13:34 (E004) | |
| D2 | MySQL 8.4 in compose; migrations with `active_key`; Pest `requires-docker` group (deadlock retry, READ COMMITTED); full conformance against MySQL | S1, S2 | inline | done 2026-12-17 (partial on full contract): requires-docker 6/6; fast conformance on MySQL 273/273; full profile acceptance/security/webhooks/race 222/222, full contract layer did not finish: stopped at 46 min (E007), capped rerun killed at 28 min with 18,894 requests at 11.2 req/s and 0 5xx (E010, known limit, P1) | |
| D3 | OWASP ZAP API scan against the compose stack (0 High) | S1 | inline | done 2026-12-17: ZAP 0 High, 1 Medium (CORS *, E009); rescan after the fix 0 High, 0 Medium, 1 Low | |
| D4 | Octane (FrankenPHP) vs FPM + nginx bench: R1 fixed k6 profile, RSS, p99, max RPS | S1, S2 | inline | done 2026-12-17: max ~21/s Octane vs ~22/s FPM (row-lock bound), p99 < 250 ms up to 15/s both; RSS Octane 139-171 MiB, FPM 60 MiB + nginx; rerun on hardened images: max ~24/s both, p99 < 250 ms up to 20/s both, RSS Octane 122-166 MiB, FPM 58-59 MiB + nginx | |
| D5 | Jaeger OTel exporter and the `vhs` recording of `docker compose up` | S1 | inline | done 2026-12-17: Jaeger receives aforo-l07 server spans (minimal OTLP/HTTP exporter); vhs recording skipped (optional) | |
| D6 | k6 race profile (300 clients, 50 seats) against MySQL 8.4: exact invariants, deadlock retries in `/metrics` | S1, S2 | inline | done 2026-12-17 (rerun on hardened images): exact 50/25/225, 0 5xx, 0 retries, 0 timeouts, checks 100 %, max 19.5 s; first run had 57/300 over k6's 60 s timeout (E007) | |
| D7 | Bounded state: expire idempotency records, refresh tokens, limiter windows and audit by TTL (MySQL rows with TTL indexes; review A3/S6) | S1 | inline | done 2026-12-17: Store::prune + aforo:prune + worker every minute, limiter windows bounded, SQLite WAL truncation (E005); MySQL TTL indexes need the relational design (needs-miguel) | |
| R1 | Independent review of ADR 0008 (approved with observations, 11 findings) | S2 | inline | done 2026-12-17: findings applied; requires-docker 8/8 on Docker; cap_drop ALL + no-new-privileges verified on FrankenPHP and php-fpm | |
| P1 | Relational MySQL design (ADR 0001/0002): event-row lock, bookings read from `aforo_bookings`, TTL indexes | S2 | inline | done 2026-12-21 (green light from Miguel, wave 2): ADR 0009 table-backed store, event-row lock, versioned rows, TTL indexes (6d2ab18, e38f948); requires-docker 12/12; race p95 19.1 s → 5.0 s, max RPS ~24 → ~68-71 (Octane) / ~60 (FPM), p99 < 250 ms up to 50/s, full profile on MySQL 379/379 (contract 19.5 min); E011-E014. Before: snapshot = ~95 ms/request under one lock, 21-22 req/s ceiling (~24 req/s on the hardened rerun), 57/300 D6 timeouts in the first run (0 in the rerun, max 19.5 s) (docs/docker-phase.md) | |
