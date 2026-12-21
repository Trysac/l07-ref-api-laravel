# ADR-0009: Relational MySQL store: one table per collection, event-row lock, versioned rows

- Status: Proposed (2026-12-21); measurements pending, see "Measured" below
- Date: 2026-12-21
- Amends: ADR 0008 (MySQL snapshot store) and, on MySQL, ADR 0001, ADR 0002 and ADR 0006
- Decided by: Miguel gave the green light for proposal P1 (wave 2, 2026-12-21)

## Context
- ADR 0008 kept the whole state as one serialized MySQL row (~1.2 MB after a full conformance run),
  read with `lockForUpdate()`, rewritten by every request. Measured on 2026-12-17: ~95 ms per unit,
  a ceiling of ~24 req/s for both runtimes (D4), k6 race p95 18.4 s (D6), and the full Schemathesis
  contract layer never finished on MySQL (E007: stopped at 46 min; E010: killed at the 28 min cap).
- ADR 0001/0002 described the intended MySQL design: lock the event row for bookings at READ
  COMMITTED, read bookings from `aforo_bookings`, the `active_key` unique index; D7 asked for TTL
  indexes. The Application layer (shared with L08) works on a `Store` of in-memory maps.

## Options
1. Eloquent models and repositories per aggregate (ADR 0001 as first written): rewrites every use case
   of the shared core; weeks, and a second copy of the rules to keep in step with L08.
2. Keep the snapshot and shrink it (compression, splitting hot parts): still one global lock.
3. **Table-backed store** (chosen): each `Store` map becomes a `Table` (ArrayAccess) with an in-memory
   implementation (SQLite snapshot, tests) and a MySQL implementation that reads and writes one row
   per entry. Use cases keep their code; full scans become `where()` on indexed columns.

## Decision
- `App\Application\Table`: keyed collection with `where(property, value)`, `lock(key)`, TTL deletes.
  `Store` holds 16 tables; `bookingsByEvent` is gone (`where('eventId')`); the audit log is keyed by id.
  The SQLite snapshot (ADR 0006) is unchanged in behaviour and still reads snapshots written before.
- MySQL (`MysqlStateRepository`, `MysqlTable`): one table per collection, columns `id`, `ver`, `body`
  (the serialized entry, same class allow-list) plus copied columns for queries, unique keys and TTL:
  `aforo_bookings(org_id, event_id, user_id, status, seats, seq, active_key)`, `aforo_orgs.slug` UNIQUE,
  `aforo_idempotency.expires_at`, `aforo_refresh_tokens.expires_at`, `aforo_audit.at`, `aforo_limits.started`.
- Unit of work = one transaction at READ COMMITTED (connector setting, ADR 0001):
  - only the rows a request touches are read; an identity map keeps one object per row;
  - **write units lock the event row** (`SELECT ... FOR UPDATE`) when they read it, so bookings,
    cancellations, check-ins and promotions of one event queue on that row (RN-04) and other events
    run in parallel; GET units take no entity locks; rate-limit windows are locked per key;
  - every other changed row is written with `UPDATE ... WHERE id = ? AND ver = ?`; a row changed since it
    was read is a conflict; unique keys (e-mail, slug, membership, Idempotency-Key, `active_key`) settle
    inserts that race;
  - the last-owner check locks the organization row first (two owners demoting each other is a write skew);
  - deadlock, lock-wait timeout, version conflict or duplicate key rerun the whole unit from fresh reads,
    at most 5 attempts with 1-10 ms × attempt backoff; reruns are counted in
    `aforo_db_retries_total{reason=deadlock_or_lock_timeout|conflict}`; an `active_key` duplicate that
    survives the reruns answers `409 booking-exists` (ADR 0002);
  - Prometheus counters are added after the commit in one autocommit upsert (no counter row lock held
    across a unit); sequence numbers come in blocks of 2^20 from an AUTO_INCREMENT table;
  - signing keys and the seed version live in `aforo_meta` (one small row, read per unit).
- `aforo:prepare` runs the migration and, once, imports an ADR 0008 snapshot row into the tables (the
  old row stays for rollback). Test-mode reset empties the tables and writes the seed.
- `aforo:prune` (and the worker every minute) deletes by range on the TTL indexes.

## Consequences
- + No global lock: throughput and latency no longer depend on the size of the whole state.
- + The `active_key` index guards real reads (bookings are read from `aforo_bookings`).
- − Two persistence paths (snapshot for SQLite, rows for MySQL) behind one `Table` API; the MySQL path
  is covered by the `requires-docker` Pest group (10 tests) and the conformance suite on compose.
- − Optimistic rows can be rerun under contention; rate-limit rows of one user serialize that user's
  requests (by design of a per-user quota).
- − Rows hold serialized PHP objects, not one column per field: SQL reporting needs PHP to decode.

## Measured
To be filled in by the D4 bench, the k6 race and the full conformance profile on the same images and
host conditions as the 2026-12-17 baseline (docs/docker-phase.md, "Wave 2").

## Revisit when
- A second consumer needs SQL access to every field (then move hot fields to real columns).
