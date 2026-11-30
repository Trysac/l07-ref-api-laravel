<?php

declare(strict_types=1);

namespace App\Application\Model;

use DateTimeImmutable;

/** Seats a user holds (or waits for) at an event. */
final class Booking
{
    public function __construct(
        public string $id,
        public string $orgId,
        public string $eventId,
        public string $userId,
        public int $seats,
        public string $status,
        public DateTimeImmutable $createdAt,
        public DateTimeImmutable $updatedAt,
        public ?DateTimeImmutable $cancelledAt,
        public ?DateTimeImmutable $checkedInAt,
        public int $seq,
    ) {}
}
