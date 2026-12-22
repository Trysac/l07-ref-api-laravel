# Security notes (closure 2026-12-16)

Scans run on the closure checkout (fresh clone of `main`), from the main PC.

| Tool | Scope | Result |
|---|---|---|
| gitleaks 8.30.1 | full git history (`gitleaks git`) | no leaks found |
| semgrep 1.180.0 `p/default` | whole tree | 4 findings, all accepted below |
| osv-scanner 2.6.0 | `composer.lock` | 2 advisories (`nesbot/carbon` 3.15.1), fixed |
| `composer audit` | `composer.lock` | 13 advisories (`laravel/framework`, `guzzlehttp/guzzle`, `nesbot/carbon`), fixed; clean after |
| Trivy (image, config) | not run | needs Docker and the image; listed under Falta (Miguel) |

## Fixed

- `composer update laravel/framework guzzlehttp/guzzle nesbot/carbon symfony/* --with-all-dependencies`;
  `composer.json` now requires `laravel/framework ^13.46` (advisories fixed in 13.45/13.46: X-Forwarded-Prefix
  URL injection, `distinct` validation DoS/bypass, `whereRelation` operator injection, redirect bypass).
  `make ci` re-run green afterwards (Pest, PHPStan, conformance 273/273, contract layer).

## Accepted findings

- `unserialize-use` in `app/Infrastructure/Persistence/SnapshotRepository.php`: the call passes
  `allowed_classes` with a fixed allow-list, and the data is the application's own SQLite snapshot,
  never user input.
- `use-defused-xml-parse` in `scripts/checks.py` and `scripts/run_ci.py`: parse the JUnit XML the same run
  has just written. Dev tooling, not shipped.
- `dynamic-urllib-use-detected` in `scripts/conformance.py`: the URL is the loopback address of the
  instance the script starts. Dev tooling, not shipped.

## Not covered

- Container image scan, ZAP, MySQL race, Linux CI: see `STATE.md`, "Falta (Miguel)".

## Wave 3 sweep (2026-12-22, ADR 0012)

Every vulnerability with a fix is fixed; the target was 0 Critical / 0 High and every finding listed.
Trivy `aquasec/trivy:0.77.0` (pinned digest), shared cache volume, one scan at a time.

| Scope | Before | After |
|---|---|---|
| `composer audit` (prod and dev, `composer.lock`) | no advisories | no advisories |
| Trivy `fs` (vuln, secret, misconfig) on the tracked files | 0 vulns, 0 secrets, 0 misconfigurations (on `composer.lock`, `Dockerfile`) | 0 / 0 / 0 (now also `deploy/mysql/Dockerfile`, `deploy/nginx/Dockerfile`; the first draft of those two had DS-0002 HIGH "root user" and DS-0026 LOW "no HEALTHCHECK", fixed before commit) |
| `l07-aforo` (Octane image, alpine 3.25.1) | 0 | 0 |
| `l07-aforo-fpm` (FPM image, alpine 3.25.1) | 0 | 0 |
| MySQL: `mysql:8.4.13` → `l07-aforo-mysql` (ADR 0012) | 2 Critical, 45 High, 40 Medium, 9 Low | **0** |
| nginx (bench): `nginx:1.30.9-alpine` → `l07-aforo-nginx` | 9 High, 7 Medium, 3 Low | **0** |
| Jaeger (profile `full`): `jaegertracing/jaeger:2.11.0` | 5 Critical, 101 High, 111 Medium, 74 Low, 1 Unknown | removed from compose (2.23.0, the newest, still 25 High) |
| No package manifest other than `composer.json` (no `package.json`) | — | — |

What was found and how it was fixed:
- `mysql:8.4.13`: OS packages (libxml2 CVE-2026-137067/-137068/-137072/-137073/-137075, glibc
  CVE-2026-146838, gnupg2) are fixed in the official `8.4.13.1` tag. Every other finding of the official
  image (also in `8.4.13.1`: 2 Critical, 37 High) is in **gosu** (Go 1.24.6 stdlib, e.g.
  CVE-2025-68121, golang.org/x/sys, moby/sys/user) or in **MySQL Shell**'s bundled Python (certifi
  CVE-2026-144304, cryptography, pyOpenSSL, urllib3, paramiko, pip). Neither runs in the server
  container: `deploy/mysql/Dockerfile` removes both and runs as `mysql`. Oracle's registry image
  (`container-registry.oracle.com/mysql/community-server:8.4`) was scanned as the alternative: 96 High.
- nginx: busybox/ssl_client CVE-2026-124747, CVE-2026-140044, CVE-2026-38754 (High) and the Medium/Low
  Alpine findings have published packages: `apk upgrade` in `deploy/nginx/Dockerfile`; it now also runs
  as `nginx` with a health check.
- Jaeger: dev-only trace viewer (D5, already measured). Its remaining Highs in 2.23.0 include Go modules
  (OpenTelemetry collector GHSA-vf52-ppm4-c35w, golang.org/x/net CVE-2026-78661/-97044) that no Jaeger
  release ships fixed, so it left compose; the API still exports OTLP to any collector set in
  `AFORO_OTLP_ENDPOINT`.

Unfixable Medium/Low left: **none** in the images the compose file runs.
