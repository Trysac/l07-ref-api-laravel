<?php

declare(strict_types=1);

namespace App\Application\Model;

use DateTimeImmutable;

/** A revocable calendar feed token. */
final class CalendarToken
{
    public function __construct(
        public string $id,
        public string $orgId,
        public DateTimeImmutable $createdAt,
        public bool $revoked = false,
    ) {}
}
