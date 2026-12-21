# ADR-0001: Pessimistic event lock at READ COMMITTED (MySQL); IMMEDIATE transactions on SQLite

- Status: Aceptado (accepted); superseded for local-lite by ADR 0006, MySQL design kept for docker phase D2; amended by ADR 0008
- Date: 2026-11-30

## Context
- RN-04: confirmed seats never exceed capacity; 300 clients race for 50 seats (conformance race layer).
- The L07 sheet fixes the MySQL 8.4 design: `lockForUpdate()` inside `DB::transaction(attempts: 3)` at READ COMMITTED.
- Protocol §3.0: no Docker on this machine, so MySQL cannot run here; the local-lite runtime is SQLite.

## Decision
- Every mutation is one `App\Infrastructure\Tx::run()` call. On MySQL it sets the session to READ COMMITTED,
  runs `DB::transaction($fn, 3)` and the booking path reads the event with `lockForUpdate()` before counting.
- On SQLite the same call opens `BEGIN IMMEDIATE` (Laravel's SQLite connector configured with
  `transaction_mode: IMMEDIATE`), so the write lock is held from the first statement and no lost update is
  possible; `busy_timeout` 10 s (as built under ADR 0006: 30 s on the snapshot connection). `lockForUpdate()` is a no-op on SQLite, so the code path is identical.
- MySQL-only tests (deadlock retry, gap-lock absence) are tagged `requires-docker` (odd/tasks/docker-phase.md D2).

## Alternatives
- Optimistic version check with retries: rejected; retries under a 300-client stampede give long tails.
- Atomic `UPDATE events SET seats_taken = seats_taken + n WHERE seats_taken + n <= capacity`: kept as a possible
  optimisation, but the waitlist decision needs the counters in PHP anyway.

## Consequences
- + One code path for both drivers; the invariant holds by construction.
- − SQLite serialises all writers; throughput is bounded by one writer (measured in the race evidence).
- Amended by ADR 0006: `Tx::run()` was not built; local-lite runs every request and worker step in
  `SnapshotRepository::transaction()` under `BEGIN IMMEDIATE`.
- Revisit when: Docker is authorised and MySQL numbers exist (docker-phase D2, D4).

- Amended by ADR 0008 (2026-12-17): the compose stack (D2) shipped `lockForUpdate()` on the single snapshot row at READ COMMITTED, not the per-event row lock; the event-row design stays the proposal for the relational slice (needs-miguel).

- Amended by ADR 0009 (2026-12-21): on MySQL the state is one table per collection; write units lock the event row (`lockForUpdate()` at READ COMMITTED), bookings are read from `aforo_bookings` (its `active_key` index guards real rows), other rows carry a version checked on write, TTL indexes back `aforo:prune`. The SQLite snapshot is unchanged.

## Review
- Aceptado el 2026-11-30 por el revisor agente (Claude Code, revisión delegada por Miguel; v1.0.1).
- Checked: `SnapshotRepository` opens `BEGIN IMMEDIATE` with `busy_timeout` 30 s; the default `sqlite` connection in `config/database.php` stays `DEFERRED` and is not used for state. The MySQL part remains a design for docker phase D2.
