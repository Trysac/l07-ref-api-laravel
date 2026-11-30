<?php

declare(strict_types=1);

use App\Infrastructure\Ids\Uuid7Generator;
use App\Infrastructure\Security\HmacSigner;
use App\Infrastructure\Security\SecretBox;

const UUID7 = '/^[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/';

it('generates UUIDv7 ids that strictly increase within the same millisecond', function () {
    $ids = new Uuid7Generator(0, fn (): int => 1_800_000_000_000);
    $made = array_map(fn () => $ids->next(), range(1, 50));
    $sorted = $made;
    sort($sorted, SORT_STRING);
    expect($made)->each->toMatch(UUID7)
        ->and($made)->toBe($sorted)
        ->and(array_unique($made))->toHaveCount(50)
        ->and(substr(str_replace('-', '', $made[0]), 0, 12))->toBe(sprintf('%012x', 1_800_000_000_000));
});

it('never goes backwards when the clock does', function () {
    $now = 1_800_000_000_000;
    $ids = new Uuid7Generator(0, function () use (&$now): int {
        return $now;
    });
    $first = $ids->next();
    $now -= 5_000;
    $second = $ids->next();
    expect(strcmp($second, $first))->toBeGreaterThan(0)
        ->and($ids->last())->toBe(($now + 5_000) << 12 | 1);
});

it('signs opaque tokens and rejects tampering or another key', function () {
    $signer = new HmacSigner(str_repeat('k', 32));
    $token = $signer->sign('{"o":1}');
    expect($token)->toMatch('/^[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+$/')
        ->and($signer->verify($token))->toBe('{"o":1}')
        ->and($signer->verify($token.'x'))->toBeNull()
        ->and($signer->verify('not-a-token'))->toBeNull()
        ->and($signer->verify(''))->toBeNull()
        ->and((new HmacSigner(str_repeat('z', 32)))->verify($token))->toBeNull();
});

it('seals secrets with AES-GCM and a fresh nonce each time', function () {
    $box = new SecretBox('material');
    $a = $box->seal('whsec_abc');
    $b = $box->seal('whsec_abc');
    expect($a)->not->toBe($b)
        ->and(strlen($a))->toBe(12 + strlen('whsec_abc') + 16)
        ->and($box->open($a))->toBe('whsec_abc')
        ->and((new SecretBox('material'))->open($b))->toBe('whsec_abc');
});

it('refuses to open a secret sealed with another key', function () {
    (new SecretBox('other'))->open((new SecretBox('material'))->seal('whsec_abc'));
})->throws(RuntimeException::class);
