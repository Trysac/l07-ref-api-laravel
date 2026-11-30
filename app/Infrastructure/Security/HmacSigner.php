<?php

declare(strict_types=1);

namespace App\Infrastructure\Security;

use App\Application\Ports\Signer;

/**
 * HMAC-SHA256 signed opaque strings (cursors, calendar tokens): `b64url(payload).b64url(mac)`.
 */
final readonly class HmacSigner implements Signer
{
    public function __construct(private string $key) {}

    public function sign(string $payload): string
    {
        return Base64Url::encode($payload).'.'.Base64Url::encode(hash_hmac('sha256', $payload, $this->key, true));
    }

    public function verify(string $token): ?string
    {
        $parts = explode('.', $token, 2);
        if (count($parts) !== 2) {
            return null;
        }
        $payload = Base64Url::decode($parts[0]);
        $mac = Base64Url::decode($parts[1]);
        if ($payload === null || $mac === null) {
            return null;
        }

        return hash_equals(hash_hmac('sha256', $payload, $this->key, true), $mac) ? $payload : null;
    }
}
