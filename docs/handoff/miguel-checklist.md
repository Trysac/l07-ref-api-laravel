# Miguel checklist — L07 Aforo API Laravel

Only items that need Miguel. Everything else is done or tracked as a follow-up in `odd/tasks/l07-aforo-api.md`.

| # | Decision or action | Why | Ref |
|---|---|---|---|
| 1 | Authorize the Docker phase (MySQL 8.4, image, ZAP, Octane vs FPM bench) | Protocol §3.0: no Docker without approval | `odd/tasks/docker-phase.md` D1–D7 |
| 2 | Decide when the repository goes public | Repos stay private until Miguel says | T10 |

Done by agents in v1.0.1: ADRs 0001–0007 accepted (T9), pcov installed per user and coverage measured (T11).

## How to check the work

```powershell
make ci
```

```powershell
make e2e
```
