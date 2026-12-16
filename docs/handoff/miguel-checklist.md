# Miguel checklist — L07 Aforo API Laravel

## Estado: CERRADO EN CÓDIGO (2026-12-16)

Código completo y verificado en local (make ci verde: 372 pruebas, conformidad rápida 273/273, composer audit, osv-scanner y gitleaks limpios). Lo que sigue solo lo puede hacer Miguel.

## Falta (Miguel)

- [ ] CI en Linux — ejecutar `make setup && make ci` en una máquina Linux — no hay WSL Ubuntu en el PC principal y no se usa Actions
- [ ] Fase Docker D1-D7 (MySQL 8.4, imagen, ZAP, bench Octane vs FPM, carrera MySQL, estado acotado) — `odd/tasks/docker-phase.md` — requiere la autorización de Docker de Miguel
- [ ] Revisión independiente pendiente — la lanza la sesión padre; este repo no incluye `docs/review/independent-review-*.md` — la revisión debe venir de un revisor distinto
- [ ] Preparación de publicación: licencia (MIT o Apache-2.0), reescribir historial o publicar sin historial — ver odd/tasks/public-prep.md P4-P6 — la visibilidad y la licencia son decisión de Miguel (el repo ya es PUBLIC; no se cambió)
- [ ] Cobertura Pest 46.4 % (objetivo 85 %) y Larastan nivel max (T12, T13) — seguimiento opcional — decisión de alcance de Miguel

Only items that need Miguel. Everything else is done or tracked as a follow-up in `odd/tasks/l07-aforo-api.md`.

| # | Decision or action | Why | Ref |
|---|---|---|---|
| 1 | Authorize the Docker phase (MySQL 8.4, image, ZAP, Octane vs FPM bench) | Protocol §3.0: no Docker without approval | `odd/tasks/docker-phase.md` D1–D7 |
| 2 | Decide licence and history for publication (the repo is already PUBLIC; visibility unchanged) | Visibility and licence are Miguel's call | T10 |

Done by agents in v1.0.1: ADRs 0001–0007 accepted (T9), pcov installed per user and coverage measured (T11).

## How to check the work

```powershell
make ci
```

```powershell
make e2e
```
