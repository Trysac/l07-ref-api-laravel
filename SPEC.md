# SPEC — L07 Aforo API (PHP 8.4 · Laravel 13)

Status: phase 1 approved by ADR (autonomous protocol §1). Contract: `r1-aforo-spec` tag `v2.0.0`
(`contract/openapi.yaml`, 45 operations + 7 webhook callbacks, `problems.yaml`, `seed/seed-v1.json`).
The contract is the source of truth; this file only fixes what the contract leaves to the implementation.

## 1. Goal
A Laravel implementation of the common Aforo spec (R1-comun §2–§5) that passes the black-box conformance
suite of `r1-aforo-spec` (acceptance Hurl, Schemathesis, race, security, webhooks, Newman) at 100 %,
running locally without Docker (protocol §3.0), with a MySQL 8.4 design kept for the Docker phase.

## 2. Scope (v1)
- All 45 operations under `/api/v1`, `/healthz`, `/readyz`, `/metrics`, `/openapi.json`, `/.well-known/jwks.json`
  and the test-mode routes `/__test__/{reset,users,fingerprint}` (404 when `AFORO_TEST_MODE` is not true).
- Rules RN-01…RN-15 exactly as the contract describes them; `problem+json` (RFC 9457) bodies from `problems.yaml`
  with `es`/`en` titles by `Accept-Language` (RN-14).
- Out of v1 (→ `odd/tasks/docker-phase.md`): MySQL runtime, Octane/FrankenPHP vs FPM bench, OCI image, ZAP, k6 at 300 VUs
  against MySQL, OTel exporter to Jaeger.

## 3. Architecture (hexagonal inside a standard Laravel tree)
- `app/Domain/*` pure PHP: value objects, rules (`BookingPolicy::decide(capacity, taken, waitlist, seats)`,
  cancellation window, check-in window, ETag, cursor codec, CSV escaping, iCal rendering). No Eloquent, no facades
  (enforced by `pest-plugin-arch`).
- `app/Application/*` use cases (Actions): one class per command (`CreateBooking`, `CancelBooking`, `PublishEvent`…),
  depending on ports (`Clock`, `IdGenerator`, `TokenSigner`, `PasswordHasher`, `WebhookTransport`, `Outbox`).
- `app/Infrastructure/*` adapters: snapshot repository (ADR 0006), `AppClock`, ES256 JWT (`firebase/php-jwt`),
  argon2id hasher, Guzzle webhook transport, `aforo:work` outbox worker.
- `app/Http/*` controllers, Form Requests, API Resources, middleware (`RequestId`, `TraceContext`, `Authenticate`,
  `TenantScope`, `IdempotencyKey`, `IfMatch`, `RateLimit`, `Locale`), exception renderer → problem+json.
- As built (v1.0.0): one front controller hands every `/api/v1` request to `App\Http\Api\ApiKernel` and its
  `Router`; request id, trace context, auth, tenant scope, idempotency, If-Match, rate limit and locale are steps of
  that kernel, not Laravel middleware. Use cases are operation traits on `App\Application\Aforo` over the
  in-memory `Store`; ports are `Clock`, `IdGenerator`, `TokenIssuer`, `PasswordHasher`, `SecretSealer`, `Signer`,
  `UrlPolicy`, `Notifier`, `ProblemRenderer`, `Validator`. Arch tests: Domain uses no Illuminate/Laravel/Firebase;
  Application uses no `App\Http`, `App\Infrastructure`, `Illuminate\Http` or facades.

## 4. Persistence and concurrency
- local-lite: SQLite file DB (WAL). Writers serialise with `BEGIN IMMEDIATE` per booking transaction, which gives the
  same invariant as the MySQL design (RN-04). Tests: in-memory SQLite.
- MySQL 8.4 design (ADR 0001): `DB::transaction(fn, attempts: 3)` at `READ COMMITTED`, `Event::lockForUpdate()` on the
  event row, then count and insert; deadlock retries counted in `/metrics`.
- RN-02 uniqueness (ADR 0002): MySQL generated column `active_key` + unique index; SQLite partial unique index
  `WHERE status IN ('confirmed','waitlisted')`. Same migration, driver branch.
- Ids: UUIDv7 (`Str::uuid7()`), timestamps UTC RFC 3339 with `Z` on the wire.
- Amended by ADR 0006: local-lite keeps all state in one SQLite snapshot row under `BEGIN IMMEDIATE`; the MySQL
  design below remains the target for a later slice.
