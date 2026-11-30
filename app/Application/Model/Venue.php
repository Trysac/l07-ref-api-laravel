<?php

declare(strict_types=1);

namespace App\Application\Model;

use DateTimeImmutable;

/** A place where events happen. */
final class Venue
{
    public function __construct(
        public string $id,
        public string $orgId,
        public string $name,
        public ?string $address,
        public string $timezone,
        public int $version,
        public DateTimeImmutable $createdAt,
        public DateTimeImmutable $updatedAt,
        public int $seq,
    ) {}
}
