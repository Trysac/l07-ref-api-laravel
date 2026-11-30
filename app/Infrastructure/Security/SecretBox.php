<?php

declare(strict_types=1);

namespace App\Infrastructure\Security;

use RuntimeException;

/**
 * AES-256-GCM sealing of webhook secrets at rest: `nonce(12) || ciphertext || tag(16)`.
 *
 * The key is SHA-256 of `AFORO_WEBHOOK_SECRET_KEY`, or random bytes when it is unset.
 */
final readonly class SecretBox
{
    private const CIPHER = 'aes-256-gcm';

    private string $key;

    public function __construct(?string $keyMaterial)
    {
        $this->key = $keyMaterial !== null && $keyMaterial !== ''
            ? hash('sha256', $keyMaterial, true)
            : random_bytes(32);
    }

    public function seal(string $secret): string
    {
        $nonce = random_bytes(12);
        $tag = '';
        $cipher = openssl_encrypt($secret, self::CIPHER, $this->key, OPENSSL_RAW_DATA, $nonce, $tag, '', 16);
        if ($cipher === false) {
            throw new RuntimeException('Could not seal the secret.');
        }

        return $nonce.$cipher.$tag;
    }

    public function open(string $sealed): string
    {
        if (strlen($sealed) < 28) {
            throw new RuntimeException('Sealed secret is too short.');
        }
        $nonce = substr($sealed, 0, 12);
        $tag = substr($sealed, -16);
        $cipher = substr($sealed, 12, -16);
        $plain = openssl_decrypt($cipher, self::CIPHER, $this->key, OPENSSL_RAW_DATA, $nonce, $tag);
        if ($plain === false) {
            throw new RuntimeException('Could not open the sealed secret.');
        }

        return $plain;
    }
}
