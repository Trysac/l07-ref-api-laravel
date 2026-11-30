# ADR-0007: `aforo:serve` replaces `php -S` for local-lite

- Status: Aceptado (accepted) (amends ADR 0003)
- Date: 2026-11-30

## Context
- The contract answers unknown methods on a known path with 405 (`method-not-allowed`).
- The first full CI run failed 39 contract cases: `php -S` answers `QUERY` with its own 501 HTML
  page ("Request method not supported") before any PHP runs, so the API never sees the request.
- FrankenPHP, FPM and Docker stay unavailable on this PC (ADR 0003, 0004).

## Decision
- `php artisan aforo:serve --host=127.0.0.1 --port=<port>` runs `App\Http\Server\LoopbackServer`:
  a pure-PHP HTTP/1.1 loop on `stream_socket_server` that hands every request, any method, to the
  Laravel HTTP kernel.
- One connection at a time, `Connection: close` on every response, 10 s I/O timeout, 64 KiB head
  and 1 MiB body caps (the API's own body limit is lower), chunked request bodies decoded.
- `scripts/conformance.py` and `make up` use it; `aforo:work` still runs beside it.
- Laravel's `TrimStrings` and `ConvertEmptyStringsToNull` are removed so `?cursor=` stays an
  empty string and the contract's 400 is returned (10 further contract cases).

## Consequences
- Same throughput profile as `php -S` (one worker); the Octane vs FPM numbers still wait for the
  Docker phase (ADR 0003).
- Loopback only and for local-lite; it is not a production server (no TLS, no keep-alive).
- Revisit when Docker is authorised: production serving moves to FPM or Octane.

## Review
- Aceptado el 2026-11-30 por el revisor agente (Claude Code, revisión delegada por Miguel; v1.0.1).
- Checked: `LoopbackServer` caps head at 64 KiB and body at 1 MiB, 10 s I/O timeout, `Connection: close`, chunked bodies decoded; `TrimStrings` and `ConvertEmptyStringsToNull` removed in `bootstrap/app.php`.
