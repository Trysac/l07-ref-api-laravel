<?php

declare(strict_types=1);

namespace App\Domain;

use DateTimeImmutable;

/**
 * One published event as the iCal feed shows it (RN-13).
 */
final readonly class FeedEvent
{
    public function __construct(
        public string $id,
        public string $title,
        public ?string $description,
        public DateTimeImmutable $start,
        public DateTimeImmutable $end,
        public string $timezone,
        public string $venueName,
        public DateTimeImmutable $updatedAt,
    ) {}
}
