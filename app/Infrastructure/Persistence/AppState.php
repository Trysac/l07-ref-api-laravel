<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use App\Application\Metrics;
use App\Application\Store;

/**
 * Everything one Aforo instance keeps between requests (ADR 0006): one serialized snapshot.
 */
final class AppState
{
    /**
     * @param  array<string, array<string, array{0: float, 1: int}>>  $limiters  limiter name => windows
     */
    public function __construct(
        public Store $store,
        public Metrics $metrics,
        public string $jwtPem,
        public string $kid,
        public string $hmacKey,
        public string $boxKey,
        public string $seedPasswordHash,
        public int $idLast = 0,
        public array $limiters = [],
    ) {}
}
