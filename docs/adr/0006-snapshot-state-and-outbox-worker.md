# ADR-0006: One serialized SQLite snapshot, `aforo:work` outbox worker, Guzzle transport

- Status: Aceptado (accepted); amends ADR 0001 and ADR 0002 for the local-lite runtime
- Date: 2026-11-30

## Context
- The Application layer (`App\Application\Aforo` + `Store`) holds the full spec state in plain PHP objects so every
  rule is unit-testable without a database, and the same core is shared with the L08 reference.
- Local-lite runs one SQLite file and no Docker (ADR 0003, 0004). RN-04 needs serialised writers.
- Webhooks need per-attempt URL re-validation, no redirects and real-time backoff (spec §3.6).

## Decision
- `SnapshotRepository` stores the whole `AppState` (store, metrics, keys, limiter windows) as one row in
  `aforo_snapshot`; each request and each worker step runs inside `BEGIN IMMEDIATE`, read → work → write → COMMIT,
  ROLLBACK on any error. `:memory:` keeps the snapshot in-process for tests.
- RN-02 uniqueness and RN-04 capacity are enforced in `Store` under that lock instead of an index or row lock.
- `php artisan aforo:work [--once]` drains the outbox (pick under lock, send outside, record under lock); no
  Laravel queue. Transport is Guzzle with `allow_redirects: false`, 10 s timeout; `GlobalUrlPolicy` re-resolves DNS.
- Migration plan: forward-only `CREATE TABLE IF NOT EXISTS`; rollback = stop processes and delete the file.

## Alternatives
- Eloquent tables per aggregate (ADR 0001/0002 as written): kept as the MySQL 8.4 design; not built in v1.
- `database` queue + `Http` facade: rejected; the facade follows redirects unless told otherwise and the queue
  adds a jobs table without adding a guarantee the IMMEDIATE lock does not already give.

## Consequences
- + Linearizable writes; RN-04 holds for the 300-client race by construction.
- − Every request rewrites the snapshot: throughput is bounded by snapshot size (fine for the reference data set).
- − MySQL design stays on paper until a follow-up slice (needs-miguel decision).

- Amended by ADR 0009 (2026-12-21): on MySQL the state is one table per collection; write units lock the event row (`lockForUpdate()` at READ COMMITTED), bookings are read from `aforo_bookings` (its `active_key` index guards real rows), other rows carry a version checked on write, TTL indexes back `aforo:prune`. The SQLite snapshot is unchanged.

## Review
- Aceptado el 2026-11-30 por el revisor agente (Claude Code, revisión delegada por Miguel; v1.0.1).
- Checked: `aforo_snapshot` single row, `unserialize` with an allowlist, Guzzle with `allow_redirects: false` and 10 s timeouts, `GlobalUrlPolicy` re-resolution. Throughput limit accepted for the reference data set.
