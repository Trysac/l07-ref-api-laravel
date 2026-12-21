<?php

declare(strict_types=1);

use App\Application\Model\AuditEntry;
use App\Application\Model\IdempotencyRecord;
use App\Application\Model\RefreshToken;
use App\Application\Store;
use App\Http\RateLimit\RateLimiter;
use App\Infrastructure\Persistence\SnapshotRepository;
use App\Infrastructure\Runtime\AforoRuntime;
use App\Infrastructure\Telemetry\OtlpTraceExporter;

// Docker phase (odd/tasks/docker-phase.md): the parts that run without a container.

function runtimeFor(bool $testMode, string $addr, bool $bindAny): AforoRuntime
{
    return new AforoRuntime(new SnapshotRepository(':memory:'), $testMode, null, null, null, $addr, $bindAny);
}

it('serves test mode on loopback only unless AFORO_TEST_BIND_ANY opts in (D2)', function () {
    expect(AforoRuntime::isLoopback('127.0.0.1'))->toBeTrue()
        ->and(AforoRuntime::isLoopback('[::1]'))->toBeTrue()
        ->and(AforoRuntime::isLoopback('localhost'))->toBeTrue()
        ->and(AforoRuntime::isLoopback('0.0.0.0'))->toBeFalse()
        ->and(AforoRuntime::isLoopback('10.0.0.5'))->toBeFalse();

    runtimeFor(true, '127.0.0.1', false)->assertConfigured();
    runtimeFor(true, '0.0.0.0', true)->assertConfigured();
    expect(fn () => runtimeFor(true, '0.0.0.0', false)->assertConfigured())
        ->toThrow(RuntimeException::class, 'AFORO_TEST_BIND_ANY');
});

it('prunes expired idempotency records, refresh tokens and old audit entries (D7)', function () {
    $now = at('2027-03-01T12:00:00Z');
    $store = new Store;
    $store->idempotency['u|old'] = new IdempotencyRecord('h', 201, [], [], at('2027-03-01T11:59:59Z'));
    $store->idempotency['u|new'] = new IdempotencyRecord('h', 201, [], [], at('2027-03-02T11:00:00Z'));
    $store->refreshTokens['a'] = new RefreshToken('u', 'fam-gone', at('2027-02-28T00:00:00Z'));
    $store->refreshTokens['b'] = new RefreshToken('u', 'fam-live', at('2027-03-10T00:00:00Z'));
    $store->revokedFamilies['fam-gone'] = true;
    $store->revokedFamilies['fam-live'] = true;
    $store->audit[] = new AuditEntry('a1', 'o', at('2026-01-01T00:00:00Z'), null, 'x', 'event', 'e', [], 't', 1);
    $store->audit[] = new AuditEntry('a2', 'o', at('2027-02-01T00:00:00Z'), null, 'x', 'event', 'e', [], 't', 2);

    expect($store->prune($now, 365))->toBe(['idempotency' => 1, 'refreshTokens' => 1, 'revokedFamilies' => 1, 'audit' => 1])
        ->and(array_keys($store->idempotency->all()))->toBe(['u|new'])
        ->and(array_keys($store->refreshTokens->all()))->toBe(['b'])
        ->and($store->revokedFamilies->all())->toBe(['fam-live' => true])
        ->and(array_keys($store->audit->all()))->toBe(['a2']);

    expect($store->prune($now, 0)['audit'])->toBe(0); // 0 keeps the audit log whole
});

it('stores only the open rate-limit windows (D7)', function () {
    $now = 100.0;
    $limiter = new RateLimiter('user', 5, 60, function () use (&$now): float {
        return $now;
    });
    $limiter->hit('old');
    $now = 150.0;
    $limiter->hit('new');
    expect(array_keys($limiter->windows()))->toBe(['old', 'new']);
    $now = 161.0;
    expect(array_keys($limiter->windows()))->toBe(['new']);
});

it('builds one OTLP/JSON server span with the request trace id (D5)', function () {
    $exporter = new OtlpTraceExporter('http://jaeger:4318', 'aforo-l07');
    $body = $exporter->payload(str_repeat('a', 32), str_repeat('b', 16), str_repeat('c', 16), 'GET /healthz', 1_000, 2_000, 503, ['http.response.status_code' => 503, 'http.route' => '/healthz']);
    $resource = $body['resourceSpans'][0];
    $span = $resource['scopeSpans'][0]['spans'][0];

    expect($resource['resource']['attributes'][0]['value']['stringValue'])->toBe('aforo-l07')
        ->and($span['traceId'])->toBe(str_repeat('a', 32))
        ->and($span['parentSpanId'])->toBe(str_repeat('c', 16))
        ->and($span['kind'])->toBe(2)
        ->and($span['status']['code'])->toBe(2)
        ->and($span['attributes'][0])->toBe(['key' => 'http.response.status_code', 'value' => ['intValue' => '503']]);
});
