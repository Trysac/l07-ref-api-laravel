#!/bin/sh
# Docker phase (ADR 0008). The root filesystem is read-only: storage/ and bootstrap/cache are tmpfs,
# so the skeleton is created here. AFORO_PREPARE=true runs the migrations and the initial state
# (only the API service sets it; the worker waits for the API to be healthy).
set -eu
mkdir -p storage/logs storage/framework/cache storage/framework/views storage/framework/sessions storage/aforo bootstrap/cache
php artisan package:discover --quiet
if [ "${AFORO_PREPARE:-false}" = "true" ]; then
  php artisan aforo:prepare
fi
exec "$@"
