# Aforo API Laravel — state

Last update: 2026-12-21 (wave 2: relational MySQL store, ADR 0009, measured before/after in docs/docker-phase.md; make ci green; repo is PUBLIC)
Phase: closed — v1.0.2 + docker phase (2026-12-17) + wave 2 P1 relational MySQL store (2026-12-21)

## Estado: CERRADO EN CÓDIGO (2026-12-16)

Código completo y verificado en local (make ci verde: 372 pruebas, conformidad rápida 273/273, composer audit, osv-scanner y gitleaks limpios). Lo que sigue solo lo puede hacer Miguel.

## Falta (Miguel)

- [ ] CI en Linux — ejecutar `make setup && make ci` en una máquina Linux — no hay WSL Ubuntu en el PC principal y no se usa Actions
- [x] Fase Docker D1-D7 ejecutada el 2026-12-17 (docs/docker-phase.md). Pendiente:
  - [x] P1 diseño relacional de MySQL (ADR 0009, luz verde de Miguel, 2026-12-21): tabla por colección, bloqueo de la fila del evento, filas versionadas, índices TTL, READ COMMITTED y reintentos acotados. Antes/después en las mismas imágenes: carrera k6 p95 19,1 s → 5,0 s; techo ~24 → ~68-71 req/s (Octane) y ~60 req/s (FPM); p99 < 250 ms hasta 20 → 50 req/s; la capa contract completa (Schemathesis) termina por primera vez en MySQL (19,2 min) y da 379/379 (E012 y E013 corregidos en e38f948).
  - [ ] Compactar el disco de datos de Docker Desktop (no es disperso; el espacio liberado dentro de Docker no vuelve a Windows)
- [ ] Revisión independiente pendiente — la lanza la sesión padre; este repo no incluye `docs/review/independent-review-*.md` — la revisión debe venir de un revisor distinto
- [ ] Preparación de publicación: licencia (MIT o Apache-2.0), reescribir historial o publicar sin historial — ver odd/tasks/public-prep.md P4-P6 — la visibilidad y la licencia son decisión de Miguel (el repo ya es PUBLIC; no se cambió)
- [ ] Cobertura Pest 46.4 % (objetivo 85 %) y Larastan nivel max (T12, T13) — seguimiento opcional — decisión de alcance de Miguel

## Blocked
none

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
- Larger follow-ups found while measuring ADR 0009 (not started; each needs a decision):
  - Rate-limit windows in their own short transaction (or Redis): the per-user window row is locked for the whole unit, so one user's requests serialize (~15 ms each); this is the remaining bound of the single-user D4 bench (~68-71 req/s).
  - `listEvents` and availability compute seat counts per event from bookings (N+1 small queries); a counter column on `aforo_events` would make lists one query.
  - Rows store serialized PHP objects (`body`) plus copied columns: SQL reporting or a second consumer needs real columns per field.
  - Binary log is off in compose (`--skip-log-bin`, lab only); a production MySQL needs it for point-in-time recovery and replicas.
- Follow-ups any agent can take: T12 (Larastan level max), T13 (Pest coverage 46.4 % → 85 %).
- Evidence: coverage 46.4 % lines, 96.6 % app/Domain with pcov 1.0.12 (`evidence/2026-11-30/coverage-L07.md`);
  ADRs 0001-0007 accepted (agent review, v1.0.1); e2e full 379/379 (`evidence/2026-11-30/conformance-L07.json`).
- CI log: runs go to git-ignored `devlog/ci.pending.jsonl`, consolidated into `devlog/ci.jsonl` by the pre-commit hook.

## Blocks
| Block | Content | Status | Verify |
|---|---|---|---|
| B1 | Full Aforo contract 2.0.0 in Laravel 13 on SQLite (local-lite), green on the conformance suite | done (v1.0.1) | `python scripts/run_ci.py ci && python scripts/run_ci.py e2e` |
| DP | Docker phase (MySQL 8.4, image, ZAP, Octane vs FPM bench, MySQL race, bounded state) + wave 2 relational store (ADR 0009) | done (D2 full contract finishes on MySQL since ADR 0009) | `docs/docker-phase.md` |
