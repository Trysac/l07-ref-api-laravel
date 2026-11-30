# ADR-0003: PHP built-in server for local-lite; Octane vs FPM measured in the docker phase

- Status: Aceptado (accepted); server amended by ADR 0007
- Date: 2026-11-30

## Context
- The sheet asks for numbers of Octane (FrankenPHP) versus PHP-FPM.
- FrankenPHP and PHP-FPM have no supported Windows build; Docker is not authorised (protocol §3.0).
- The conformance suite needs an HTTP server on 127.0.0.1 and a webhook dispatcher running beside it.

## Decision
- local-lite serves the API with `php artisan aforo:serve` on 127.0.0.1 (one worker; ADR 0007 replaced `php -S`) and runs the outbox
  dispatcher as a second process (`php artisan aforo:work`). `scripts/conformance.py` starts and stops both.
- Octane/FrankenPHP versus FPM + nginx is docker-phase D4 (`needs-miguel`).

## Alternatives
- RoadRunner Windows binary with Octane: rejected for v1; extra binary download and a second runtime to audit.
- Laravel `queue:work` for webhooks: kept out; a dedicated loop over the outbox table is simpler and testable.

## Consequences
- + Zero extra binaries; the same `php.exe` runs tests, server and worker.
- − One worker serialises requests; latency under the stampede is not representative of production.
- Revisit when: Docker is authorised (D4).

## Review
- Aceptado el 2026-11-30 por el revisor agente (Claude Code, revisión delegada por Miguel; v1.0.1).
- Checked: `scripts/conformance.py` starts `aforo:serve` and `aforo:work` per instance and stops both. Octane vs FPM stays docker phase D4.
