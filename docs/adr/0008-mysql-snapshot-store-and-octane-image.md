# ADR-0008: MySQL 8.4 snapshot store with a bookings mirror; Octane (FrankenPHP) image

- Status: Aceptado (accepted) on 2026-12-17 after independent review (approved with observations, applied below); amended by ADR 0009 (2026-12-21)
- Date: 2026-12-17
- Amends: ADR 0001 and ADR 0002 for the compose stack (D2 shipped the snapshot row lock, not the event-row lock)

## Context
- Docker phase D2 (sheet L07): MySQL 8.4, `lockForUpdate()` at READ COMMITTED (ADR 0001), the
  `active_key` generated column (ADR 0002). The application keeps its whole state in one
  serialized snapshot (ADR 0006); rewriting it as Eloquent tables per aggregate is a new slice.
- D1/D4: an OCI image on Octane (FrankenPHP) and a PHP-FPM + nginx comparison.

## Decision
- `StateRepository` with two implementations chosen by `AFORO_DB_DRIVER`: `SnapshotRepository`
  (SQLite, unchanged) and `MysqlSnapshotRepository` (Laravel `mysql` connection,
  `isolation_level: READ COMMITTED`, set by the connector on every connect, so Octane reconnects keep it).
- MySQL unit of work: `DB::transaction` → `aforo_snapshot` row 1 read with `lockForUpdate()` →
  work → UPDATE the row → mirror the changed bookings into `aforo_bookings` → COMMIT. Deadlocks and
  lock-wait timeouts retry the whole unit from a fresh read (3 attempts, 2-20 ms × attempt
  backoff); retries are added to `aforo_db_retries_total` in `/metrics`.
- Precondition: row 1 exists before any unit (`aforo:prepare` inserts it). At READ COMMITTED a locking
  read of a missing row locks nothing, so a unit that finds no row throws instead of creating it.
- `aforo_bookings.active_key` = `IF(status IN ('confirmed','waitlisted'), CONCAT(event_id, ':', user_id), NULL)`
  STORED with a UNIQUE index. The mirror uses plain INSERT/UPDATE (never ON DUPLICATE KEY
  UPDATE, which would turn a collision into an update of the other row); a collision rolls the
  unit back and answers `409 booking-exists`. An UPDATE that changes no row means the mirror drifted:
  the unit rolls back; `aforo:prepare` refuses to start when mirror and snapshot counts differ.
- Schema: `database/migrations/mysql/` (run by `aforo:prepare`), outside the default path.
- MySQL in compose: `--innodb-lock-wait-timeout=5` (worst case ~15 s plus backoff over 3 attempts, then
  500) and `--skip-log-bin`.
- Image: one Dockerfile, targets `octane` (default; FrankenPHP 1.14 worker mode via `octane:frankenphp`,
  user 10001, `setcap -r` on the binary, read-only root with tmpfs, `cap_drop: ALL`,
  `no-new-privileges`) and `fpm` (bench only). Octane is the default because the L07 sheet (S2) asks
  for it; D4 showed the runtime is not the bottleneck: ~21 vs ~22 req/s max, RSS 139-171 vs 60 MiB,
  image 447 vs 218 MB (Octane vs FPM).
- Test mode refuses a non-loopback `AFORO_ADDR` unless `AFORO_TEST_BIND_ANY=true`.

## Alternatives
- Eloquent tables per aggregate with `lockForUpdate()` on the event row: the design ADR 0001 wrote;
  needs the Application layer rewritten around repositories. Not in this phase (scope, Miguel).
- PHP-FPM + nginx as the default runtime: smaller (218 MB, 60 MiB RSS) and as fast here, but two
  containers and not what the sheet asks; kept as the `fpm` bench target.
- `upsert()` for the snapshot or the mirror: rejected (lost first write; silent active_key update).

## Consequences
- + RN-02/RN-04 hold by the row lock as on SQLite; the index is a real database-level safety net.
- − One locked row of ~1.2 MB after a full conformance run; ~95 ms per empty unit measured in the
  container (locked read 6 ms, UPDATE 13 ms, unserialize 18 ms, serialize 12 ms; the remaining
  ~46 ms, building the runtime per unit, was not broken down).
- − Ceiling ~21 req/s (Octane) / ~22 req/s (FPM) in D4. The full Schemathesis contract layer was stopped
  after 46 min at ~4 req/s (E007); the D6 k6 race kept the 50/25 split exact with 0 5xx, but 57/300
  requests hit k6's 60 s timeout and its `checks` threshold failed (90.5 %).
- − The mirror is write-only (nothing reads it) and can drift; drift is detected (rollback, prepare check),
  not repaired.
- − `--skip-log-bin`: no point-in-time recovery and no replica path for this stack (E008).
- Revisit when: the relational design (ADR 0001/0002) is approved: lock the event row with
  `lockForUpdate()` per booking and read bookings from `aforo_bookings` (needs-miguel, STATE.md).

- Amended by ADR 0009 (2026-12-21): on MySQL the state is one table per collection; write units lock the event row (`lockForUpdate()` at READ COMMITTED), bookings are read from `aforo_bookings` (its `active_key` index guards real rows), other rows carry a version checked on write, TTL indexes back `aforo:prune`. The SQLite snapshot is unchanged.
- Amended by ADR 0011 (2026-12-22): the binary log is on again in `compose.yaml` (7-day expiry); `--skip-log-bin` (E008) is gone.
- Amended by ADR 0012 (2026-12-22): MySQL and nginx run from small local Dockerfiles over the official images (MySQL without MySQL Shell and gosu, as `mysql`; nginx with the Alpine fixes, as `nginx`); Jaeger left compose.

## Review
- 2026-12-17, independent fresh-context reviewer agent (review delegated by Miguel on 2026-12-01).
  Verdict: approved with observations, no blockers. Findings and handling:
  1. Consequences without measured limits → added (above).
  2. Octane default not justified; FPM missing from Alternatives → added.
  3. Status said accepted before review → this section; status set after the fixes.
  4. ADR 0001/0002 not amended → "Amended by ADR 0008" lines added.
  5. Missing row 1 + upsert could lose a first write → unit throws when the row is missing; UPDATE
     instead of upsert; Pest test (requires-docker).
  6. Mirror updates matching 0 rows passed silently → rollback on 0 rows; count check in `aforo:prepare`;
     Pest test (requires-docker).
  7. 50 s lock-wait default × 3 attempts → `--innodb-lock-wait-timeout=5`; worst case stated above.
  8. `--skip-log-bin` not in the ADR → Consequences.
  9. (nit) `cap_drop: [ALL]`, `no-new-privileges` → added to the app and fpm services.
  10. (nit) 6+13+18+12 ≠ 95 ms; E007 vs D4 rates → accounted for here and in docs/docker-phase.md.
  11. (nit) session SET remembered per object → removed; the connector config sets it on every connect.
  Verified on Docker the same day: requires-docker 8/8 (tests for 5 and 6 included); the stack is
  healthy with `cap_drop: [ALL]` and `no-new-privileges`; MySQL reports lock-wait 5 s and no binlog.
