# ADR-0005: Laravel 13.44 with Pest 5 and Larastan 3

- Status: accepted (revisable-por-miguel)
- Date: 2026-11-30

## Context
- The sheet says Laravel 12, or 13 if stable.
- `composer create-project laravel/laravel` on 2026-11-30 resolved Laravel Framework 13.44.1, a stable release.

## Decision
- Laravel 13.44.1 on PHP 8.4, Pest 5.3 with `pest-plugin-arch`, Larastan 3.15 at level 8 with no baseline (amended 2026-11-30: level max reports 141 `mixed` casts on validated request arrays; typed accessors are follow-up T12),
  Pint with the Laravel preset, `firebase/php-jwt` 7.2 for ES256 (no Sanctum, no Passport).

## Alternatives
- Laravel 12: rejected; 13 is stable and is the version new projects get.
- Sanctum: rejected; it issues opaque tokens, the contract requires ES256 JWT with JWKS.

## Consequences
- + Current versions, security support window starts now.
- − Fewer community answers for 13-specific behaviour.
- Revisit when: Laravel 14 is released.
