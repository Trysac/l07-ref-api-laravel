<?php

declare(strict_types=1);

namespace App\Http\RateLimit;

final readonly class RateLimitDecision
{
    /**
     * @param  array<string, string>  $headers
     */
    public function __construct(
        public bool $allowed,
        public int $remaining,
        public int $resetSeconds,
        public array $headers,
    ) {}
}
