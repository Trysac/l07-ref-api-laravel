<?php

declare(strict_types=1);

it('exposes the test-mode routes when AFORO_TEST_MODE is on', function () {
    $this->post('/__test__/reset')->assertNoContent();
    $this->getJson('/__test__/fingerprint')->assertOk()->assertJsonStructure(['seedVersion', 'counts', 'checksums'])
        ->assertJsonPath('counts.organizations', 3);
});

it('answers the test-mode routes with not-found outside test mode', function (string $method, string $uri) {
    config(['aforo.test_mode' => false]);
    $this->json($method, $uri)
        ->assertNotFound()
        ->assertHeader('Content-Type', 'application/problem+json')
        ->assertJsonPath('code', 'not-found');
})->with([
    ['POST', '/__test__/reset'],
    ['GET', '/__test__/fingerprint'],
    ['POST', '/__test__/users'],
]);

it('sends no CORS headers, as the spec says CORS is off by default (docker phase D3)', function () {
    $this->withHeaders(['Origin' => 'https://evil.example'])->getJson('/api/v1/me')
        ->assertHeaderMissing('Access-Control-Allow-Origin');
    $this->call('OPTIONS', '/api/v1/auth/login', [], [], [], ['HTTP_ORIGIN' => 'https://evil.example', 'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'POST'])
        ->assertHeaderMissing('Access-Control-Allow-Origin');
});
