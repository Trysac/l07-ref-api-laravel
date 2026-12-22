# Docker phase (odd/tasks/docker-phase.md)

Run on 2026-12-17 on the Windows 11 development laptop (Docker Desktop, WSL2 engine, WSL capped at
24 GB, other projects' stacks running at the same time). Every figure here is measured in this run;
anything not run says so. Design: ADR 0008.

## Images (official, tag and digest)

| Use | Image |
|---|---|
| Runtime (Octane, FrankenPHP worker mode) | `dunglas/frankenphp:1.14.2-php8.4-alpine@sha256:31081c3d0c628a22b6cb50a9ec1424aa9e8087d2079a680fc3c214dc7893634a` |
| Runtime (PHP-FPM, D4 bench) | `php:8.4.29-fpm-alpine3.25@sha256:59e30273cbfe476a1f9aa44a99f5ea7f4b121d1fb5879dad4d0440d331692e58` |
| Vendor stage | `composer:2.11.4@sha256:513292111b748cce9a7a781a50a2a8d8cdffbb7d846d8c9434fa6ef43068e818` |
| Edge for FPM (D4 bench) | `nginx:1.30.9-alpine@sha256:83cc137be6094da4a311e2882a048eb15d463ff06250f4c05dd611d27468bdce` + `apk upgrade`, user `nginx` (`deploy/nginx/Dockerfile`, wave 3, ADR 0012) |
| Database | `mysql:8.4.13.1@sha256:40cbe63f35f4ebcf8261d4bf3eceabce8a7d0043fef38b36315206a0c91a60ea` without MySQL Shell and gosu, user `mysql` (`deploy/mysql/Dockerfile`, wave 3, ADR 0012; was `mysql:8.4.13@sha256:2eefa371…`) |
| Traces (profile `full`, D5) | `jaegertracing/jaeger:2.11.0@sha256:b585df1b6299bbbd16bf7c679da30389349736e4b6bc8f4f500142a75bf26ca8` (removed from compose in wave 3, ADR 0012) |
| Trivy (D1) | `aquasec/trivy:0.77.0@sha256:6c905f47039ccead7e05e9c452b9a880e02d5a410d7eb6b70fa71fd9f7f54a36` |
| ZAP (D3) | `zaproxy/zap-stable:2.17.1@sha256:d0fa70b1d435b883ed66ab97f8b50a5406dc75e9fbaeef80a8884293c8f9437c` |
| k6 (D4, D6) | `grafana/k6:1.8.3@sha256:2cd9cd09e4119340a122aaf06f30cf3009c19db23b87954909fba0d3eda58e08` |

## How to run

```sh
python scripts/compose_secrets.py                                   # deploy/secrets/ (git-ignored, values not printed)
docker compose --profile bench build mysql nginx                    # hardened MySQL and nginx (ADR 0012)
docker compose up -d --wait                                         # production-like: mysql, api (Octane), worker
docker compose -f compose.yaml -f compose.test.yaml up -d --wait    # test mode for conformance
AFORO_CONFORMANCE_TARGET=http://127.0.0.1:20790 AFORO_CONFORMANCE_RECEIVER_URL=http://host.docker.internal:29101 python scripts/conformance.py
docker compose -f compose.yaml -f compose.mysql-tests.yaml up -d --wait mysql
AFORO_TEST_MYSQL_PORT=20793 vendor/bin/pest --group=requires-docker
docker compose -p l07-aforo --profile bench down -v                 # teardown
```

## D1 — image

- `Dockerfile` target `octane`: FrankenPHP 1.14.2 (Alpine 3.25), `octane:frankenphp` with 4 workers, user
  `aforo` (10001), `setcap -r` on the binary, read-only root with tmpfs for storage, cache, Caddy config
  and data; APP_KEY, JWT key, webhook key and MySQL password come from compose secrets (`*_FILE`).
  Target `fpm` (bench only): php 8.4.29-fpm-alpine3.25, `www-data`, static pool of 4.
- Sizes (`docker image ls`): **447 MB** (octane), **218 MB** (fpm). Cold build of both about 4 min 45 s.
- Trivy 0.77.0 `image --severity HIGH,CRITICAL`: **0** on both (Alpine packages, `vendor/composer/installed.json`,
  the FrankenPHP Go binary). The first build on the bookworm variants had **193 High + 4 Critical** each
  (182 without a Debian fix), so the bases moved to Alpine (E006).
- Trivy `fs` on the repository (vuln, secret, misconfig; `.aforo-spec`, `reports`, `vendor`, `deploy/secrets`,
  `storage` skipped): **0** (`composer.lock` 0, `Dockerfile` 0).
- Fixes on the way: Octane needs `pcntl` and an APP_KEY (the encrypter is warmed at boot), and copies
  `public/frankenphp-worker.php` at start, which a read-only root refuses: the vendor stage copies the stub.

## D2 — MySQL 8.4 (ADR 0008)

> Update 2026-12-21: superseded by the relational store; see "Wave 2" below for the figures before and after.

- `MysqlSnapshotRepository`: READ COMMITTED (connection `isolation_level`), `lockForUpdate()` on the snapshot
  row, `aforo_bookings` mirror with the stored generated column `active_key` and its UNIQUE index, 3 attempts on
  deadlock or lock-wait timeout, counted in `aforo_db_retries_total`. MySQL runs with `--skip-log-bin` (E008).
- Pest `requires-docker` group (`tests/Docker/MysqlStoreTest.php`, database `aforo_test`): **6/6 passed** in 8 s:
  READ-COMMITTED session; `active_key` is `STORED GENERATED` with a unique index; a second active booking of
  the same user and event is refused by the index (`409 booking-exists`, whole unit rolled back) while a
  cancelled one leaves the index; a second `lockForUpdate()` writer waits (1205 after 1 s); no gap lock at
  READ COMMITTED (an insert into a locked empty range does not wait); a unit that hit a (simulated) 1213
  deadlock is retried from a fresh read and counted once in `/metrics`.
- Conformance against the compose stack (test mode, `AFORO_TEST_BIND_ANY=true`, port on 127.0.0.1:20790,
  receiver through `host.docker.internal:29101`):
  - full profile on the first (bookworm) image: acceptance 63/63, security 148/148, webhooks 6/6,
    **race 5/5 with 300 clients on 50 seats**; the full contract layer (Schemathesis) ran at about 4 requests/s
    and was stopped after 46 min so the shared lock was not held longer (E007);
  - full contract layer alone, capped at 28 min under the lock (rebuilt image at ca9f820, test mode, fresh
    stack): **killed at the cap, no verdict**. 18,894 requests in 1,684 s, **11.2 req/s** on average, falling
    from ~9.5-16/s in the first 7 min to ~5-10/s at the end as the snapshot grew; 2,468 2xx, 16,450 4xx, **0 5xx**
    (from `/metrics`). The earlier SQLite run needed 1,680 s for this layer; on MySQL it does not finish within
    the cap. Known limit of the snapshot design (E010, proposal P1);
  - fast profile on the final (Alpine) image: **273/273** (acceptance 63, security 148, webhooks 6, race 5,
    contract 51).
- Why it is slow (E007, measured in the container): the state is one ~1.2 MB serialized row; per unit the
  locked read takes ~6 ms, the write ~13 ms, `unserialize` ~18 ms and `serialize` ~12 ms (~49 ms); five
  empty units through `AforoRuntime` took 478 ms, ~95 ms each, so ~46 ms per unit goes to building the
  runtime and the Aforo object graph (not broken down further). Every request is one unit under the same row lock.
- E007's ~4-10 req/s vs D4's ~21 req/s: the contract layer ran on a ~1.2 MB snapshot with full request
  handling (writes, schema validation), while D4 ran on a fresh stack (snapshot ~0.46 MB after the bench)
  and its read path mostly answers 429 from the rate limiter before dispatch.

## D3 — OWASP ZAP API scan

Production-like stack (no test mode), `zap-api-scan.py` from the compose network, OpenAPI from
`/openapi.json`, authenticated as a user registered through the API that owns one organization (Bearer via
the replacer). 61 imported URLs, 9 min 6 s. **0 High**, 1 Medium, 1 Low; FAIL 0, WARN 2, PASS 118.
- Medium: Cross-Domain Misconfiguration (10098), `Access-Control-Allow-Origin: *` on 5 `/api/v1/*` URLs,
  from Laravel's default `HandleCors`. The spec says CORS is off by default: removed (E009, feature test).
- **Rescan after the fix** (rebuilt image at ca9f820, `cap_drop: [ALL]`, `no-new-privileges`, same setup,
  9 min 36 s): **0 High, 0 Medium, 1 Low** (90004 on 5 responses); FAIL 0, WARN 1, PASS 119.
- Low: Cross-Origin-Resource-Policy missing (90004) on 5 responses (as on L02/L04).
- Informational: expected 4xx, authentication request, the calendar feed token in the URL (by contract),
  non-storable content.

## D4 — Octane (FrankenPHP) vs PHP-FPM + nginx

> Update 2026-12-21: superseded by the relational store; see "Wave 2" below for the figures before and after.

`bench/k6-read.js` (same profile as L04): constant arrival rate for 20 s, authenticated list of one
organization's events with one owner token (the per-user quota answers most requests 429; every request
still takes the snapshot lock). Both runtimes: 4 workers, `cpus: 2`, `mem_limit: 512m`, the same MySQL;
k6 in the compose network; the outbox worker running. Peak RSS from `docker stats` during each run.

