<?php

declare(strict_types=1);

$flag = static fn (mixed $value): bool => in_array(strtolower((string) $value), ['true', '1'], true);

/** A value from VAR, or the trimmed contents of the file named by VAR_FILE (compose secrets). */
$secret = static function (string $name): ?string {
    $value = env($name);
    if (is_string($value) && $value !== '') {
        return $value;
    }
    $file = env($name.'_FILE');

    return is_string($file) && $file !== '' && is_readable($file) ? trim((string) file_get_contents($file)) : null;
};

return [
    'test_mode' => $flag(env('AFORO_TEST_MODE', 'false')),
    // Test mode refuses a non-loopback AFORO_ADDR unless this opts in for an isolated container
    // network whose port is published on 127.0.0.1 only (docker phase D2, ADR 0008).
    'test_bind_any' => $flag(env('AFORO_TEST_BIND_ANY', 'false')),
    'port' => (int) env('AFORO_PORT', 20700),
    'addr' => (string) env('AFORO_ADDR', '127.0.0.1'),
    // sqlite (local-lite, ADR 0006) or mysql (compose stack, ADR 0008; the `mysql` connection).
    'db_driver' => (string) env('AFORO_DB_DRIVER', 'sqlite'),
    'db_path' => (string) env('AFORO_DB_PATH', storage_path('aforo/aforo.db')),
    'clock_fixed' => env('AFORO_CLOCK_FIXED'),
    'trusted_proxies' => (string) env('AFORO_TRUSTED_PROXIES', ''),
    'webhook_secret_key' => $secret('AFORO_WEBHOOK_SECRET_KEY'),
    'jwt_private_key_file' => env('AFORO_JWT_PRIVATE_KEY_FILE'),
    // Bounded state (docker phase D7): audit entries older than this are pruned (aforo:prune, worker).
    'audit_retention_days' => (int) env('AFORO_AUDIT_RETENTION_DAYS', 365),
    // OTLP/HTTP trace export (docker phase D5), e.g. http://jaeger:4318; empty = off.
    'otel_endpoint' => (string) env('OTEL_EXPORTER_OTLP_ENDPOINT', ''),
    'otel_service' => (string) env('OTEL_SERVICE_NAME', 'aforo-l07'),
];
