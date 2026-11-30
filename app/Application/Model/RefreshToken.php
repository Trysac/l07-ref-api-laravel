<?php

declare(strict_types=1);

namespace App\Application\Model;

use DateTimeImmutable;

/** A stored refresh token (keyed by its SHA-256). */
final class RefreshToken
{
    public function __construct(
        public string $userId,
        public string $familyId,
        public DateTimeImmutable $expiresAt,
        public bool $used = false,
    ) {}
}
