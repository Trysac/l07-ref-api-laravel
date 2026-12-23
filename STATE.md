# Aforo API Laravel — state

Last update: 2026-12-22 (wave 2b: ADR 0010 seat counts + short limit transactions; wave 3: ADR 0011 binlog on, ADR 0012 vulnerability sweep; measured in docs/docker-phase.md; make ci green; repo is PUBLIC)
Phase: closed — v1.0.2 + docker phase (2026-12-17) + wave 2 P1 relational MySQL store (2026-12-21) + waves 2b/3 (2026-12-22)

## Estado: CERRADO EN CÓDIGO (2026-12-16)

Código completo y verificado en local (make ci verde: 372 pruebas, conformidad rápida 273/273, composer audit, osv-scanner y gitleaks limpios). Lo que sigue solo lo puede hacer Miguel.

## Falta (Miguel)

- [x] CI en Linux — `make setup && make ci` en verde el 2026-12-22 (Ubuntu 24.04 en WSL2, PHP 8.4.28 con pcov y argon2): 380 pruebas (107 Pest + 273 de conformidad), 0 fallos, 0 omitidas; las de `requires-docker` quedan fuera. Sobre ce7280b la puerta de cobertura fallaba (42,4 % de líneas, mínimo 46) porque el adaptador MySQL solo se ejecuta con Docker y en Windows el paso sale sin medir si falta pcov; con las pruebas nuevas de sedes, eventos y miembros queda en 56,7 % (app/Domain 96,6 %)
- [x] Fase Docker D1-D7 ejecutada el 2026-12-17 (docs/docker-phase.md). Pendiente:
  - [x] P1 diseño relacional de MySQL (ADR 0009, luz verde de Miguel, 2026-12-21): tabla por colección, bloqueo de la fila del evento, filas versionadas, índices TTL, READ COMMITTED y reintentos acotados. Antes/después en las mismas imágenes: carrera k6 p95 19,1 s → 5,0 s; techo ~24 → ~68-71 req/s (Octane) y ~60 req/s (FPM); p99 < 250 ms hasta 20 → 50 req/s; la capa contract completa (Schemathesis) termina por primera vez en MySQL (19,2 min) y da 379/379 (E012 y E013 corregidos en e38f948).
  - [ ] Compactar el disco de datos de Docker Desktop (no es disperso; el espacio liberado dentro de Docker no vuelve a Windows)
- [ ] Revisión independiente pendiente — la lanza la sesión padre; este repo no incluye `docs/review/independent-review-*.md` — la revisión debe venir de un revisor distinto
- [ ] Preparación de publicación: licencia (MIT o Apache-2.0), reescribir historial o publicar sin historial — ver odd/tasks/public-prep.md P4-P6 — la visibilidad y la licencia son decisión de Miguel (el repo ya es PUBLIC; no se cambió)
- [ ] Cobertura Pest 56.7 % (objetivo 85 %) y Larastan nivel max (T12, T13) — seguimiento opcional — decisión de alcance de Miguel

## Blocked
none

## 2026-12-22 (waves 2b and 3)
- ADR 0010: seat counts on `aforo_events` kept (selects per event list 27.6 → 7.25; list bench 50/s p99 2.7-3.4 s → 78-87 ms); rate-limit hits in a short transaction measured in a same-session A/B and reverted (D4 ceiling 66-67 → 61-62 req/s, no gain).
- ADR 0011: binary log on with 7-day expiry (D4 ceiling ~2 % lower, ~+5 ms at 50/s); per-field columns no (YAGNI).
- ADR 0012: vulnerability sweep, decisions delegated by Miguel. Before: mysql 2 Critical / 45 High, nginx 9 High, Jaeger 5 Critical / 101 High; code, lockfile and app images clean. After: 0 in every compose image and in `trivy fs` (MySQL without MySQL Shell and gosu, nginx with `apk upgrade`, both non-root; Jaeger out of compose). docs/security-notes.md.
- Final images: full conformance on MySQL 379/379 (contract 1,244 s, `evidence/2026-12-22/conformance-L07.json`), k6 race 50/25/225 exact (p95 4.99 s), D4 Octane 65.2 / FPM 58.7 req/s max, requires-docker 14/14.
- E015 (Docker API 500, empty batch), E016 (two Schemathesis 10 s timeouts on a draft image, not reproduced).

## 2026-12-21 (wave 2)
- P1 done: ADR 0009 relational MySQL store (commits 6d2ab18, e38f948). Measurements and the two defects the first full run found (E012 second logout 500, E013 long invitation keys) in docs/docker-phase.md "Wave 2".
- E014: league/commonmark advisory published tonight turned composer audit red; updated to 2.11.1.
- Unclean reboot at 16:46 (journal); Docker API 500 at 18:55 lost runs (E011); conformance-lock queue rule followed after 19:46 (journal).

## 2026-12-17
- composer-audit was red (guzzlehttp/guzzle 8.8.0, GHSA-jxpx-53gf-mvvw, high): updated to 8.8.1 (+ guzzlehttp/psr7 3.7.0); audit clean, make ci green (devlog E003).
- After the 16:55 Docker reset: requires-docker 8/8, hardened stack healthy, ZAP rescan 0 High / 0 Medium / 1 Low, Trivy still 0; full contract layer on MySQL capped at 28 min without a verdict (18,894 requests, 11.2 req/s, 0 5xx, E010).
- ADR 0008 independent review: approved with observations; 11 findings applied (missing-row guard, mirror drift rollback and prepare check, lock-wait 5 s, cap_drop, docs).
- Docker phase run (E004-E009): 13:34 disk-full incident (C: full while six agents built images; Docker data wiped with Miguel's approval); Alpine images with 0 High/Critical; MySQL store with `active_key`; requires-docker 6/6; fast conformance on MySQL 273/273; ZAP 0 High; bench ~21-22 req/s for both runtimes (row-lock bound); CORS default removed.

## Next step
- Follow-ups of ADR 0009, all decided on 2026-12-22: seat-count columns and short limit transactions done (ADR 0010); binary log on (ADR 0011); per-field columns no, YAGNI (ADR 0011, revisit when SQL reporting or a second consumer appears).
- Jaeger left compose (ADR 0012): add it back when a Jaeger release has no High findings.
- Follow-ups any agent can take: T12 (Larastan level max), T13 (Pest coverage 56.7 % → 85 %).
- Evidence: coverage 56.7 % lines on Linux on 2026-12-22; earlier 46.4 % lines, 96.6 % app/Domain with pcov 1.0.12 (`evidence/2026-11-30/coverage-L07.md`);
  ADRs 0001-0007 accepted (agent review, v1.0.1); e2e full 379/379 (`evidence/2026-11-30/conformance-L07.json`).
- CI log: runs go to git-ignored `devlog/ci.pending.jsonl`, consolidated into `devlog/ci.jsonl` by the pre-commit hook.

## Blocks
| Block | Content | Status | Verify |
|---|---|---|---|
| B1 | Full Aforo contract 2.0.0 in Laravel 13 on SQLite (local-lite), green on the conformance suite | done (v1.0.1) | `python scripts/run_ci.py ci && python scripts/run_ci.py e2e` |
| DP | Docker phase (MySQL 8.4, image, ZAP, Octane vs FPM bench, MySQL race, bounded state) + wave 2 relational store (ADR 0009) | done (D2 full contract finishes on MySQL since ADR 0009) | `docs/docker-phase.md` |