| Target | Octane achieved | Octane p50 / p95 / p99 | FPM achieved | FPM p50 / p95 / p99 |
|---|---|---|---|---|
| 10/s | 10.0/s | 60 / 118 / 166 ms | 10.0/s | 65 / 102 / 130 ms |
| 15/s | 15.0/s | 53 / 97 / 132 ms | 15.0/s | 64 / 114 / 214 ms |
| 20/s | 19.8/s | 127 / 334 / 407 ms | 20.0/s | 119 / 549 / 622 ms |
| 25/s | 21.0/s | 1.95 / 3.02 / 3.11 s | 22.3/s | 1.21 / 2.20 / 2.23 s |
| 50/s | 20.8/s | 7.8 / 14.6 / 15.2 s | 22.3/s | 6.9 / 12.9 / 13.4 s |
| 100/s | 21.0/s | 13.2 / 19.1 / 19.1 s | not run | |

- Max RPS: **~21/s Octane, ~22/s FPM**, both capped by the single snapshot row lock (ADR 0006/0008), not by the
  runtime. Highest rate with p99 < 250 ms: **15/s** for both. 0 failed requests in every run.
- RSS: Octane API **139-171 MiB**; FPM **60 MiB** + nginx 13-19 MiB; MySQL 486-513 MiB.
- Caveat: each run registers one user and organization, so later runs (FPM after Octane) see a slightly
  larger snapshot.

