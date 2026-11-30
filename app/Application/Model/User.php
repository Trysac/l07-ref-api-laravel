<?php

declare(strict_types=1);

namespace App\Application\Model;

/** A registered person. */
final class User
{
    public function __construct(
        public string $id,
        public string $email,
        public string $displayName,
        public string $locale,
        public string $passwordHash,
        public int $seq,
    ) {}
}
