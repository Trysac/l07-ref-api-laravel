<?php

declare(strict_types=1);

$flag = static fn (mixed $value): bool => in_array(strtolower((string) $value), ['true', '1'], true);

return [
    'test_mode' => $flag(env('AFORO_TEST_MODE', 'false')),
    'port' => (int) env('AFORO_PORT', 20700),
    'addr' => (string) env('AFORO_ADDR', '127.0.0.1'),
    'db_path' => (string) env('AFORO_DB_PATH', storage_path('aforo/aforo.db')),
    'clock_fixed' => env('AFORO_CLOCK_FIXED'),
    'trusted_proxies' => (string) env('AFORO_TRUSTED_PROXIES', ''),
    'webhook_secret_key' => env('AFORO_WEBHOOK_SECRET_KEY'),
    'jwt_private_key_file' => env('AFORO_JWT_PRIVATE_KEY_FILE'),
];