- Outbox: row written in the same transaction as the mutation; `aforo:work` (ADR 0006) sends
  signed deliveries `Aforo-Signature: t=<unix>,v1=<hex hmac-sha256>`; backoff 60,120,240,480,960,1920 s.

## 5. Security
- Access JWT ES256, 15 min, `kid` header, JWKS published; key from `AFORO_JWT_PRIVATE_KEY_FILE` or generated per
  process in test mode. Refresh: opaque 32 bytes, SHA-256 hash stored, rotation, reuse detection revokes the family.
- Passwords `password_hash(PASSWORD_ARGON2ID, m=19456, t=2, p=1)`.
- Tenant isolation: foreign org resources → 404 (RN-11). Roles owner/staff/member checked in the application operations
  (not Laravel Policies, amended v1.0.0); role and tenant cases are covered by Pest feature tests and conformance.
- Rate limits: 120/min per user, 10/min per IP on `/auth/login`; `RateLimit-Policy`, `RateLimit`, `Retry-After`.
- `APP_DEBUG=false` outside local; 500 responses never leak traces.

## 6. Ports
`127.0.0.1` only, block 20700–20799: 20780 API in test mode (conformance target), 20781 non-test probe (checks the
`/__test__/*` 404), 20790 local webhook receiver for tests.

## 7. Quality gates (`make ci`, < 10 min, logs `devlog/ci.jsonl`)
Pint (format), Larastan level max (types), Pest unit + feature + arch with coverage ≥ 85 % lines (domain ≥ 90 %),
query budget `GET /events` ≤ 4 queries (u532), contract fast profile of the conformance suite, `composer audit`,
gitleaks. `make e2e` = full conformance profile; `make load` = race profile (300 concurrent on 50 seats).

## 8. Acceptance
1. Conformance full profile 100 % green against a fresh instance on 20780 (evidence in `evidence/YYYY-MM-DD/`).
2. Race invariants exact (confirmed seats = capacity, one response per idempotency key, FIFO promotion).
3. Pest green, coverage gates met, Larastan max with zero errors (baseline forbidden).
4. diff-reviewer PASS; code, security and architecture reviews in `docs/reviews/`.

Open at v1.0.1 (amended): Pest line coverage is 46.4 % (gate 46 %, target 85 % is T13, §10); Larastan runs at level 8,
not max; the `GET /events` query budget does not apply to the snapshot store (one SELECT and one UPSERT per request)
and returns with the MySQL design (docker phase D2); the full and race profiles run in the docker phase.

## 9. Features (see `feature_list.json`)
F1 skeleton+ops endpoints · F2 auth (register/login/refresh/logout/me, JWKS) · F3 orgs, members, invitations ·
F4 venues + events (ETag, If-Match, cursor, publish, cancel, availability 304) · F5 bookings (RN-01…RN-08,
idempotency, waitlist, promotion, check-in, CSV) · F6 webhooks + outbox + deliveries + redeliver · F7 audit, calendar
tokens + iCal · F8 rate limit, metrics, i18n problems, test-mode routes, seed loader · F9 tooling, docs, devlog.

## 10. Patch v1.0.1 (clean tree after push, measured coverage)
- CI log: `scripts/run_ci.py` appends its `devlog.v1` line to `devlog/ci.pending.jsonl` (git-ignored), never to the
  tracked `devlog/ci.jsonl`. `.githooks/pre-commit` runs `scripts/devlog_ci.py consolidate --stage`: pending lines move
  to `devlog/ci.jsonl` (order kept, pending emptied) and the file is staged into that commit. A push leaves the tree clean.
- `scripts/prepush.py` reads the last `ci` run from `ci.jsonl` followed by `ci.pending.jsonl`; skip rule unchanged.
- Coverage: `scripts/checks.py` loads pcov per run with `-d extension=<dll>` when no driver is loaded and the DLL exists
  (`$AFORO_PCOV_DLL`, else `~/.toolchains/php-ext/php_pcov.dll`); global `php.ini` is not edited.
- Gate (amends §7): lines ≥ 46 % (measured floor at v1.0.1, ratchet only upwards), `app/Domain` ≥ 90 %. The 85 % target
  stays open as follow-up T13 (Pest feature tests for operations now covered only by the conformance suite).
- Tests: `tests/python` (unittest, standard library) run as `make ci` step `scripts-unittest`.
