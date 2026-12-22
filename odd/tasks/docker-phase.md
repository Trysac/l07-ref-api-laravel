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
| W2b-1 | Seat-count columns on `aforo_events` (lists without one bookings query per event), kept in step in the booking/cancel unit, Pest race | S2 | inline | done 2026-12-22 (ADR 0010): migration with backfill, recount under the event-row locks; requires-docker 14/14; selects per list 27.6 → 7.25; list 50/s p99 2.7-3.4 s → 78-87 ms (same-session A/B) | |
| W2b-2 | Rate-limit windows in their own short transaction (Redis only if that fails) | S2 | inline | rejected 2026-12-22 after a same-session A/B (ADR 0010): D4 ceiling 66-67 → 61-62 req/s, no gain; reverted before commit; Redis not tried (the window row is not the measured bound) | |
| W2b-3 | Rerun on the final images: k6 race, D4, full conformance on MySQL; regenerate the evidence | S1 | inline | done 2026-12-22: race 50/25/225 exact, D4 Octane 65.2 / FPM 58.7 req/s max; full conformance in docs/docker-phase.md; evidence in `evidence/2026-12-22/conformance-L07.json` (the run is dated 2026-12-22) | |
| W3-1 | Vulnerability sweep: composer audit, Trivy fs (vuln, secret, misconfig), Trivy image on every compose image; fix all | S1 | inline | done 2026-12-22 (ADR 0012): before mysql 2 C / 45 H, nginx 9 H, Jaeger 5 C / 101 H; after 0 in every image and in fs; docs/security-notes.md | |
| W3-2 | MySQL binary log on in the production compose with retention; D4 effect | S2 | inline | done 2026-12-22 (ADR 0011): 7-day expiry; ceiling 62.5-62.8 off vs 60.8-61.8 req/s on, ~+5 ms at 50/s | |
| W3-3 | Per-field columns | S2 | inline | decided no (ADR 0011, YAGNI: no SQL reporting need, no second consumer) | |
