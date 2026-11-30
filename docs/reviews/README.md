# Independent reviews and their resolution

Three read-only reviewers (separate agent contexts, no access to the builder's reasoning) reviewed
branch `feat/http-api` on 2026-11-30 (protocol §5 and §9.5): code (diff-reviewer, after GREEN at
`e57551f`), security and architecture (after `cb98b91`), against the Aforo contract and `SPEC.md`.
None found a critical or high issue, and none found a correctness bug in the core: one
`BEGIN IMMEDIATE` snapshot transaction per request and per worker step, idempotency, refresh-token
reuse detection, tenant isolation. Each finding is fixed, moved to the docker phase, or justified.
After the fixes the full `make ci` ran again on a clean tree (conformance fast 273/273, Pest 99/99);
`devlog/ci.jsonl` carries the commit.

## Code (0 high, 5 medium)

| ID | Sev. | Finding | Resolution |
|---|---|---|---|
| C1 | medium | `unserialize()` of the snapshot had no `allowed_classes` (object injection by anyone who can write the DB file) | **Fixed** (`b8e7984`). Explicit allowlist of the state, store and model classes; anything else decodes inert. |
| C2 | medium | The webhook URL policy resolved DNS once and Guzzle resolved again at connect (DNS rebinding) | **Fixed** (`b8e7984`). `pin()` returns the checked addresses and the worker connects to them with `CURLOPT_RESOLVE`. |
| C3 | medium | NAT64 (`64:ff9b::/96`) addresses embedding a private IPv4 were not checked | **Fixed** (`b8e7984`). The embedded IPv4 goes through the same check as IPv4-mapped addresses. |
| C4 | medium | `/__test__` without a trailing slash escaped the test-mode gate | **Fixed** (`b8e7984`). The router matches `/__test__` exactly as well as its sub-paths. |
| C5 | medium | Backoff and head-of-line handling in the worker not verified in depth | **Justified.** The conformance webhooks layer (backoff, ordering per resource, redeliver) passes in every CI run. |

## Security (0 high, 11 medium or low)

| ID | Sev. | Finding | Resolution |
|---|---|---|---|
| S1 | medium | The webhook secret-box key was stored in the same snapshot as the sealed secrets | **Fixed** (`ea0d049`). With `AFORO_WEBHOOK_SECRET_KEY` set (required outside test mode), the key is derived from it and never stored; older snapshots are blanked on the next transaction. |
| S2 | medium | The calendar feed token travels in the query string | **Justified.** It is the contract's design (calendar clients cannot send headers); tokens are revocable, hashed at rest, and scoped to one feed. |
| S3 | medium | The worker read receiver response bodies without a bound | **Fixed** (`ea0d049`). Responses are streamed and closed after the status line. |
| S4 | low | One-worker loopback server: a slow client holds the only worker (10 s I/O timeout) | **Justified.** `aforo:serve` binds 127.0.0.1 for local-lite only (ADR 0007); production serving is docker-phase D4. |
| S5 | low | Test mode relaxes the SSRF policy (http, loopback, private hosts) | **Justified.** Needed by the conformance receiver on 127.0.0.1:20790; test mode is off unless `AFORO_TEST_MODE` is true, and the 20781 probe checks it. |
| S6 | low | Rate-limiter windows are never evicted | **Moved** to docker-phase D7 (bounded state with TTL indexes). |
| S7 | low | IPv4 documentation ranges were allowed as webhook targets | **Fixed** (`ea0d049`, `91a6c9c`). 192.0.2.0/24, 198.51.100.0/24, 203.0.113.0/24 and 192.88.99.0/24 are denied. Port restriction is not added: the contract accepts any `https` URL. |
| S8 | low | A crashed worker left deliveries `inFlight` forever | **Fixed** (`ea0d049`). `aforo:work` calls `recover()` at start (one worker, ADR 0006). |
| S9 | low | Login is limited per IP only, not per account | **Justified.** The contract fixes 10/min per IP; a per-account limit would let anyone lock a known user out. |
| S10 | low | An access token stays valid until expiry after logout | **Justified.** Spec §5 design: 15-minute stateless ES256 tokens; logout revokes the refresh family. |
| S11 | low | gitleaks allowlists the whole seed file | **Justified.** The shipped seed holds synthetic webhook secrets and the documented demo password; the allowlist is that one path, as in L08. |

## Architecture and spec (0 high, 13 medium or low)

| ID | Sev. | Finding | Resolution |
|---|---|---|---|
| A1 | medium | No crash recovery for in-flight deliveries | **Fixed** with S8. A lease is not added: one worker, 10 s send timeout. |
| A2 | medium | Docs (STATE, CHANGELOG, `feature_list.json`, README counts) behind the code | **Fixed** in the close commits. |
| A3 | medium | Snapshot grows without bound (idempotency records, refresh tokens, limiter windows, audit) | **Moved** to docker-phase D7; local-lite is a single-user demo runtime. |
| A4 | medium | SPEC §3/§5 named middleware, Policies and ports that were not built | **Documented** (`200bed1`). SPEC describes `ApiKernel`, `Router`, the operation traits and the real ports. |
| A5 | medium | SPEC §7/§8 gates not met and not listed (coverage, Larastan max, query budget) | **Documented** (`200bed1`). Coverage unmeasured (needs-miguel T11), Larastan level 8, query budget returns with MySQL (D2). |
| A6 | low | ADR 0001/0002/0003 bodies contradicted ADR 0006/0007 | **Documented** (`200bed1`). Status lines and amendment notes; ADR 0003 names `aforo:serve`. |
| A7 | low | Box key stored with the data it protects | **Fixed** with S1. |
| A8 | low | 192.88.99.0/24 missing from the deny list | **Fixed** (`91a6c9c`). |
| A9 | low | `expiresIn` hard-coded 900 next to the issuer's TTL | **Fixed** (`91a6c9c`). `TokenIssuer::TTL` on the port, used by both. |
| A10 | low | README overstated what the arch tests enforce | **Fixed** (`200bed1`). The README states the exact rules. |
| A11 | low | `/__test__` gate on exact path | **Fixed** with C4. |
| A12 | low | MySQL race profile not tracked | **Moved** to docker-phase D6. |
| A13 | low | Pest count in docs | **Fixed.** Verified 99 tests, 368 assertions. |
