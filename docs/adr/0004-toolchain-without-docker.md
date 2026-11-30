# ADR-0004: PHP and Composer installed per user, without Docker

- Status: Aceptado (accepted)
- Date: 2026-11-30

## Context
- PHP and Composer were not installed. Protocol §3.0 forbids Docker; the brief allows a per-user install via an ADR.

## Decision
- PHP 8.4.28 NTS x64 with `winget install --id PHP.PHP.NTS.8.4 --scope user`; a `php.ini` beside `php.exe` enables
  curl, fileinfo, intl, mbstring, openssl, pdo_sqlite, pdo_mysql, sqlite3, sodium, zip, gmp and opcache
  (argon2id verified available).
- Composer 2.11.3 as the official `composer.phar`, SHA-256 checked against getcomposer.org, kept under the user profile.
- `scripts/tools.py` finds `php` on PATH, then `$AFORO_PHP`, then the winget package folder. No path is committed.

## Alternatives
- Scoop: rejected; not installed, adds a second package manager.
- Docker `php:8.4-cli`: forbidden here.

## Consequences
- + Reproducible with two commands; nothing global; uninstall with winget.
- − Windows PHP has no pcntl, so no Octane locally (ADR 0003).
- Revisit when: the docker phase provides the Linux image.

## Review
- Aceptado el 2026-11-30 por el revisor agente (Claude Code, revisión delegada por Miguel; v1.0.1).
- Checked: PHP 8.4.28 NTS per user with the listed extensions; `scripts/tools.py` resolves PHP and Composer without committed paths. v1.0.1 adds the pcov 1.0.12 DLL under `~/.toolchains/php-ext/`, loaded per run with `-d extension=` (global `php.ini` untouched).
