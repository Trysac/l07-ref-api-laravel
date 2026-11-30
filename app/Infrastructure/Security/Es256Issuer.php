<?php

declare(strict_types=1);

namespace App\Infrastructure\Security;

use App\Application\Ports\TokenIssuer;
use DateTimeImmutable;
use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use OpenSSLAsymmetricKey;
use RuntimeException;
use Throwable;

/**
 * ES256 access tokens (spec §3.1): 15 minutes, `sub` = user id, `kid` in the header and the JWKS.
 */
final class Es256Issuer implements TokenIssuer
{
    public const TTL = 900;

    private OpenSSLAsymmetricKey $private;

    private string $publicPem;

    /** @var array{x: string, y: string} */
    private array $point;

    public function __construct(private readonly string $privatePem, private readonly string $kid)
    {
        $key = openssl_pkey_get_private($privatePem);
        if ($key === false) {
            throw new RuntimeException('The JWT private key is not a valid PEM key.');
        }
        $details = openssl_pkey_get_details($key);
        if ($details === false || ($details['ec']['curve_name'] ?? null) !== 'prime256v1') {
            throw new RuntimeException('The JWT private key must be an EC P-256 key.');
        }
        $this->private = $key;
        $this->publicPem = (string) $details['key'];
        $this->point = [
            'x' => str_pad((string) $details['ec']['x'], 32, "\0", STR_PAD_LEFT),
            'y' => str_pad((string) $details['ec']['y'], 32, "\0", STR_PAD_LEFT),
        ];
    }

    /** A new P-256 key as PEM. */
    public static function generatePem(): string
    {
        // An explicit minimal config: Windows PHP builds ship without a default openssl.cnf.
        $options = ['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1', 'config' => dirname(__DIR__, 3).'/resources/openssl/openssl.cnf'];
        $key = openssl_pkey_new($options);
        if ($key === false || ! openssl_pkey_export($key, $pem, null, $options)) {
            throw new RuntimeException('Could not generate an EC P-256 key.');
        }

        return (string) $pem;
    }

    /** The key id: the first 16 hex digits of SHA-256 over the public key PEM. */
    public static function kidOf(string $privatePem): string
    {
        $key = openssl_pkey_get_private($privatePem);
        $details = $key === false ? false : openssl_pkey_get_details($key);
        if ($details === false) {
            throw new RuntimeException('The JWT private key is not a valid PEM key.');
        }

        return substr(hash('sha256', (string) $details['key']), 0, 16);
    }

    public function pem(): string
    {
        return $this->privatePem;
    }

    public function kid(): string
    {
        return $this->kid;
    }

    public function issue(string $userId, DateTimeImmutable $now): string
    {
        $iat = $now->getTimestamp();

        return JWT::encode(['sub' => $userId, 'iat' => $iat, 'exp' => $iat + self::TTL], $this->private, 'ES256', $this->kid);
    }

    public function verify(string $token, DateTimeImmutable $now): ?string
    {
        $previous = JWT::$timestamp;
        JWT::$timestamp = $now->getTimestamp();
        try {
            $claims = JWT::decode($token, new Key($this->publicPem, 'ES256'));
            $sub = $claims->sub ?? null;

            return is_string($sub) && $sub !== '' ? $sub : null;
        } catch (Throwable) {
            return null;
        } finally {
            JWT::$timestamp = $previous;
        }
    }

    public function jwks(): array
    {
        return ['keys' => [[
            'kty' => 'EC',
            'crv' => 'P-256',
            'alg' => 'ES256',
            'use' => 'sig',
            'kid' => $this->kid,
            'x' => Base64Url::encode($this->point['x']),
            'y' => Base64Url::encode($this->point['y']),
        ]]];
    }
}
