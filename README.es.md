# Aforo API · Laravel

[English](README.md)

> **El contrato aún no es público.** Vive con su suite de conformidad en `r1-aforo-spec`, por ahora un repositorio
> privado: sus enlaces dan 404, y los comandos que lo descargan (`make setup`, los perfiles de conformidad) solo
> le funcionan al dueño. Los resultados de abajo salen de corridas locales, con su evidencia en este repositorio.

![conformance](https://img.shields.io/badge/aforo%20conformance%20fast-273%2F273-brightgreen)
![php](https://img.shields.io/badge/php-8.4-777bb4)
![laravel](https://img.shields.io/badge/laravel-13.44-ff2d20)
![license](https://img.shields.io/badge/license-MIT-blue)

Una API de reservas para eventos con plazas limitadas (charlas, talleres, salas) que nunca vende
una plaza que no tiene. Implementa el [contrato Aforo 2.0.0](https://github.com/Trysac/r1-aforo-spec)
compartido (OpenAPI 3.1, 45 operaciones) sobre Laravel 13 y la califica la suite de conformidad de
caja negra de la familia. Este gemelo deja Laravel en el borde: las reglas de reserva viven en un
núcleo sin framework que vigilan los tests de arquitectura de Pest, y un único front controller
enruta cada petición a partir del documento OpenAPI.

## Resultados

| Comprobación | Resultado | Evidencia |
|---|---|---|
| Conformidad, perfil rápido (aceptación, seguridad, webhooks, carrera) | **273/273** | `devlog/ci.jsonl` |
| Pest: suites unitaria, de funcionalidad y de arquitectura | 107 / 107 | `make test` |
| Larastan nivel 8 · Pint · Composer audit · gitleaks | 0 errores · limpio · 0 avisos · 0 fugas | `make ci` |
| Cobertura de líneas (Pest, pcov) | 56,7 % líneas · 96,6 % `app/Domain` (umbral 46 % / 90 %), 2026-12-22 en Linux | `make ci` |

## Arranque en 3 comandos

PHP 8.4 y Composer por usuario (WinGet en Windows), Python 3 y `uv` para la suite. Sin Docker.

```bash
make setup           # composer install, fija r1-aforo-spec, activa el hook pre-push
make up              # API en modo test en 127.0.0.1:20780 (SQLite)
make e2e             # perfil completo de conformidad
```

Los webhooks los envía un segundo proceso: `php artisan aforo:work` (o `--once` para un paso).
Sin `make`: `python scripts/run_ci.py ci | e2e | eval | load`.

| Puerto (127.0.0.1) | Uso |
|---|---|
| 20780 | API en modo test (`make up`, destino de la conformidad) |
| 20781 | instancia de sonda sin modo test |

## Arquitectura

```mermaid
flowchart LR
  c[cliente] --> f[FrontController]
  f --> k[ApiKernel: límite de tamaño, router OpenAPI, límites por IP, auth, límites por usuario]
  k --> a[App\Application\Aforo: 45 casos de uso sobre puertos]
  a --> d[App\Domain: política de reserva, ETag, cursor, CSV, iCal, JSON Patch]
  k --> s[(SQLite: una fila de estado, BEGIN IMMEDIATE)]
  w[aforo:work] --> s
  w --> h[receptores de webhooks: HMAC, reintentos, sin redirecciones]
```

- `app/Domain` es PHP puro con tipos estrictos; `app/Application` solo depende de puertos
  (`Clock`, `IdGenerator`, `TokenIssuer`, `PasswordHasher`, `UrlPolicy`, ...). Los tests de
  arquitectura de Pest rompen el build si `app/Domain` usa Illuminate, Laravel o Firebase, o si
  `app/Application` usa la capa HTTP, `app/Infrastructure`, `Illuminate\Http` o facades.
- En local-lite, cada petición y cada paso del outbox es una transacción `BEGIN IMMEDIATE` sobre una sola fila de
  estado serializada, así que leer-decidir-escribir es linealizable y la carrera de 300 clientes se
  cumple por construcción ([ADR 0006](docs/adr/0006-snapshot-state-and-outbox-worker.md)). El
  perfil Docker corre sobre MySQL 8.4, con una tabla por colección y bloqueo de la fila del evento
  ([ADR 0009](docs/adr/0009-relational-mysql-store.md)); el perfil completo también pasó ahí, 379/379 el
  2026-12-22 ([`evidence/`](evidence/2026-12-22/conformance-L07.json)).
- Los errores son problem details RFC 9457 en inglés o español (`Accept-Language`); toda respuesta
  lleva `X-Request-Id`, `traceparent` y `X-Content-Type-Options: nosniff`.

## Configuración

| Variable | Por defecto | Significado |
|---|---|---|
| `AFORO_TEST_MODE` | `false` | `true` o `1` activa `/__test__/*`, el reloj fijo y los webhooks a loopback |
| `AFORO_DB_PATH` | `storage/aforo/aforo.db` | fichero SQLite; `:memory:` guarda el estado en el proceso |
| `AFORO_CLOCK_FIXED` | sin definir | hora de negocio (RFC 3339), solo en modo test |
| `AFORO_JWT_PRIVATE_KEY_FILE` | sin definir | PEM ES256 (`php artisan aforo:keygen`); obligatorio fuera de modo test |
| `AFORO_WEBHOOK_SECRET_KEY` | sin definir | clave que cifra los secretos de webhook en reposo; obligatoria fuera de modo test |
| `AFORO_TRUSTED_PROXIES` | vacío | proxies separados por comas cuyo `X-Forwarded-For` es de confianza |

## Decisiones

[ADR 0001](docs/adr/0001-pessimistic-lock-read-committed.md) estrategia de bloqueo ·
[0002](docs/adr/0002-active-key-unique-index.md) índice active-key ·
[0003](docs/adr/0003-php-server-local-lite.md) servidor local-lite ·
[0004](docs/adr/0004-toolchain-without-docker.md) herramientas sin Docker ·
[0005](docs/adr/0005-laravel-13.md) Laravel 13 ·
[0006](docs/adr/0006-snapshot-state-and-outbox-worker.md) estado en snapshot y worker del outbox ·
[0007](docs/adr/0007-loopback-server-instead-of-php-s.md) servidor loopback.

## Licencia

MIT, ver [LICENSE](LICENSE).

## Cómo verificar

Requisitos: PHP 8.3+ con composer, Python 3.12, uv, Node 24 y `make` (en Windows, Git Bash).

```bash
make setup   # composer install, clona r1-aforo-spec en la etiqueta fijada dentro de .aforo-spec, instala su suite y el hook pre-push
make ci      # Pest, PHPStan, conformidad rápida, composer audit
```

Esperado: `make ci` termina con `conclusion: success`; el perfil de conformidad da 273 aprobadas, 0 fallidas. Nota: en Windows la capa Hurl pasa unas 65 rutas a `hurl`; con una ruta de clon larga `hurl.cmd` supera el límite de 8191 caracteres de `cmd.exe`. Pon `hurl.exe` (de `.aforo-spec/node_modules/@orangeopensource/hurl/dist`) en el `PATH` y aparta los shims `.cmd`.
