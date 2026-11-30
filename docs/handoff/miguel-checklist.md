# Miguel checklist — L07 Aforo API Laravel

Only items that need Miguel. Everything else is done or tracked as a follow-up in `odd/tasks/l07-aforo-api.md`.

| # | Decision or action | Why | Ref |
|---|---|---|---|
| 1 | Accept or change ADRs 0001–0006 (tagged revisable-por-miguel) | ADR 0006 replaces the Eloquent tables of 0001/0002 with one SQLite state row for local-lite | T9 |
| 2 | Approve downloading the pcov DLL for the per-user PHP 8.4 | Coverage is unmeasured without a driver | T11 |
| 3 | Authorize the Docker phase (MySQL 8.4, image, ZAP, Octane vs FPM bench) | Protocol §3.0: no Docker without approval | `odd/tasks/docker-phase.md` D1–D5 |
| 4 | Decide when the repository goes public | Repos stay private until Miguel says | T10 |

## How to check the work

```powershell
make ci
```

```powershell
make e2e
```
