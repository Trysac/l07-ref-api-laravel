<?php

declare(strict_types=1);

namespace App\Application\Model;

use DateTimeImmutable;

/** A tenant. */
final class Organization
{
    public function __construct(
        public string $id,
        public string $name,
        public string $slug,
        public string $locale,
        public DateTimeImmutable $createdAt,
        public int $seq,
    ) {}
}
