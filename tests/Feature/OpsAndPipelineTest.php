<?php

declare(strict_types=1);

it('answers healthz and readyz', function () {
    $this->get('/healthz')->assertOk()->assertExactJson(['status' => 'ok'])
        ->assertHeader('X-Content-Type-Options', 'nosniff');
    $this->get('/readyz')->assertOk()
        ->assertExactJson(['status' => 'ok', 'checks' => ['store' => 'ok', 'outbox' => 'ok']]);
});

it('serves the bundled OpenAPI document', function () {
    $expected = json_decode((string) file_get_contents(__DIR__.'/../../resources/contract/openapi.json'), true);
    $response = $this->get('/openapi.json')->assertOk();
    expect($response->json('openapi'))->toBe($expected['openapi'])
        ->and(array_keys($response->json('paths')))->toBe(array_keys($expected['paths']));
});

it('echoes a valid X-Request-Id and replaces an oversized one', function () {
    $this->get('/api/v1/nope', ['X-Request-Id' => 'req-123'])->assertHeader('X-Request-Id', 'req-123');
    $generated = $this->get('/api/v1/nope', ['X-Request-Id' => str_repeat('a', 129)])->headers->get('X-Request-Id');
    expect($generated)->toMatch('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/');
});

it('continues a valid W3C trace and starts a new one otherwise', function () {
    $trace = '4bf92f3577b34da6a3ce929d0e0e4736';
    $kept = $this->get('/api/v1/nope', ['traceparent' => "00-{$trace}-00f067aa0ba902b7-01"])->headers->get('traceparent');
    expect($kept)->toMatch("/^00-{$trace}-[0-9a-f]{16}-01$/");

    $zero = '00-'.str_repeat('0', 32).'-00f067aa0ba902b7-01';
    $fresh = $this->get('/api/v1/nope', ['traceparent' => $zero])->headers->get('traceparent');
    expect($fresh)->toMatch('/^00-[0-9a-f]{32}-[0-9a-f]{16}-01$/')
        ->and(substr((string) $fresh, 3, 32))->not->toBe(str_repeat('0', 32));
});

it('answers an unknown path with a not-found problem carrying the trace id', function () {
    $response = $this->get('/api/v1/nope')->assertNotFound()
        ->assertHeader('Content-Type', 'application/problem+json')
        ->assertHeader('Content-Language', 'en');
    $traceId = substr((string) $response->headers->get('traceparent'), 3, 32);
    expect($response->json())->toBe([
        'type' => 'https://github.com/Trysac/r1-aforo-spec/blob/main/docs/problems.md#not-found',
        'title' => 'Resource not found',
        'status' => 404,
        'code' => 'not-found',
        'instance' => '/api/v1/nope',
        'traceId' => $traceId,
    ]);
});

it('answers a known path with a wrong method with 405 and Allow', function () {
    $this->delete('/api/v1/me')->assertStatus(405)
        ->assertHeader('Allow', 'GET')
        ->assertHeader('Content-Type', 'application/problem+json')
        ->assertJsonPath('code', 'method-not-allowed');
    $this->put('/api/v1/auth/login')->assertStatus(405)->assertHeader('Allow', 'POST');
});

it('rejects bodies over 64 KiB with payload-too-large', function () {
    $body = json_encode(['email' => str_repeat('a', 70_000).'@x.example', 'password' => 'x']);
    $this->call('POST', '/api/v1/auth/login', server: ['CONTENT_TYPE' => 'application/json'], content: $body)
        ->assertStatus(413)
        ->assertHeader('Content-Type', 'application/problem+json')
        ->assertJsonPath('code', 'payload-too-large');
});
