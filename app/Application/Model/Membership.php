<?php

declare(strict_types=1);

namespace App\Application\Model;

use DateTimeImmutable;

/** A user's role in an organization. */
final class Membership
{
    public function __construct(
        public string $orgId,
        public string $userId,
        public string $role,
        public int $version,
        public DateTimeImmutable $createdAt,
        public int $seq,
    ) {}
}
