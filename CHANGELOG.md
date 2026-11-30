# Changelog

All notable changes to this project are documented here. The format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/) and the project uses [Semantic Versioning](https://semver.org/).

## [1.0.1] — 2026-11-30

### Fixed

- The pre-push run no longer leaves `devlog/ci.jsonl` modified: `scripts/run_ci.py` logs to the git-ignored
  `devlog/ci.pending.jsonl` and the new `.githooks/pre-commit` hook (`scripts/devlog_ci.py consolidate --stage`)
  moves those lines into `devlog/ci.jsonl` with the next commit. `scripts/prepush.py` reads both files.

### Added

- Measured line coverage: pcov 1.0.12 loaded per run with `-d extension=` (no global `php.ini` change).
  Pest covers 46.4 % of lines, 96.6 % of `app/Domain` (`evidence/2026-11-30/coverage-L07.md`).
- `make ci` step `scripts-unittest` (`tests/python`, 18 tests) for the CI scripts.

### Changed

- Coverage gate (SPEC §10): lines ≥ 46 % (measured floor, target 85 % is follow-up T13), `app/Domain` ≥ 90 %.
- ADRs 0001–0007 accepted after agent review, each with a dated Review section.

## [1.0.0] — 2026-11-30

### Added

- All 45 operations of the Aforo contract `r1-aforo-spec` 2.0.0 (OpenAPI 3.1) on Laravel 13.44 and PHP 8.4:
  auth (register, login, refresh rotation with reuse detection, logout), organizations, invitations and
  members, venues, events, bookings with waitlist and check-in, CSV export, iCal feeds, webhooks, audit log,
  idempotency keys, `If-Match` / `ETag`, cursor pagination, operational endpoints and the `__test__` hooks.
- Hexagonal layout: `App\Domain` (pure rules), `App\Application` (use cases over ports),
  `App\Infrastructure` (adapters), `App\Http` (one front controller routed from the OpenAPI document).
  Layer rules enforced by Pest arch tests.
- Persistence: one serialized state row in SQLite, every request inside `BEGIN IMMEDIATE` (ADR 0006).
- Webhook outbox worker `php artisan aforo:work`: HMAC-SHA256 signatures, backoff 1–32 min over 7 attempts,
  head-of-line order per subscription and resource, DNS re-check and no redirects outside test mode.
- Rate limits (user, login, register, refresh, invite) with `RateLimit-Policy`, `RateLimit` and `Retry-After`.
- ES256 access tokens with JWKS; `php artisan aforo:keygen`; Argon2id password hashing.
- Local CI runner (`make ci`): Composer validate, Pint, Larastan level 8, Pest, conformance fast profile,
  Composer audit, gitleaks. Pre-push gate in `.githooks/`.
- Loopback server `php artisan aforo:serve` (ADR 0007): every method reaches the kernel, so unknown
  methods such as `QUERY` get the contract's 405 instead of `php -S`'s 501.
- ADRs 0001–0007, SPEC, README in English and Spanish, reviews in `docs/reviews/README.md`.

### Security

- Snapshot `unserialize()` restricted to an allowlist of state classes.
- Webhook targets: checked addresses pinned with `CURLOPT_RESOLVE` (no DNS rebinding), NAT64 and
  IPv4 documentation and 6to4 relay ranges denied, receiver responses streamed and discarded.
- The webhook secret-box key is derived from `AFORO_WEBHOOK_SECRET_KEY` and never stored in the snapshot.
- `aforo:work` returns deliveries a crashed worker left in flight to the queue at start.
- `/__test__` gated on the exact path as well as its sub-paths.

### Known gaps

- Coverage is unmeasured: the per-user PHP has no pcov or Xdebug (needs-miguel T11).
- Larastan runs at level 8, not max (follow-up T12).
- MySQL 8.4, the container image, ZAP, the Octane vs FPM bench, the MySQL race profile and bounded state
  (TTL expiry) wait for the Docker phase (needs-miguel, D1–D7).

[1.0.0]: https://github.com/Trysac/l07-ref-api-laravel/releases/tag/v1.0.0