### Rerun on the hardened images (2026-12-17, ~18:10)

Same script, rates and limits, on the images rebuilt after the ADR 0008 review (Alpine, `cap_drop: [ALL]`,
`no-new-privileges`, MySQL lock-wait 5 s, no binlog). Fresh stack; run alone under the conformance lock; the
laptop at 43-45 % system RAM (the earlier run had other stacks at 92-98 %).

| Target | Octane achieved | Octane p50 / p95 / p99 | FPM achieved | FPM p50 / p95 / p99 |
|---|---|---|---|---|
| 10/s | 10.0/s | 47 / 57 / 72 ms | 10.0/s | 54 / 65 / 85 ms |
| 15/s | 15.0/s | 45 / 69 / 77 ms | 15.0/s | 55 / 80 / 91 ms |
| 20/s | 20.0/s | 47 / 74 / 88 ms | 20.0/s | 57 / 87 / 99 ms |
| 25/s | 24.2/s | 419 / 687 / 724 ms | 24.0/s | 471 / 797 / 867 ms |
| 50/s | 24.3/s | 6.1 / 11.1 / 11.5 s | 24.1/s | 6.2 / 11.2 / 11.7 s |
| 100/s | 24.2/s | 11.5 / 16.5 / 16.5 s | not run | |

- Max RPS: **~24/s for both** (earlier ~21/s and ~22/s); highest rate with p99 < 250 ms: **20/s for both**
  (earlier 15/s). Octane is 7-12 ms faster at p50 below saturation; at saturation both are bound by the same
  snapshot row lock. 0 failed requests in every run.
