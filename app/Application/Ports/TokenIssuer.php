<?php

declare(strict_types=1);

namespace App\Application\Ports;

use DateTimeImmutable;

interface TokenIssuer
{
    /** Access-token lifetime in seconds (spec §3.1: 15 minutes). */
    public const TTL = 900;

    public function issue(string $userId, DateTimeImmutable $now): string;

    /** The user id the token was issued to, or null when it is invalid or expired. */
    public function verify(string $token, DateTimeImmutable $now): ?string;

    /** @return array{keys: list<array<string, string>>} */
    public function jwks(): array;
}
