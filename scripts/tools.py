"""Locate the per-user toolchains (protocol §5: nothing global, no committed user paths).

PHP comes from the per-user winget package (ADR 0004), Composer from the per-user phar.
Looks on PATH first, then $AFORO_<NAME>, then the per-user install folders.
"""

from __future__ import annotations

import os
import shutil
from pathlib import Path

EXE = ".exe" if os.name == "nt" else ""
HOME = Path.home()
WINGET = Path(os.environ.get("LOCALAPPDATA", HOME / "AppData" / "Local")) / "Microsoft" / "WinGet" / "Packages"


def find(name: str) -> str | None:
    override = os.environ.get(f"AFORO_{name.upper().replace('-', '_')}")
    if override:
        return override
    if name == "php":
        hits = sorted(WINGET.glob(f"PHP.PHP.NTS.8.4*/php{EXE}"))
        if hits:
            return str(hits[-1])
    if name == "composer":
        phar = HOME / ".local" / "share" / "composer-bin" / "composer.phar"
        if phar.exists():
            return str(phar)
    found = shutil.which(name)
    if found:
        return found
    candidates = sorted(WINGET.glob(f"*{name}*/{name}{EXE}"))
    return str(candidates[-1]) if candidates else None


def php() -> list[str]:
    exe = find("php")
    if exe is None:
        raise SystemExit("php not found (per-user winget package PHP.PHP.NTS.8.4, ADR 0004)")
    return [exe]


def composer() -> list[str]:
    phar = find("composer")
    if phar is None:
        raise SystemExit("composer not found (~/.local/share/composer-bin/composer.phar)")
    return [*php(), phar] if phar.endswith(".phar") else [phar]


def env() -> dict[str, str]:
    """Environment with the per-user PHP first on PATH."""
    out = dict(os.environ)
    exe = find("php")
    if exe:
        out["PATH"] = str(Path(exe).parent) + os.pathsep + out.get("PATH", "")
    out.setdefault("UV_PYTHON_INSTALL_DIR", str(HOME / ".toolchains" / "python"))
    return out
