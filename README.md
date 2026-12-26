# Aforo API · Laravel

[Español](README.es.md)

> **The contract is not public yet.** It lives with its conformance suite in `r1-aforo-spec`, a private
> repository for now: links to it return 404, and the commands that download it (`make setup`, the conformance
> profiles) only work for its owner. The results below come from local runs, with their evidence in this repository.

![conformance](https://img.shields.io/badge/aforo%20conformance%20fast-273%2F273-brightgreen)
![php](https://img.shields.io/badge/php-8.4-777bb4)
![laravel](https://img.shields.io/badge/laravel-13.44-ff2d20)
![license](https://img.shields.io/badge/license-MIT-blue)

A booking API for events with limited seats (talks, workshops, rooms) that never sells a seat it
does not have. It implements the shared [Aforo contract 2.0.0](https://github.com/Trysac/r1-aforo-spec)
(OpenAPI 3.1, 45 operations) on Laravel 13 and is graded by the family's black-box conformance
suite. This twin keeps Laravel at the edge: the booking rules live in a framework-free core that
Pest arch tests guard, and one front controller routes every request from the OpenAPI document.

## Results

| Check | Result | Evidence |
|---|---|---|
| Conformance, fast profile (acceptance, security, webhooks, race) | **273/273** | `devlog/ci.jsonl` |
| Conformance, full profile (acceptance, security, webhooks, race with 300 clients on 50 seats, Schemathesis with 500 examples per operation, Newman) | **379/379** | [`evidence/2026-11-30/conformance-L07.json`](evidence/2026-11-30/conformance-L07.json) |
| Pest: unit, feature and arch suites | 107 / 107 | `make test` |
| Larastan level 8 · Pint · Composer audit · gitleaks | 0 errors · clean · 0 advisories · 0 leaks | `make ci` |
| Line coverage (Pest, pcov) | 56.7 % lines · 96.6 % `app/Domain` (gate 46 % / 90 %), 2026-12-22 on Linux | `make ci` |

## Start in 3 commands

PHP 8.4 and Composer per user (WinGet on Windows), Python 3 and `uv` for the suite. No Docker.

```bash
make setup           # composer install, pin r1-aforo-spec, enable the pre-push hook
make up              # API in test mode on 127.0.0.1:20780 (SQLite)
make e2e             # full conformance profile
```

Webhooks are sent by a second process: `php artisan aforo:work` (or `--once` for one step).
Without `make`: `python scripts/run_ci.py ci | e2e | eval | load`.

| Port (127.0.0.1) | Use |
|---|---|
| 20780 | API in test mode (`make up`, conformance target) |
| 20781 | non-test probe instance |

## Architecture

```mermaid
flowchart LR
  c[client] --> f[FrontController]
  f --> k[ApiKernel: size limit, OpenAPI router, IP limits, auth, user limits]
  k --> a[App\Application\Aforo: 45 use cases over ports]
  a --> d[App\Domain: booking policy, ETag, cursor, CSV, iCal, JSON Patch]
  k --> s[(SQLite: one state row, BEGIN IMMEDIATE)]
  w[aforo:work] --> s
  w --> h[webhook receivers: HMAC, backoff, no redirects]
```

- `app/Domain` is pure PHP with strict types; `app/Application` depends only on ports
  (`Clock`, `IdGenerator`, `TokenIssuer`, `PasswordHasher`, `UrlPolicy`, ...). Pest arch tests fail
  the build if `app/Domain` uses Illuminate, Laravel or Firebase, or if `app/Application` uses the HTTP layer,
  `app/Infrastructure`, `Illuminate\Http` or facades.
- In local-lite, every request and every outbox step is one `BEGIN IMMEDIATE` transaction over one serialized
  state row, so read-decide-write is linearizable and the 300-client race holds by construction
  ([ADR 0006](docs/adr/0006-snapshot-state-and-outbox-worker.md)). The Docker profile runs on
  MySQL 8.4 with one table per collection and a lock on the event row ([ADR 0009](docs/adr/0009-relational-mysql-store.md));
  the full conformance profile passed there too, 379/379 on 2026-12-22 ([`evidence/`](evidence/2026-12-22/conformance-L07.json)).
- Errors are RFC 9457 problem details in English or Spanish (`Accept-Language`); every response
  carries `X-Request-Id`, `traceparent` and `X-Content-Type-Options: nosniff`.

## Configuration

| Variable | Default | Meaning |
|---|---|---|
| `AFORO_TEST_MODE` | `false` | `true` or `1` enables `/__test__/*`, the fixed clock and loopback webhooks |
| `AFORO_DB_PATH` | `storage/aforo/aforo.db` | SQLite file; `:memory:` keeps state in the process |
| `AFORO_CLOCK_FIXED` | unset | business time (RFC 3339), honoured only in test mode |
| `AFORO_JWT_PRIVATE_KEY_FILE` | unset | ES256 PEM (`php artisan aforo:keygen`); required outside test mode |
| `AFORO_WEBHOOK_SECRET_KEY` | unset | key that encrypts webhook secrets at rest; required outside test mode |
| `AFORO_TRUSTED_PROXIES` | empty | comma-separated proxies whose `X-Forwarded-For` is trusted |

## Decisions

[ADR 0001](docs/adr/0001-pessimistic-lock-read-committed.md) lock strategy ·
[0002](docs/adr/0002-active-key-unique-index.md) active-key index ·
[0003](docs/adr/0003-php-server-local-lite.md) local-lite server ·
[0004](docs/adr/0004-toolchain-without-docker.md) toolchain without Docker ·
[0005](docs/adr/0005-laravel-13.md) Laravel 13 ·
[0006](docs/adr/0006-snapshot-state-and-outbox-worker.md) snapshot state and outbox worker ·
[0007](docs/adr/0007-loopback-server-instead-of-php-s.md) loopback server.

## License

MIT, see [LICENSE](LICENSE).

## How to verify

Prerequisites: PHP 8.3+ with composer, Python 3.12, uv, Node 24 and `make` (on Windows, Git Bash).

```bash
make setup   # composer install, clone r1-aforo-spec at the pinned tag into .aforo-spec, install its suite and the pre-push hook
make ci      # Pest, PHPStan, fast conformance, composer audit
```

Expected: `make ci` ends with `conclusion: success`; the conformance profile reports 273 passed, 0 failed. Note: on Windows the Hurl layer passes about 65 file paths to `hurl`; on a long checkout path `hurl.cmd` hits the 8191-character `cmd.exe` limit. Put `hurl.exe` (from `.aforo-spec/node_modules/@orangeopensource/hurl/dist`) on `PATH` and move the `.cmd` shims aside.
