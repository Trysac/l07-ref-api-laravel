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
