"""Run the Aforo conformance suite (r1-aforo-spec) against this implementation.

Starts the API twice on loopback with `artisan aforo:serve` (ADR 0007): in test mode on 20780
(target) and without test mode on 20781 (`--non-test-target`, mandatory for the security verdict), waits for /readyz, runs
`aforo-conformance run` from the pinned checkout `.aforo-spec`, and stops both. Each instance also runs its outbox worker (`php artisan aforo:work`). JUnit reports
land in reports/conformance/, the summary in evidence/ (spec repo conventions). Reused from L08.

Usage: python scripts/conformance.py [--fast] [--only acceptance,race]
"""

from __future__ import annotations

import argparse
import json
import os
import secrets
import shutil
import socket
import subprocess
import sys
import time
import urllib.request
from contextlib import ExitStack, contextmanager
from collections.abc import Iterator
from pathlib import Path

ROOT = Path(__file__).resolve().parent.parent
sys.path.insert(0, str(ROOT / "scripts"))
from tools import env as tool_env, find, php  # noqa: E402

SPEC = Path(os.environ.get("AFORO_SPEC_DIR", ROOT / ".aforo-spec"))  # make spec (tag v2.0.0)
TARGET_PORT, NON_TEST_PORT = 20780, 20781
EXE = ".exe" if os.name == "nt" else ""


def _sha() -> str:
    out = subprocess.run(["git", "rev-parse", "--short", "HEAD"], cwd=ROOT, capture_output=True, text=True,
                         check=False)
    # Anything that changes the running app counts (review A1: the L02 copy looked at src/ only).
    dirty = subprocess.run(["git", "status", "--porcelain", "--", "app", "bootstrap", "config", "database", "routes", "public", "composer.json", "composer.lock"], cwd=ROOT,
                           capture_output=True, text=True, check=False).stdout.strip()
    sha = out.stdout.strip()
    if not sha:
        raise SystemExit("no git commit to attribute the evidence to")
    return sha + ("-dirty" if dirty else "")


PHP_FLAGS = ["-d", "opcache.enable_cli=1", "-d", "opcache.validate_timestamps=0", "-d", "variables_order=EGPCS"]


def server(port: int) -> list[str]:
    """The web process: `aforo:serve`, one worker on loopback (ADR 0007; `php -S` rejects QUERY)."""
    return [*php(), *PHP_FLAGS, "artisan", "aforo:serve", "--host=127.0.0.1", f"--port={port}"]


def worker() -> list[str]:
    """The outbox worker: webhook deliveries with retries (spec §3.6)."""
    return [*php(), *PHP_FLAGS, "artisan", "aforo:work"]


def find_uv() -> str | None:
    """uv from PATH, $AFORO_UV, or the per-user toolchains folder (never a committed path)."""
    found = shutil.which("uv") or os.environ.get("AFORO_UV")
    if found:
        return found
    candidates = sorted((Path.home() / ".toolchains").glob(f"uv-*/uv{EXE}"))
    return str(candidates[-1]) if candidates else None


def _busy(port: int) -> bool:
    with socket.socket() as sock:
        sock.settimeout(1)
        return sock.connect_ex(("127.0.0.1", port)) == 0


def _ready(url: str, timeout: float = 90.0) -> None:
    deadline = time.monotonic() + timeout
    while time.monotonic() < deadline:
        try:
            with urllib.request.urlopen(f"{url}/readyz", timeout=2) as resp:  # noqa: S310
                if resp.status == 200:
                    return
        except OSError:
            pass
        time.sleep(0.5)
    raise RuntimeError(f"{url} not ready after {timeout:.0f}s")


