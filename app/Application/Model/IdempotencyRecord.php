<?php

declare(strict_types=1);

namespace App\Application\Model;

use DateTimeImmutable;

/** A stored booking response for one Idempotency-Key. */
final class IdempotencyRecord
{
    /**
     * @param  array<string, string>  $headers
     */
    public function __construct(
        public string $bodyHash,
        public int $status,
        public mixed $body,
        public array $headers,
        public DateTimeImmutable $expiresAt,
    ) {}
}
