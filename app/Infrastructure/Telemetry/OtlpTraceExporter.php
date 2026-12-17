<?php

declare(strict_types=1);

namespace App\Infrastructure\Telemetry;

use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use Throwable;

/**
 * Minimal OTLP/HTTP (JSON) exporter for one server span per request (docker phase D5).
 *
 * Off unless OTEL_EXPORTER_OTLP_ENDPOINT is set. The span reuses the request's W3C trace id and
 * the span id sent back in `traceparent`; it is posted after the response (Laravel
 * `terminating`) with a 1 s timeout, and any failure is dropped: tracing never fails a request.
 * No SDK: the official one needs the `opentelemetry` PECL extension for auto-instrumentation.
 */
final class OtlpTraceExporter
{
    private readonly ClientInterface $http;

    public function __construct(private readonly string $endpoint, private readonly string $service, ?ClientInterface $http = null)
    {
        $this->http = $http ?? new Client(['timeout' => 1, 'connect_timeout' => 1, 'http_errors' => false, 'allow_redirects' => false]);
    }

    /**
     * @param  array<string, string|int>  $attributes
     * @return array<string, mixed> the OTLP JSON body
     */
    public function payload(string $traceId, string $spanId, ?string $parentId, string $name, int $startNs, int $endNs, int $status, array $attributes): array
    {
        $attrs = [];
        foreach ($attributes as $key => $value) {
            $attrs[] = ['key' => $key, 'value' => is_int($value) ? ['intValue' => (string) $value] : ['stringValue' => $value]];
        }
        $span = [
            'traceId' => $traceId, 'spanId' => $spanId, 'name' => $name, 'kind' => 2,
            'startTimeUnixNano' => (string) $startNs, 'endTimeUnixNano' => (string) $endNs,
            'attributes' => $attrs, 'status' => ['code' => $status >= 500 ? 2 : 0],
        ];
        if ($parentId !== null) {
            $span['parentSpanId'] = $parentId;
        }

        return ['resourceSpans' => [[
            'resource' => ['attributes' => [['key' => 'service.name', 'value' => ['stringValue' => $this->service]]]],
            'scopeSpans' => [['scope' => ['name' => 'aforo-l07'], 'spans' => [$span]]],
        ]]];
    }

    /** @param  array<string, mixed>  $payload */
    public function send(array $payload): void
    {
        try {
            $this->http->request('POST', rtrim($this->endpoint, '/').'/v1/traces', ['json' => $payload]);
        } catch (Throwable) {
            // Best effort: a missing collector must not affect the API.
        }
    }
}
