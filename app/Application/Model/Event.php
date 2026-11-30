<?php

declare(strict_types=1);

namespace App\Application\Model;

use DateTimeImmutable;

/** A bookable event. */
final class Event
{
    public function __construct(
        public string $id,
        public string $orgId,
        public string $venueId,
        public string $title,
        public ?string $description,
        public DateTimeImmutable $start,
        public DateTimeImmutable $end,
        public int $capacity,
        public bool $waitlistEnabled,
        public int $cancellationWindowMinutes,
        public string $status,
        public int $version,
        public DateTimeImmutable $createdAt,
        public DateTimeImmutable $updatedAt,
        public int $seq,
    ) {}
}
