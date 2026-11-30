"""Small CI checks. Usage: python scripts/checks.py pest

pest: runs Pest (unit, feature, arch) with JUnit and Clover output, then enforces the coverage
gates of SPEC §7: ≥ 85 % lines overall and ≥ 90 % for app/Domain. Coverage needs a driver
(pcov or xdebug). The per-user winget PHP ships neither (ADR 0004); until Miguel authorizes the pcov
DLL download (odd/tasks needs-miguel T11) the step prints `coverage: UNMEASURED` and does not gate.
Standard library only.
"""

from __future__ import annotations

import subprocess
import sys
import xml.etree.ElementTree as ET  # parses our own Clover report only
from pathlib import Path

ROOT = Path(__file__).resolve().parent.parent
sys.path.insert(0, str(ROOT / "scripts"))
from tools import env as tool_env, php  # noqa: E402

TOTAL_MIN, DOMAIN_MIN = 85.0, 90.0


def _coverage(clover: Path) -> tuple[float, float]:
    root = ET.parse(clover).getroot()
    total_cov = total_all = dom_cov = dom_all = 0
    for file in root.iter("file"):
        name = file.get("name", "").replace("\\", "/")
        lines = [ln for ln in file.iter("line") if ln.get("type") == "stmt"]
        covered = sum(1 for ln in lines if int(ln.get("count", 0)) > 0)
        total_cov += covered
        total_all += len(lines)
        if "/app/Domain/" in name:
            dom_cov += covered
            dom_all += len(lines)
    pct = lambda c, a: 100.0 * c / a if a else 100.0  # noqa: E731
    return pct(total_cov, total_all), pct(dom_cov, dom_all)


def _driver() -> str | None:
    out = subprocess.run([*php(), "-m"], cwd=ROOT, env=tool_env(), capture_output=True, text=True, check=False)
    mods = {m.strip().lower() for m in out.stdout.splitlines()}
    return next((d for d in ("pcov", "xdebug") if d in mods), None)


def pest() -> int:
    reports = ROOT / "reports"
    reports.mkdir(exist_ok=True)
    clover = reports / "clover.xml"
    clover.unlink(missing_ok=True)
    driver = _driver()
    argv = [*php(), "vendor/bin/pest", "--log-junit", str(reports / "pest.xml")]
    if driver:
        argv += ["--coverage-clover", str(clover)]
    code = subprocess.run(argv, cwd=ROOT, env=tool_env(), check=False).returncode
    if code != 0:
        return code
    if driver is None:
        print("coverage: UNMEASURED (no pcov/xdebug in the per-user PHP; needs-miguel T11)")
        return 0
    total, domain = _coverage(clover)
    print(f"coverage: lines {total:.1f} % (min {TOTAL_MIN}), app/Domain {domain:.1f} % (min {DOMAIN_MIN})")
    return 0 if total >= TOTAL_MIN and domain >= DOMAIN_MIN else 1


if __name__ == "__main__":
    if sys.argv[1:] != ["pest"]:
        print(__doc__, file=sys.stderr)
        sys.exit(2)
    sys.exit(pest())