@contextmanager
def app(port: int, test_mode: bool) -> Iterator[str]:
    if _busy(port):
        raise SystemExit(f"port {port} busy: stop the other server first")
    env = {**tool_env(), "AFORO_TEST_MODE": "true" if test_mode else "false",
           "AFORO_PORT": str(port), "AFORO_ADDR": "127.0.0.1"}
    db = ROOT / "reports" / f"conformance-{port}.db"  # a fresh database per run and instance
    db.parent.mkdir(parents=True, exist_ok=True)
    for suffix in ("", "-wal", "-shm"):
        Path(f"{db}{suffix}").unlink(missing_ok=True)
    env["AFORO_DB_PATH"] = str(db)
    env.update({"APP_ENV": "production", "APP_DEBUG": "false", "LOG_CHANNEL": "stderr",
                "APP_KEY": "base64:" + __import__("base64").b64encode(secrets.token_bytes(32)).decode()})
    if test_mode:
        env["AFORO_CLOCK_FIXED"] = "2027-03-01T12:00:00Z"
    else:  # throwaway key material for the non-test probe (config refuses to start without it)
        env.setdefault("AFORO_WEBHOOK_SECRET_KEY", secrets.token_hex(32))
        if "AFORO_JWT_PRIVATE_KEY_FILE" not in env:
            key = ROOT / "reports" / f"probe-jwt-{port}.pem"
            key.parent.mkdir(parents=True, exist_ok=True)
            key.write_bytes(subprocess.run([*php(), "artisan", "aforo:keygen"], cwd=ROOT, check=True,
                                           capture_output=True, env=tool_env()).stdout)
            env["AFORO_JWT_PRIVATE_KEY_FILE"] = str(key)
    log_path = ROOT / "reports" / f"app-{port}.log"
    log_path.parent.mkdir(parents=True, exist_ok=True)
    with log_path.open("w", encoding="utf-8") as log:
        # Migrate and seed first so the server and the worker never race on the schema.
        subprocess.run([*php(), "artisan", "aforo:prepare"], cwd=ROOT, env=env, stdout=log,
                       stderr=subprocess.STDOUT, check=True)
        procs = [subprocess.Popen(argv, cwd=ROOT, env=env, stdout=log, stderr=subprocess.STDOUT)
                 for argv in (server(port), worker())]
        url = f"http://127.0.0.1:{port}"
        try:
            _ready(url)
            if any(p.poll() is not None for p in procs):
                raise RuntimeError(f"app on {port} exited; see {log_path}")
            yield url
        finally:
            for proc in procs:
                proc.terminate()
            for proc in procs:
                try:
                    proc.wait(timeout=20)
                except subprocess.TimeoutExpired:
                    proc.kill()


def main() -> int:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--fast", action="store_true")
    parser.add_argument("--only")
    args = parser.parse_args()
    uv = find_uv()
    if uv is None or not (SPEC / "pyproject.toml").exists():
        print(f"needs uv and a checkout of r1-aforo-spec at {SPEC}", file=sys.stderr)
        return 2
    with ExitStack() as stack:
        # AFORO_CONFORMANCE_TARGET: an already running test-mode API, e.g. the compose stack on
        # MySQL 8.4 (docker phase D2, http://127.0.0.1:20790); the non-test probe still runs locally.
        external = os.environ.get("AFORO_CONFORMANCE_TARGET", "").rstrip("/")
        if external:
            _ready(external)
        target = external or stack.enter_context(app(TARGET_PORT, test_mode=True))
        non_test = stack.enter_context(app(NON_TEST_PORT, test_mode=False))
        cmd = [uv, "run", "--frozen", "--project", str(SPEC), "aforo-conformance", "run",
               "--target", target, "--non-test-target", non_test, "--label", "L07"]
        if args.fast:
            cmd.append("--fast")
        if args.only:
            cmd += ["--only", args.only]
        if os.environ.get("AFORO_CONFORMANCE_RECEIVER_URL"):  # the receiver as a container sees it
            cmd += ["--receiver-url", os.environ["AFORO_CONFORMANCE_RECEIVER_URL"]]
        env = {**os.environ}
        env.setdefault("UV_PYTHON_INSTALL_DIR", str(Path.home() / ".toolchains" / "python"))
        code = subprocess.run(cmd, cwd=SPEC, env=env, check=False).returncode
    reports = ROOT / "reports" / "conformance"
    reports.mkdir(parents=True, exist_ok=True)
    for junit in (SPEC / "reports").glob("junit-*.xml"):
        shutil.copy2(junit, reports / junit.name)
    # Full runs write their summary into the clone's evidence/<date>/: move it here so the
    # pinned checkout stays clean and the evidence lives with this implementation.
    for summary in (SPEC / "evidence").glob("20*/*-L07*"):
        dest = ROOT / "evidence" / summary.parent.name
        dest.mkdir(parents=True, exist_ok=True)
        text = summary.read_text(encoding="utf-8")
        try:  # tie the evidence to the commit it measured (review A23)
            data = json.loads(text)
            data["implementation"] = {"repo": "l07-ref-api-laravel", "commit": _sha()}
            text = json.dumps(data, indent=2, ensure_ascii=False) + "\n"
        except json.JSONDecodeError:
            pass
        for prefix in (str(SPEC), str(SPEC).replace("\\", "\\\\"), SPEC.as_posix()):
            text = text.replace(prefix, ".aforo-spec")  # no local user paths in evidence
        (dest / summary.name).write_text(text, encoding="utf-8", newline="\n")
        summary.unlink()
    return code


if __name__ == "__main__":
    sys.exit(main())