- RSS: Octane API **122-166 MiB**; FPM **58-59 MiB** + nginx 13-19 MiB; MySQL 476-505 MiB.
- The gain over the first run is not attributed to one cause: images, the review fixes and the host load
  (RAM 43-45 % vs 92-98 %) all changed between the two runs.

## D5 — Jaeger

`AFORO_OTLP_ENDPOINT=http://jaeger:4318 docker compose --profile full up -d`: Jaeger lists the service
`aforo-l07`; a request sent with `traceparent` shows up under the same trace id as a server span named
`GET /healthz` with `http.request.method`, `http.route`, `http.response.status_code` and a CHILD_OF reference to
the caller's span. Only the HTTP server span exists (no SQL spans): `OtlpTraceExporter` is a minimal
OTLP/HTTP JSON exporter, no SDK. The `vhs` recording of `docker compose up` was **skipped** (optional).
The Jaeger service and profile `full` left compose in wave 3 (ADR 0012: no Jaeger image without High
findings); to repeat D5, run any OTLP/HTTP collector on the `aforo` network and set `AFORO_OTLP_ENDPOINT`.

## D6 — k6 race against MySQL

> Update 2026-12-21: superseded by the relational store; see "Wave 2" below for the figures before and after.

`conformance/k6/race.js` of the pinned spec (300 VUs, one booking each, 50 seats, waitlist): **seatsTaken 50,
waitlistTaken 25 (exact), 0 server errors**; but 57 of 300 requests hit k6's 60 s client timeout (median
26.9 s, 2.8 requests/s), so the k6 `checks` threshold failed (90.5 %). `aforo_db_retries_total` stayed absent:
no deadlock or lock-wait retry happened (writers queue on one row lock). Same root cause as E007.

Rerun on the hardened images (2026-12-17, ~18:05, alone under the conformance lock, RAM 43 %): **seatsTaken 50,
waitlistTaken 25, full 225 (exact), 0 server errors, 0 requests over the 60 s timeout, checks 100 %** (the k6
threshold passes). Latency: median 9.2 s, p95 18.4 s, max 19.5 s, 15.1 requests/s; the run took ~20 s.
`aforo_db_retries_total` again absent (0 retries). Peak memory: API 162 MiB, worker 51 MiB, MySQL 524 MiB.
The race now passes, but the tail is still long (every booking waits on one row lock); as with D4, the change
against the first run is not attributed to one cause (images, review fixes, host load).

## D7 — bounded state

- `Store::prune()` drops expired idempotency records (24 h), expired refresh tokens (14 d), revoked
  families no token refers to, and audit entries older than `AFORO_AUDIT_RETENTION_DAYS` (365; 0 keeps all);
  rate-limit windows are dropped once elapsed (unit tests). `php artisan aforo:prune` runs it; the long-running
  worker runs it every minute. In the container on the bench data: 0 to prune (nothing expired yet).
- The SQLite store truncates its WAL every 100 commits per process (E005: one fast conformance run had left a
  760 MB WAL). The state is still one row: "TTL indexes" on MySQL rows need the relational design.

## Review of ADR 0008 (2026-12-17)

