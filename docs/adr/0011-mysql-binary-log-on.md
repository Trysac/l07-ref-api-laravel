# ADR-0011: MySQL binary log on in the production compose; no per-field columns

- Status: Accepted (decision delegated by Miguel, 2026-12-22)
- Date: 2026-12-22
- Amends: ADR 0008 (E008: binary log off) and ADR 0009 ("Revisit when": per-field columns)
- Decided by: main session, wave 3 (Miguel delegated the technical decisions on 2026-12-22)

## Context
- ADR 0008 started MySQL with `--skip-log-bin` (E008): every request rewrote one ~1.2 MB snapshot row,
  so a binary log would have doubled the write volume for no consumer. ADR 0009 changed that: a unit
  now writes only the rows it changed.
- Without a binary log there is no point-in-time recovery (restore a dump, then replay to a moment)
  and no way to add a replica later.
- ADR 0009 kept entries as serialized PHP objects plus a few copied columns and listed "one column per
  field" as a follow-up for SQL reporting.

## Decision
1. **Binary log on** in `compose.yaml` (the production compose): MySQL 8.4 defaults (`log_bin` on,
   `binlog_format=ROW`, `sync_binlog=1`), with `--binlog-expire-logs-seconds=604800` so binlogs are
   purged after 7 days (the default 30 days would grow the data volume four times longer for a lab
   stack). The test overrides inherit it, so conformance and benches run on the production setting.
2. **No per-field columns** (YAGNI): there is no SQL reporting need and no second consumer of the
   tables; the copied columns already serve every query, unique key and TTL index the API needs.
   Revisit when a report or another service must read fields in SQL.

## Consequences
- + Point-in-time recovery and replication become possible without a schema change.
- − More writes per commit (binlog plus redo log, both synced): measured below on D4.
- − Binlog files on the data volume, bounded by the 7-day expiry.

## Measured
Same-session A/B, 2026-12-22 03:50-04:04, one hold of the conformance lock, Windows RAM 50-52 % used,
same API image (the ADR 0010 draft with both changes), MySQL with and without the binary log (`log_bin` checked in the container), D4 bench
(`bench/k6-read.js`, one owner token), two rounds:

| D4 Octane | Binlog off | Binlog on (this ADR) |
|---|---|---|
| 50 req/s: p50 / p95 / p99 | 37 / 46 / 57 ms; 37 / 44 / 52 ms | 42 / 55 / 73 ms; 42 / 53 / 65 ms |
| 100 req/s offered: achieved | 62.8 / 62.5 req/s | 61.8 / 60.8 req/s |

Cost: about 5 ms more per request at 50 req/s (one more synced write per commit) and ~2 % of the
single-user ceiling; no request failed. Full conformance on MySQL with the binary log on: 379/379
(docs/docker-phase.md, "Waves 2b and 3"). Decision kept.
