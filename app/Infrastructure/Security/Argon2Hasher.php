<?php

declare(strict_types=1);

namespace App\Infrastructure\Security;

use App\Application\Ports\PasswordHasher;

/** Argon2id with the OWASP minimum profile (19 MiB, 2 passes, 1 lane). */
final class Argon2Hasher implements PasswordHasher
{
    private const OPTIONS = ['memory_cost' => 19456, 'time_cost' => 2, 'threads' => 1];

    public function hash(string $password): string
    {
        return password_hash($password, PASSWORD_ARGON2ID, self::OPTIONS);
    }

    public function verify(string $hash, string $password): bool
    {
        return password_verify($password, $hash);
    }
}
