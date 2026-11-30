<?php

declare(strict_types=1);

const AVA_ID = '03bc09ee-af08-52ea-bc79-97bf730adc11';
const NORTHWIND_ID = 'a35371ea-7ea7-5fdc-8683-300fcba5912f';
const SEED_PASSWORD = 'Aforo-Demo-2027!';

beforeEach(function () {
    $this->post('/__test__/reset')->assertNoContent();
});

it('registers a user, returns a token pair with no-store and serves /me', function () {
    $response = $this->postJson('/api/v1/auth/register', [
        'email' => 'Neo@Example.test',
        'password' => 'long-enough-pw',
        'displayName' => 'Neo',
        'locale' => 'es',
    ])->assertCreated()->assertHeader('Cache-Control', 'no-store');

    expect($response->json('tokenType'))->toBe('Bearer')
        ->and($response->json('expiresIn'))->toBe(900)
        ->and($response->json('accessToken'))->toBeString()->not->toBeEmpty()
        ->and($response->json('refreshToken'))->toBeString()->not->toBeEmpty()
        ->and($response->json('user.displayName'))->toBe('Neo')
        ->and($response->json('user.locale'))->toBe('es');

    $me = $this->getJson('/api/v1/me', ['Authorization' => 'Bearer '.$response->json('accessToken')])->assertOk();
    expect($me->json('id'))->toBe($response->json('user.id'))
        ->and($me->json('displayName'))->toBe('Neo')
        ->and($me->json('memberships'))->toBe([]);
});

it('rejects a second registration of the same email regardless of case', function () {
    $this->postJson('/api/v1/auth/register', [
        'email' => 'AVA@aforo.example', 'password' => 'long-enough-pw', 'displayName' => 'Ava 2', 'locale' => 'en',
    ])->assertStatus(409)->assertJsonPath('code', 'email-taken');
});

it('logs in a seeded user and lists their memberships', function () {
    $login = $this->postJson('/api/v1/auth/login', ['email' => 'ava@aforo.example', 'password' => SEED_PASSWORD])
        ->assertOk()->assertHeader('Cache-Control', 'no-store');
    expect($login->json('user.id'))->toBe(AVA_ID);

    $me = $this->getJson('/api/v1/me', ['Authorization' => 'Bearer '.$login->json('accessToken')])->assertOk();
    expect($me->json('memberships'))->toContain(['orgId' => NORTHWIND_ID, 'role' => 'owner']);
});

it('answers wrong credentials with invalid-credentials', function () {
    $this->postJson('/api/v1/auth/login', ['email' => 'ava@aforo.example', 'password' => 'wrong-password'])
        ->assertStatus(401)
        ->assertHeader('WWW-Authenticate', 'Bearer')
        ->assertHeader('Content-Type', 'application/problem+json')
        ->assertJsonPath('code', 'invalid-credentials');
});

it('requires a bearer token on protected routes', function (array $headers) {
    $this->getJson('/api/v1/me', $headers)
        ->assertStatus(401)
        ->assertHeader('WWW-Authenticate', 'Bearer')
        ->assertJsonPath('code', 'unauthorized');
})->with([
    'missing' => [[]],
    'not bearer' => [['Authorization' => 'Basic abc']],
    'garbage' => [['Authorization' => 'Bearer not.a.jwt']],
]);

it('publishes the signing key set', function () {
    $keys = $this->getJson('/.well-known/jwks.json')->assertOk()->json('keys');
    expect($keys)->toHaveCount(1)
        ->and($keys[0])->toHaveKeys(['kty', 'crv', 'x', 'y', 'kid'])
        ->and($keys[0]['kty'])->toBe('EC')
        ->and($keys[0]['crv'])->toBe('P-256');
});
