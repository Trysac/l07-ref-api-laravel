"""Write random secrets for the compose stack into deploy/secrets/ (git-ignored); prints no value.

jwt.pem comes from `php artisan aforo:keygen` (ES256, P-256); webhook.key, mysql.password and
mysql-root.password are 48 random URL-safe characters; app.key is a Laravel APP_KEY. Existing files are kept unless --force.
"""

from __future__ import annotations

import argparse
import base64
import secrets
import subprocess
import sys
from pathlib import Path

ROOT = Path(__file__).resolve().parent.parent
sys.path.insert(0, str(ROOT / "scripts"))
from tools import env as tool_env, php  # noqa: E402

OUT = ROOT / "deploy" / "secrets"


def main() -> int:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--force", action="store_true")
    args = parser.parse_args()
    OUT.mkdir(parents=True, exist_ok=True)
    for name in ("webhook.key", "mysql.password", "mysql-root.password"):
        path = OUT / name
        if args.force or not path.exists():
            path.write_bytes(secrets.token_urlsafe(36).encode())
    app_key = OUT / "app.key"  # Laravel APP_KEY (base64 of 32 random bytes)
    if args.force or not app_key.exists():
        app_key.write_bytes(b"base64:" + base64.b64encode(secrets.token_bytes(32)))
    jwt = OUT / "jwt.pem"
    if args.force or not jwt.exists():
        pem = subprocess.run([*php(), "artisan", "aforo:keygen"], cwd=ROOT, check=True,
                             capture_output=True, env=tool_env()).stdout
        jwt.write_bytes(pem)
    print(f"secrets in {OUT.relative_to(ROOT).as_posix()} (values not shown)")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
