<?php

declare(strict_types=1);

namespace App\Application\Ports;

interface Signer
{
    public function sign(string $payload): string;

    /** The signed payload, or null when the token was not signed by this key. */
    public function verify(string $token): ?string;
}
