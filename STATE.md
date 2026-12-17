# Aforo API Laravel — state

Last update: 2026-12-17 (guzzle 8.8.1 for GHSA-jxpx-53gf-mvvw, make ci green again; docker phase D1-D7 in progress on the laptop; repo is PUBLIC)
Phase: closed — v1.0.2 (phases 1-4 done; code closed 2026-12-16; docker phase waits on Miguel)

## Estado: CERRADO EN CÓDIGO (2026-12-16)

Código completo y verificado en local (make ci verde: 372 pruebas, conformidad rápida 273/273, composer audit, osv-scanner y gitleaks limpios). Lo que sigue solo lo puede hacer Miguel.

## Falta (Miguel)

- [ ] CI en Linux — ejecutar `make setup && make ci` en una máquina Linux — no hay WSL Ubuntu en el PC principal y no se usa Actions
- [ ] Fase Docker D1-D7 (MySQL 8.4, imagen, ZAP, bench Octane vs FPM, carrera MySQL, estado acotado) — `odd/tasks/docker-phase.md` — requiere la autorización de Docker de Miguel
- [ ] Revisión independiente pendiente — la lanza la sesión padre; este repo no incluye `docs/review/independent-review-*.md` — la revisión debe venir de un revisor distinto
- [ ] Preparación de publicación: licencia (MIT o Apache-2.0), reescribir historial o publicar sin historial — ver odd/tasks/public-prep.md P4-P6 — la visibilidad y la licencia son decisión de Miguel (el repo ya es PUBLIC; no se cambió)
- [ ] Cobertura Pest 46.4 % (objetivo 85 %) y Larastan nivel max (T12, T13) — seguimiento opcional — decisión de alcance de Miguel

## Blocked
none

## 2026-12-17
- composer-audit was red (guzzlehttp/guzzle 8.8.0, GHSA-jxpx-53gf-mvvw, high): updated to 8.8.1 (+ guzzlehttp/psr7 3.7.0); audit clean, make ci green (devlog E003).

## Next step
- Docker phase: odd/tasks/docker-phase.md D1-D7 (listed under Falta); bring up only what is in use and `docker compose down` after.
- Follow-ups any agent can take: T12 (Larastan level max), T13 (Pest coverage 46.4 % → 85 %).
- Docker phase (D1-D7) once Miguel authorizes it.
- Evidence: coverage 46.4 % lines, 96.6 % app/Domain with pcov 1.0.12 (`evidence/2026-11-30/coverage-L07.md`);
  ADRs 0001-0007 accepted (agent review, v1.0.1); e2e full 379/379 (`evidence/2026-11-30/conformance-L07.json`).
- CI log: runs go to git-ignored `devlog/ci.pending.jsonl`, consolidated into `devlog/ci.jsonl` by the pre-commit hook.

## Blocks
| Block | Content | Status | Verify |
|---|---|---|---|
| B1 | Full Aforo contract 2.0.0 in Laravel 13 on SQLite (local-lite), green on the conformance suite | done (v1.0.1) | `python scripts/run_ci.py ci && python scripts/run_ci.py e2e` |
| DP | Docker phase (MySQL 8.4, image, ZAP, Octane vs FPM bench, MySQL race, bounded state) | needs-miguel | `odd/tasks/docker-phase.md` |
