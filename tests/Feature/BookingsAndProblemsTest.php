<?php

declare(strict_types=1);

const OPEN_EVENT = '9cf1602c-0b2c-5d8e-850c-e56e465f0a54';
const NORTHWIND = 'a35371ea-7ea7-5fdc-8683-300fcba5912f';

beforeEach(function () {
    $this->post('/__test__/reset')->assertNoContent();
    $token = $this->postJson('/api/v1/auth/login', ['email' => 'ava@aforo.example', 'password' => 'Aforo-Demo-2027!'])
        ->assertOk()->json('accessToken');
    $this->auth = ['Authorization' => 'Bearer '.$token];
    $this->bookingsUrl = '/api/v1/orgs/'.NORTHWIND.'/events/'.OPEN_EVENT.'/bookings';
});

it('books once per Idempotency-Key and replays the stored response (RN-05)', function () {
    $headers = $this->auth + ['Idempotency-Key' => '0193b6a0-0000-7000-8000-000000000001'];
    $first = $this->postJson($this->bookingsUrl, ['seats' => 2], $headers)->assertCreated();
    expect($first->json('status'))->toBe('confirmed')
        ->and($first->json('seats'))->toBe(2)
        ->and($first->headers->has('Idempotency-Replayed'))->toBeFalse();

    $replay = $this->postJson($this->bookingsUrl, ['seats' => 2], $headers)
        ->assertCreated()->assertHeader('Idempotency-Replayed', 'true');
    expect($replay->json())->toBe($first->json());

    $this->postJson($this->bookingsUrl, ['seats' => 3], $headers)
        ->assertStatus(422)->assertJsonPath('code', 'idempotency-mismatch');
});

it('requires a UUID Idempotency-Key before reading the body', function (array $extra) {
    $this->postJson($this->bookingsUrl, ['seats' => 'nope'], $this->auth + $extra)
        ->assertStatus(400)->assertJsonPath('code', 'idempotency-key-required');
})->with([
    'missing' => [[]],
    'not a uuid' => [['Idempotency-Key' => 'abc']],
]);

it('rejects an invalid body with field errors localised by Accept-Language (RN-14)', function () {
    $headers = $this->auth + [
        'Idempotency-Key' => '0193b6a0-0000-7000-8000-000000000002',
        'Accept-Language' => 'es-PE,en;q=0.5',
    ];
    $this->postJson($this->bookingsUrl, ['seats' => 9, 'x' => 1], $headers)
        ->assertStatus(422)
        ->assertHeader('Content-Type', 'application/problem+json')
        ->assertHeader('Content-Language', 'es')
        ->assertJsonPath('code', 'validation-failed')
        ->assertJsonPath('title', 'La validación falló')
        ->assertJsonPath('errors', [
            ['field' => '/x', 'message' => 'Propiedad desconocida'],
            ['field' => '/seats', 'message' => 'Valor fuera de rango'],
        ]);
});

it('hides another organisation\'s resources as not-found (RN-11)', function () {
    $this->getJson('/api/v1/orgs/00000000-0000-7000-8000-000000000000/events', $this->auth)
        ->assertNotFound()->assertJsonPath('code', 'not-found');
});
