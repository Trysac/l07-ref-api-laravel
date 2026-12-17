# ADR-0008: MySQL 8.4 snapshot store with a bookings mirror; Octane (FrankenPHP) image

- Status: Aceptado (accepted) for the docker phase; pending independent review
- Date: 2026-12-17

## Context
- Docker phase D2 (sheet L07): MySQL 8.4, `lockForUpdate()` at READ COMMITTED (ADR 0001), the
  `active_key` generated column (ADR 0002). The application keeps its whole state in one
  serialized snapshot (ADR 0006); rewriting it as Eloquent tables per aggregate is a new slice.
- D1/D4: an OCI image on Octane (FrankenPHP) and a PHP-FPM + nginx comparison.

## Decision
- `StateRepository` with two implementations chosen by `AFORO_DB_DRIVER`: `SnapshotRepository`
  (SQLite, unchanged) and `MysqlSnapshotRepository` (Laravel `mysql` connection,
  `isolation_level: READ COMMITTED`).
- MySQL unit of work: `DB::transaction` → `aforo_snapshot` row 1 read with `lockForUpdate()` →
  work → write the row → mirror the changed bookings into `aforo_bookings` → COMMIT. Deadlocks and
  lock-wait timeouts retry the whole unit from a fresh read (3 attempts, 2-20 ms × attempt
  backoff); retries are added to `aforo_db_retries_total` in `/metrics`.
- `aforo_bookings.active_key` = `IF(status IN ('confirmed','waitlisted'), CONCAT(event_id, ':', user_id), NULL)`
  STORED with a UNIQUE index. The mirror uses plain INSERT/UPDATE (never ON DUPLICATE KEY
  UPDATE, which would turn a collision into an update of the other row); a collision rolls the
  unit back and answers `409 booking-exists`.
- Schema: `database/migrations/mysql/` (run by `aforo:prepare`), outside the default path.
- Image: one Dockerfile, targets `octane` (FrankenPHP 1.14 worker mode via `octane:frankenphp`,
  user 10001, `setcap -r` on the binary, read-only root with tmpfs) and `fpm` (bench only).
- Test mode refuses a non-loopback `AFORO_ADDR` unless `AFORO_TEST_BIND_ANY=true`.

## Alternatives
- Eloquent tables per aggregate with `lockForUpdate()` on the event row: the design ADR 0001 wrote;
  needs the Application layer rewritten around repositories. Not in this phase (scope, Miguel).
- `upsert()` for the mirror: rejected (see above).

## Consequences
- + RN-02/RN-04 hold by the row lock as on SQLite; the index is a real database-level safety net.
- − Writers still serialize on one row: throughput is bounded by the snapshot size (D4 numbers).
- − The mirror is write-only (nothing reads it); it exists for the invariant, not for queries.

## Review
- Pending: independent review (Miguel).
