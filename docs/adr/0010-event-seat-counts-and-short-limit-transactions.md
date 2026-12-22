# ADR-0010: Seat counts on the event row (rate-limit hits in a short transaction: tried, reverted)

- Status: Accepted (2026-12-22) for decision 1; decision 2 measured and rejected (reverted before commit)
- Date: 2026-12-21 (measured and decided 2026-12-22)
- Amends: ADR 0009 (relational MySQL store)
- Decided by: main session (wave 2 follow-ups of ADR 0009, development scope), measured before/after

## Context
ADR 0009 removed the global lock. Two hot spots were left:
- Every event in a list (and every availability or event view) counted its seats by reading its
  bookings: one `aforo_bookings` query per listed event (20 per page by default).
- Each request's rate-limit window row was read with `SELECT ... FOR UPDATE` at the start of the unit
  and written at its end, so all requests of one user queued behind each other's whole unit (~15 ms).
  The single-user D4 bench measured that queue.

## Decision
1. **Seat counts on `aforo_events`** (forward migration `2026_12_21_000002`, with backfill):
   `seats_taken` (confirmed + checked-in seats) and `waitlist_taken`.
   - Kept in step in the unit that writes bookings: after the flush, the repository locks the rows of
     the events whose bookings it wrote (id order), then recounts them from `aforo_bookings` in one
     `UPDATE`. Every unit that changes bookings of an event therefore commits counts and bookings
     together, and a reader that locks the event row sees both from the same commit. Reset and the
     ADR 0008 import recount every event.
   - Read with the event row (`MysqlTable` "derived" columns; the locked re-read refreshes them).
     `Store::eventCounters()` uses them unless the unit holds bookings of that event, in which case
     it counts those bookings (what SQLite always does). The counts are not in the serialized entry,
     so the SQLite snapshot is unchanged.
2. **Rejected after measuring: rate-limit hits in their own short transaction** on a second MySQL connection:
   `AppState::applyLimit()` reads the window `FOR UPDATE`, counts the hit and writes it back, then
   commits, before the request's work runs. The window row is locked for two statements, not for the
   unit. A unit that reruns (conflict, deadlock) reuses the hit it made, so a rerun does not count the
   request twice. A hit is kept even if the request later fails (as before on any 4xx). SQLite keeps
   the window in the snapshot, in the same unit.
   Measured in a same-session A/B (below) it did not raise the single-user D4 ceiling (66-67 req/s
   without it, ~62 req/s with it: the extra commit, now with a synced binary log, costs more than the
   shorter row lock saves). Reverted: the window row stays in the unit as in ADR 0009. Redis was not
   tried either: the bound it would remove is not the measured one.

## Consequences
- + An event list is one query for the events plus no bookings query (measured below).
- − One more write per booking unit (the recount `UPDATE` on the event row it already holds).
- − Counts are a derived copy: any future code that writes `aforo_bookings` outside a unit must
  recount (the only such path is the migration backfill).
- Tests: `requires-docker` Pest group, a race of 6 processes booking and cancelling one event (counts
  equal the bookings, never above capacity) and a list unit with no bookings query. Without the
  recount both fail.

## Measured
Same-session A/B on 2026-12-22 03:50-04:04 (one lock hold, RAM 50-52 %, images alternated, two
rounds; before = rebuilt from fd42647, draft = both changes; details in docs/docker-phase.md, "Waves 2b
and 3"):

| | Before (ADR 0009) | Draft (1 + 2) |
|---|---|---|
| MySQL selects per event-list request (probe, 20 lists) | 27.6 | 7.25 |
| List bench 50/s: p99 (dropped iterations) | 3.44 s (87); 2.67 s (66) | 87 ms (0); 78 ms (0) |
| List bench 25/s: p99 | 102 ms; 89 ms | 68 ms; 67 ms |
| D4 single user, 100/s offered: achieved | 66.1; 66.9 req/s | 61.8; 60.8 req/s |
| D4 single user, 50/s: p99 | 61; 65 ms | 73; 65 ms |

Decision 1 helps lists by a large margin; decision 2 does not raise the D4 ceiling and costs a few
ms, so it was reverted. Final image (decision 1 only): 7.45 selects per list, D4 65.2 req/s at 100/s
offered, k6 race 50/25/225 exact (p95 4.99 s), full conformance on MySQL in docs/docker-phase.md.

## Revisit when
- Writes to bookings come from outside the PHP units (then a trigger or a periodic recount).
- One user's request rate matters more than ~60 req/s, or limits must be shared across deployments
  (then Redis for limiter windows, measured first).