Independent fresh-context review: approved with observations, no blockers; 11 findings applied (see the
ADR's Review section): missing snapshot row now refused, mirror drift rolls back and blocks `aforo:prepare`,
`--innodb-lock-wait-timeout=5` (worst case ~15 s plus backoff over 3 attempts), `cap_drop: [ALL]` and
`no-new-privileges`. Run on Docker after the 16:55 reset: Pest `requires-docker` **8/8** (the 6 earlier
plus the missing-row and mirror-drift tests); the stack starts healthy with `cap_drop: [ALL]` and
`no-new-privileges` on FrankenPHP (api, worker) and php-fpm (readyz 200 through nginx); MySQL reports
`innodb_lock_wait_timeout` 5 and `log_bin` 0. Trivy on the rebuilt images: still 0 High/Critical.

## Wave 2 (2026-12-21): relational MySQL store (ADR 0009, proposal P1 done)

Miguel gave the green light for P1. ADR 0009 replaces the single locked snapshot row of ADR 0008 with one
table per store collection: write units lock the event row at READ COMMITTED, bookings are read from
`aforo_bookings` (the `active_key` index guards real rows), every other row is version-checked, conflicts
and deadlocks rerun the unit (at most 5), counters are added after the commit, TTL indexes back
`aforo:prune`. SQLite (local-lite) keeps the snapshot. Code: 6d2ab18; `requires-docker` Pest **10/10**,
`make ci` green (Pest 104, Larastan, fast conformance on SQLite **273/273**).

Same images and limits as the 2026-12-17 rerun (Alpine FrankenPHP and php-fpm, `cpus: 2`, `mem_limit: 512m`,
MySQL 8.4.13 with lock-wait 5 s); every timed run alone under the conformance lock; images rebuilt from
6d2ab18 (octane 456 MB, fpm 228 MB as listed by `docker image ls`). Windows RAM is given per run (the
2026-12-17 rerun had 43-45 % used).

### D6 — k6 race (300 clients, 50 seats), before / after

| Run | seats / waitlist / full | 5xx | median | p95 | max | req/s | DB retries |
|---|---|---|---|---|---|---|---|
| Snapshot, 2026-12-17 rerun (RAM 43 %) | 50 / 25 / 225 | 0 | 9.2 s | 18.4 s | 19.5 s | 15.1 | 0 |
| Snapshot, rebuilt from 3e56bb8, 20:33 today (RAM 41 %) | 50 / 25 / 225 | 0 | 9.27 s | 19.09 s | 20.3 s | 14.4 | 0 |
| **Relational (ADR 0009), 18:49 (RAM ~59 %)** | **50 / 25 / 225** | **0** | **2.73 s** | **4.99 s** | **5.21 s** | **50.3** | **0** |

Relational: the 300 bookings finished in ~5.4 s (k6 `checks` 100 %); every booking still queues on the one
event row by design (RN-04), at ~17 ms per booking unit instead of ~65 ms. Peak memory: API 146 MiB,
worker 44 MiB, MySQL 475 MiB.

### D4 — bench (`bench/k6-read.js`, one owner token), before / after

| Target | Snapshot Octane (12-17, RAM 43-45 %) | Snapshot Octane (today, RAM 41-42 %) | Relational Octane (RAM 56-59 %) | Relational FPM (RAM 36-59 %) |
|---|---|---|---|---|
| 10/s | 47 / 57 / 72 ms | 10.0/s: 48 / 70 / 85 ms | 10.0/s: 43 / 66 / 79 ms | 10.0/s: 48 / 54 / 58 ms |
| 15/s | 45 / 69 / 77 ms | 15.0/s: 45 / 69 / 80 ms | 15.0/s: 34 / 45 / 53 ms | 15.0/s: 44 / 48 / 57 ms |
| 20/s | 47 / 74 / 88 ms | 20.0/s: 47 / 77 / 95 ms | 20.0/s: 37 / 51 / 55 ms | 20.0/s: 44 / 50 / 56 ms |
| 25/s | 24.2/s: 419 / 687 / 724 ms | 23.9/s: 494 / 924 / 945 ms | 25.0/s: 33 / 38 / 50 ms | 25.0/s: 44 / 50 / 54 ms |
| 50/s | 24.3/s: 6.1 / 11.1 / 11.5 s | 24.6/s: 6.0 / 10.8 / 11.2 s | 50.0/s: 32 / 37 / 42 ms | 49.9/s: 42 / 49 / 57 ms |
| 100/s | 24.2/s: 11.5 / 16.5 / 16.5 s | 24.0/s: 11.6 / 16.7 / 16.8 s | 67.0/s: 2.95 / 4.99 / 5.16 s | 60.2/s: 3.64 / 6.54 / 6.65 s |
| 200/s | not run | 24.6/s: 14.4 / 16.3 / 16.3 s | 68.6/s: 5.74 / 5.88 / 5.90 s | not run |
| 400/s | not run | not run | 68.0/s: 5.83 / 5.97 / 6.01 s | not run |

- Cells give achieved rate: p50 / p95 / p99 (achieved = target unless stated).
- Max RPS: snapshot ~24/s for both runtimes (12-17, and again today on the rebuilt snapshot image); **relational ~67-71/s Octane, ~60/s FPM**. Highest
  rate with p99 < 250 ms: snapshot 20/s; **relational 50/s for both** (100/s saturates). 0 failed requests
  in every run. Relational Octane was measured twice (RAM 56-59 % and 28-38 %): 67-69/s and 71/s max.
- What still bounds it: the bench uses one user, whose rate-limit window row is locked by every request of
  that user (a per-user quota serializes that user by design); a request holds it for ~15 ms. Different
  users do not share a lock.
- RSS: Octane API 125-149 MiB; FPM 45-57 MiB + nginx 14-16 MiB; MySQL 470-508 MiB.

### D2 — full conformance profile on MySQL (incl. the Schemathesis contract layer)

Run 1 (relational image at 6d2ab18, test mode, 20:38-20:59, RAM 42 %): **the contract layer finished**:
Schemathesis 23,975 generated cases in **1,153.5 s** (19.2 min; the snapshot design never finished: stopped at
46 min in E007, killed at the 28 min cap in E010; SQLite needs ~1,680 s); 25,725 requests counted by
`/metrics` over the whole profile (~21 req/s during the contract layer, ~18/s at the end). Totals **377 passed,
2 failed** (acceptance 62/63, security 148/148, webhooks 6/6, race 5/5, contract 50/51, newman 106/106);
`aforo_db_retries_total{reason="conflict"}` 6. The two failures were real defects of the new store, fixed:
- `013-auth-logout.hurl`: a second logout of the same token family answered 500 (E012): revoking a family
  writes its key without reading it first, and the row existed, so the INSERT hit the primary key on every
  rerun. `MysqlTable` now turns such a blind write into a version-checked update after a duplicate key
  (one extra query, only on that path). Pest test red before, green after.
- Schemathesis `POST /orgs/{orgId}/members` with a 251-character e-mail: 500 (E013): the
  `aforo_invitations_by_email` key `org|email` is up to 291 characters, the row key allowed 255. A forward
  migration widens every row key to 512. Pest test with a 254-character e-mail.

Run 2 (image rebuilt from e38f948 with both fixes, 21:57-22:19, RAM 43-44 %): **379 passed, 0 failed**
(acceptance 63, security 148, webhooks 6, race 5, contract 51, newman 106); Schemathesis 23,954 generated
cases, all passed, **1,171 s** (19.5 min); 25,712 requests; 0 DB reruns; 0 error log lines in the API.
Same total as the SQLite e2e evidence of v1.0.1 (379/379, `evidence/2026-11-30`).

### Decision

Keep ADR 0009: every measured figure is better on the same images and similar host load (race p95 19.1 s →
5.0 s; max RPS ~24 → ~68-71 Octane / ~60 FPM; p99 < 250 ms up to 20/s → 50/s; the full profile finishes on
MySQL, 379/379). The bigger follow-ups are listed in STATE.md "Next step".

## Waves 2b and 3 (2026-12-22): seat counts (ADR 0010), binary log (ADR 0011), vulnerability sweep (ADR 0012)

Coordinator scope: the ADR 0009 follow-ups, measured before and after, keeping only what helps; then the
wave 3 sweep with every vulnerability fixed. Every timed run alone under the conformance lock; Windows RAM
per run. New bench: `bench/k6-list.js` (20 published events, 120 users with one booking each, each request
lists the org's events with another user's token).

### Same-session A/B (03:50-04:04, RAM 50-52 %)

Images alternated in one lock hold, two rounds: **before** = rebuilt from fd42647 (ADR 0009); **draft** =
seat counts + short limit transactions; plus the draft on MySQL without the binary log. All on the
hardened MySQL image (ADR 0012) with the binary log on unless stated.

| Bench | Before (fd42647) | Draft (both changes) | Draft, binlog off |
|---|---|---|---|
| D4 Octane 50/s: p50 / p95 / p99 | 35 / 48 / 61 ms; 35 / 47 / 65 ms | 42 / 55 / 73 ms; 42 / 53 / 65 ms | 37 / 46 / 57 ms; 37 / 44 / 52 ms |
| D4 Octane 100/s offered: achieved | 66.1 / 66.9 req/s | 61.8 / 60.8 req/s | 62.8 / 62.5 req/s |
| List 25/s: p50 / p99 | 64 / 102 ms; 60 / 89 ms | 47 / 68 ms; 47 / 67 ms | not run |
| List 50/s: p50 / p99 (dropped) | 1.62 s / 3.44 s (87); 1.42 s / 2.67 s (66) | 47 / 87 ms (0); 46 / 78 ms (0) | not run |

0 failed requests and 100 % checks in every run. Read:
- **Seat counts: keep.** Lists stop counting bookings per event: MySQL `Com_select` per list request
  27.6 → 7.25 (probe of 20 sequential lists, 2026-12-21/22; 7.45 on the final image), and the list
  bench holds 50 req/s at p99 < 90 ms where the old design saturates.
- **Short limit transaction: reverted.** It did not raise the single-user ceiling (66-67 → 61-62 req/s)
  and added ~5-8 ms at 50 req/s; the extra commit costs more than the shorter row lock saves. A
  cross-evening comparison had suggested a gain (before 43/s at 22:39 under host load, draft 65/s at
  01:04); the A/B showed it was the host.
- **Binary log: keep (ADR 0011).** Off vs on, same image: ceiling 62.5-62.8 vs 60.8-61.8 req/s,
  ~5 ms more at 50 req/s.

### Final images (ADR 0010 seat counts only, binlog on, hardened MySQL and nginx), 05:41-06:10, RAM 47-57 %

| Run | Result |
|---|---|
| List 25/s / 50/s | p99 106 / 164 ms, checks 100 %, 0 failed |
| Probe, 20 sequential lists | 7.45 selects per request |
| D4 Octane 50/s | 36 / 51 / 83 ms; 100/s offered → 65.2 req/s, p99 5.5 s |
| D4 FPM + nginx (hardened, user `nginx`) 50/s | 45 / 55 / 61 ms; 100/s → 58.7 req/s; 200/s → 58.3 req/s |
| k6 race, 300 clients / 50 seats | 50 / 25 / 225 exact, 0 5xx, checks 100 %, median 2.74 s, p95 4.99 s, max 5.21 s, 49.7 req/s |
| Full conformance on MySQL | **379/379** (acceptance 63, security 148, webhooks 6, race 5, contract 51, newman 106); Schemathesis 23,954 generated, all passed, 1,243.8 s; 25,719 requests; DB reruns: conflict 3; 0 error log lines; `evidence/2026-12-22/conformance-L07.json` |
| Pest `requires-docker` on the hardened MySQL | 14/14 (60 assertions), run outside the lock at 06:10 |

Peak memory: API 120-153 MiB, worker 43-45 MiB, MySQL 470-519 MiB, FPM 61 MiB, nginx 23 MiB.

Draft-image runs that are not used for decisions (recorded for completeness): 2026-12-22 01:11 full
conformance 377/379 with two Schemathesis 10 s read timeouts; 02:09-02:46 rerun with an InnoDB
transaction sampler 379/379 (contract 2,078 s), no transaction older than 4 s (E016).

### Wave 3 vulnerability sweep

Before/after counts and every finding: docs/security-notes.md, "Wave 3 sweep". After: 0 vulnerabilities,
secrets or misconfigurations in `trivy fs` and in all four images the compose file runs (Octane, FPM,
MySQL, nginx). Image sizes (`docker image ls`): Octane 458 MB, FPM 230 MB, MySQL 1.11 GB, nginx 104 MB.

## Teardown

See the end of the session report (STATE.md); `docker compose -p l07-aforo --profile bench down -v`,
the built images removed (`l07-aforo`, `l07-aforo-fpm`, `l07-aforo-mysql`, `l07-aforo-nginx`).
