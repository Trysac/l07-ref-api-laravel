# Aforo API Laravel — state

Last update: 2026-12-17 (docker phase D1-D7 run on the laptop: docs/docker-phase.md, ADR 0008; make ci green; repo is PUBLIC)
Phase: closed — v1.0.2 + docker phase (2026-12-17; D2 contract-full limited by the snapshot design; D6 passes on the hardened rerun)

## Estado: CERRADO EN CÓDIGO (2026-12-16)

Código completo y verificado en local (make ci verde: 372 pruebas, conformidad rápida 273/273, composer audit, osv-scanner y gitleaks limpios). Lo que sigue solo lo puede hacer Miguel.

## Falta (Miguel)

- [ ] CI en Linux — ejecutar `make setup && make ci` en una máquina Linux — no hay WSL Ubuntu en el PC principal y no se usa Actions
- [x] Fase Docker D1-D7 ejecutada el 2026-12-17 (docs/docker-phase.md). Pendiente:
  - [ ] needs-miguel — propuesta P1 (docs/docker-phase.md): diseño relacional de MySQL (ADR 0001/0002: bloqueo de la fila del evento, lecturas reales de `aforo_bookings`, índices TTL). Hoy ~95 ms por petición bajo un solo bloqueo, techo 21-22 req/s, 57/300 timeouts en D6 (repetición con imágenes endurecidas: techo ~24 req/s, p99 < 250 ms hasta 20 req/s, carrera 0 timeouts y máx. 19,5 s). Decidir el diseño relacional de MySQL (ADR 0001/0002 tal como se escribió): con el snapshot de ADR 0006 todo pasa por un único bloqueo de fila, ~21 req/s máx.; la capa contract completa (Schemathesis) no termina en tiempo razonable y 57/300 clientes de la carrera k6 superan 60 s (E007)
  - [ ] Compactar el disco de datos de Docker Desktop (no es disperso; el espacio liberado dentro de Docker no vuelve a Windows)
- [ ] Revisión independiente pendiente — la lanza la sesión padre; este repo no incluye `docs/review/independent-review-*.md` — la revisión debe venir de un revisor distinto
- [ ] Preparación de publicación: licencia (MIT o Apache-2.0), reescribir historial o publicar sin historial — ver odd/tasks/public-prep.md P4-P6 — la visibilidad y la licencia son decisión de Miguel (el repo ya es PUBLIC; no se cambió)
- [ ] Cobertura Pest 46.4 % (objetivo 85 %) y Larastan nivel max (T12, T13) — seguimiento opcional — decisión de alcance de Miguel

## Blocked
none

## 2026-12-17
- composer-audit was red (guzzlehttp/guzzle 8.8.0, GHSA-jxpx-53gf-mvvw, high): updated to 8.8.1 (+ guzzlehttp/psr7 3.7.0); audit clean, make ci green (devlog E003).
- After the 16:55 Docker reset: requires-docker 8/8, hardened stack healthy, ZAP rescan 0 High / 0 Medium / 1 Low, Trivy still 0; full contract layer on MySQL capped at 28 min without a verdict (18,894 requests, 11.2 req/s, 0 5xx, E010).
- ADR 0008 independent review: approved with observations; 11 findings applied (missing-row guard, mirror drift rollback and prepare check, lock-wait 5 s, cap_drop, docs).
- Docker phase run (E004-E009): 13:34 disk-full incident (C: full while six agents built images; Docker data wiped with Miguel's approval); Alpine images with 0 High/Critical; MySQL store with `active_key`; requires-docker 6/6; fast conformance on MySQL 273/273; ZAP 0 High; bench ~21-22 req/s for both runtimes (row-lock bound); CORS default removed.

## Next step
- Docker phase follow-ups under Falta (relational MySQL design is Miguel's scope decision).
- Follow-ups any agent can take: T12 (Larastan level max), T13 (Pest coverage 46.4 % → 85 %).
- Evidence: coverage 46.4 % lines, 96.6 % app/Domain with pcov 1.0.12 (`evidence/2026-11-30/coverage-L07.md`);
  ADRs 0001-0007 accepted (agent review, v1.0.1); e2e full 379/379 (`evidence/2026-11-30/conformance-L07.json`).
- CI log: runs go to git-ignored `devlog/ci.pending.jsonl`, consolidated into `devlog/ci.jsonl` by the pre-commit hook.

## Blocks
| Block | Content | Status | Verify |
|---|---|---|---|
| B1 | Full Aforo contract 2.0.0 in Laravel 13 on SQLite (local-lite), green on the conformance suite | done (v1.0.1) | `python scripts/run_ci.py ci && python scripts/run_ci.py e2e` |
| DP | Docker phase (MySQL 8.4, image, ZAP, Octane vs FPM bench, MySQL race, bounded state) | done with limits (D2 full contract: needs-miguel; D6 passes on rerun) | `docs/docker-phase.md` |
