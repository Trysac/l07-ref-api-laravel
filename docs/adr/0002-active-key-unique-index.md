# ADR-0002: One active booking per user and event as a database index

- Status: Aceptado (accepted); superseded for local-lite by ADR 0006, MySQL design kept for docker phase D2; amended by ADR 0008
- Date: 2026-11-30

## Context
- RN-02: a user has at most one active (confirmed or waitlisted) booking per event, also under concurrent requests
  with different idempotency keys (race layer).
- MySQL 8.4 has no partial indexes; SQLite has them.

## Decision
- MySQL: generated column `active_key VARCHAR(80) AS (IF(status IN ('confirmed','waitlisted'),
  CONCAT(event_id, ':', user_id), NULL)) STORED` with a UNIQUE index (NULLs do not collide).
- SQLite: partial unique index `bookings(event_id, user_id) WHERE status IN ('confirmed','waitlisted')`.
- One migration branches on `DB::getDriverName()`. A unique violation maps to `409 booking-exists`.

## Alternatives
- Application check only: rejected; it is the lock that guarantees it today, the index is the safety net.

## Consequences
- + The rule holds even if a code path forgets the check.
- − Two DDL variants in one migration; the MySQL one is exercised only in the docker phase.
- Amended by ADR 0006: local-lite has no bookings table; the rule is checked in the booking operation under
  the snapshot write lock, so concurrent requests cannot both pass it.
- Revisit when: the docker phase runs the migration on MySQL 8.4.

- Amended by ADR 0008 (2026-12-17): on MySQL the `active_key` unique index exists on `aforo_bookings`, a write-only mirror of the snapshot; a collision answers `409 booking-exists`. Bookings are still read from the snapshot.

- Amended by ADR 0009 (2026-12-21): on MySQL the state is one table per collection; write units lock the event row (`lockForUpdate()` at READ COMMITTED), bookings are read from `aforo_bookings` (its `active_key` index guards real rows), other rows carry a version checked on write, TTL indexes back `aforo:prune`. The SQLite snapshot is unchanged.

## Review
- Aceptado el 2026-11-30 por el revisor agente (Claude Code, revisión delegada por Miguel; v1.0.1).
- Checked: no bookings table in local-lite; the one-active-booking rule lives in the booking operation under the snapshot lock (ADR 0006). The generated-column index remains the MySQL design for D2.
