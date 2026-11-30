# Docker phase

Objective: Run every check that needs containers once Miguel authorizes Docker for this repo.
Branch: `main`
Delivery: direct merge to main after local `make ci`
Runner: `docker compose up -d --wait && make e2e`

## Specs
- S1 Protocol §3.0.5: every task that needs Docker is listed here as `needs-miguel` with the RAM estimate.
- S2 Sheet L07: MySQL 8.4 with lockForUpdate at READ COMMITTED, generated column `active_key`, Octane (FrankenPHP) vs PHP-FPM numbers, OCI image.

## Tasks
| ID | Task | Specs | Route | Status | Commit |
|---|---|---|---|---|---|
| D1 | OCI image (FrankenPHP, non-root), size, Trivy scan (0 High/Critical) | S1, S2 | inline | needs-miguel (autorizar Docker; RAM estimada: 1 GB) | |
| D2 | MySQL 8.4 in compose; migrations with `active_key`; Pest `requires-docker` group (deadlock retry, READ COMMITTED); full conformance against MySQL | S1, S2 | inline | needs-miguel (autorizar Docker; RAM estimada: 2 GB) | |
| D3 | OWASP ZAP API scan against the compose stack (0 High) | S1 | inline | needs-miguel (autorizar Docker; RAM estimada: 2 GB) | |
| D4 | Octane (FrankenPHP) vs FPM + nginx bench: R1 fixed k6 profile, RSS, p99, max RPS | S1, S2 | inline | needs-miguel (autorizar Docker; RAM estimada: 2.5 GB) | |
| D5 | Jaeger OTel exporter and the `vhs` recording of `docker compose up` | S1 | inline | needs-miguel (autorizar Docker; RAM estimada: 1 GB) | |
| D6 | k6 race profile (300 clients, 50 seats) against MySQL 8.4: exact invariants, deadlock retries in `/metrics` | S1, S2 | inline | needs-miguel (autorizar Docker; RAM estimada: 2 GB) | |
| D7 | Bounded state: expire idempotency records, refresh tokens, limiter windows and audit by TTL (MySQL rows with TTL indexes; review A3/S6) | S1 | inline | needs-miguel (autorizar Docker; RAM estimada: 1 GB) | |
