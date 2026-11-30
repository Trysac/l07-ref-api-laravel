<?php

declare(strict_types=1);

namespace App\Application\Model;

use DateTimeImmutable;

/** One webhook delivery in the outbox. */
final class Delivery
{
    public function __construct(
        public string $id,
        public string $webhookId,
        public string $orgId,
        public string $eventType,
        public string $payloadId,
        public string $resourceId,
        public string $body,
        public string $status,
        public int $attempts,
        public ?int $responseStatus,
        public ?DateTimeImmutable $lastAttemptAt,
        public ?DateTimeImmutable $nextAttemptAt,
        public DateTimeImmutable $createdAt,
        public int $seq,
        public float $dueMonotonic,
        public bool $inFlight = false,
        public bool $redeliverRequested = false,
    ) {}
}
