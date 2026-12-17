# Docker phase (odd/tasks/docker-phase.md)

Run on 2026-12-17 on the Windows 11 development laptop (Docker Desktop, WSL2 engine, WSL capped at
24 GB, other projects' stacks running at the same time). Every figure here is measured in this run;
anything not run says so. Design: ADR 0008.

## Images (official, tag and digest)

| Use | Image |
|---|---|
| Runtime (Octane, FrankenPHP worker mode) | `dunglas/frankenphp:1.14.2-php8.4-bookworm@sha256:21ea814d9cbe65d779bc3f5275af30a5bee498e26fa0b40541189ca249cadab0` |
| Runtime (PHP-FPM, D4 bench) | `php:8.4.29-fpm-bookworm@sha256:b0af7be55d0572412ab981faace61e4eae6798130642a08994e7d2be16677353` |
| Vendor stage | `composer:2.11.4@sha256:513292111b748cce9a7a781a50a2a8d8cdffbb7d846d8c9434fa6ef43068e818` |
| Edge for FPM (D4 bench) | `nginx:1.30.9@sha256:2ece2c0e9b7e6585b9877609bb3d843d8fd336abc61a05b5b11661e313fdc442` |
| Database | `mysql:8.4.13@sha256:2eefa37102820b382a2655dd5f0d3c237dc9e7101881cf8606f0552b134676ac` |
| Traces (profile `full`, D5) | `jaegertracing/jaeger:2.11.0@sha256:b585df1b6299bbbd16bf7c679da30389349736e4b6bc8f4f500142a75bf26ca8` |
| Trivy (D1) | `aquasec/trivy:0.77.0@sha256:6c905f47039ccead7e05e9c452b9a880e02d5a410d7eb6b70fa71fd9f7f54a36` |
| ZAP (D3) | `zaproxy/zap-stable:2.17.1@sha256:d0fa70b1d435b883ed66ab97f8b50a5406dc75e9fbaeef80a8884293c8f9437c` |
| k6 (D4, D6) | `grafana/k6:1.8.3@sha256:2cd9cd09e4119340a122aaf06f30cf3009c19db23b87954909fba0d3eda58e08` |

## How to run

```sh
python scripts/compose_secrets.py                                   # deploy/secrets/ (git-ignored, values not printed)
docker compose up -d --wait                                         # production-like: mysql, api (Octane), worker
docker compose -f compose.yaml -f compose.test.yaml up -d --wait    # test mode for conformance
AFORO_CONFORMANCE_TARGET=http://127.0.0.1:20790 AFORO_CONFORMANCE_RECEIVER_URL=http://host.docker.internal:29101 python scripts/conformance.py
docker compose -f compose.yaml -f compose.mysql-tests.yaml up -d --wait mysql
AFORO_TEST_MYSQL_PORT=20793 vendor/bin/pest --group=requires-docker
docker compose -p l07-aforo --profile bench --profile full down -v  # teardown
```

## Results

Filled in task by task below.
