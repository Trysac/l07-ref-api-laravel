<?php

declare(strict_types=1);

namespace App\Http\Api;

use App\Application\Aforo;
use App\Application\Errors\ProblemError;
use App\Application\Request\Body;
use App\Application\Request\Context;
use App\Application\Request\Reply;
use App\Http\RateLimit\RateLimiter;
use App\Infrastructure\Persistence\AppState;
use App\Infrastructure\Runtime\AforoRuntime;
use App\Infrastructure\Telemetry\OtlpTraceExporter;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * The request pipeline of spec §3.1: size limit, routing, IP limits, authentication, user
 * limits, dispatch, problem rendering and correlation headers.
 */
final class ApiKernel
{
    public const MAX_BODY = 65_536;

    private const OPS = ['healthz', 'readyz', 'metrics', 'getOpenApi', 'getJwks'];

    /** Limits keyed by client IP (spec §3.5). */
    private const IP_LIMITS = ['login' => 'login', 'register' => 'register', 'refreshToken' => 'refresh'];

    /** Seconds a due delivery may wait before `/readyz` reports the outbox as degraded. */
    private const OUTBOX_LAG = 60;

    private static ?Router $router = null;

    /** The matched route template, for the trace span name. */
    private string $template = 'unmatched';

    public function __construct(private readonly AforoRuntime $runtime) {}

    public function handle(Request $request): Response
    {
        $startNs = (int) (microtime(true) * 1e9);
        $requestId = self::requestId($request->headers->get('X-Request-Id'));
        [$traceId, $traceparent] = self::trace($request->headers->get('traceparent'));
        $headers = [];
        foreach ($request->headers->all() as $name => $values) {
            $headers[strtolower((string) $name)] = (string) ($values[0] ?? '');
        }
        $query = array_filter($request->query->all(), 'is_string');
        $ctx = new Context($traceId, null, $query, $headers, $this->clientIp($request), $request->getPathInfo());

        try {
            $reply = $this->runtime->run(
                fn (Aforo $aforo, AppState $state): Reply => $this->process($request, $ctx, $aforo, $state),
                in_array($request->getMethod(), ['GET', 'HEAD'], true),
            );
        } catch (ProblemError $error) { // raised by the store itself, e.g. the MySQL active_key index (ADR 0002)
            $reply = self::problem($error, $ctx);
        } catch (Throwable $error) {
            report($error);
            $reply = self::problem(new ProblemError('internal-error'), $ctx);
        }

        $reply->headers['X-Request-Id'] = $requestId;
        $reply->headers['traceparent'] = $traceparent;
        $reply->headers['X-Content-Type-Options'] = 'nosniff';
        $this->exportSpan($request, $traceparent, $startNs, $reply->status);

        return self::toResponse($reply);
    }

    /** One OTLP server span per request when OTEL_EXPORTER_OTLP_ENDPOINT is set (docker phase D5). */
    private function exportSpan(Request $request, string $traceparent, int $startNs, int $status): void
    {
        $endpoint = (string) config('aforo.otel_endpoint');
        if ($endpoint === '') {
            return;
        }
        [, $traceId, $spanId] = explode('-', $traceparent);
        $sent = (string) $request->headers->get('traceparent', '');
        $parent = preg_match('/^00-'.$traceId.'-([0-9a-f]{16})-/', $sent, $m) === 1 ? $m[1] : null;
        $exporter = new OtlpTraceExporter($endpoint, (string) config('aforo.otel_service'));
        $payload = $exporter->payload($traceId, $spanId, $parent, $request->getMethod().' '.$this->template, $startNs, (int) (microtime(true) * 1e9), $status, [
            'http.request.method' => $request->getMethod(), 'http.route' => $this->template,
            'url.path' => $request->getPathInfo(), 'http.response.status_code' => $status,
        ]);
        app()->terminating(static fn () => $exporter->send($payload));
    }

    private function process(Request $request, Context $ctx, Aforo $aforo, AppState $state): Reply
    {
        $limiters = $this->limiters();
        $limitHeaders = [];
        $template = 'unmatched';
        try {
            $route = $this->route($request, $ctx->path);
            $template = $this->template = $route->template;
            $raw = $request->getContent();
            if (strlen($raw) > self::MAX_BODY) {
                throw new ProblemError('payload-too-large');
            }
            if (isset(self::IP_LIMITS[$route->operationId])) {
                $limitHeaders = self::limit($state, [[$limiters[self::IP_LIMITS[$route->operationId]], $ctx->clientIp]]);
            }
            if ($route->authenticated) {
                $ctx->userId = $aforo->authenticate($ctx->header('authorization'))->id;
                $checks = [[$limiters['user'], $ctx->userId]];
                if ($route->operationId === 'addMember') {
                    $checks[] = [$limiters['invite'], $ctx->userId];
                }
                $limitHeaders = self::limit($state, $checks);
            }
            $reply = in_array($route->operationId, self::OPS, true)
                ? $this->operational($route->operationId, $aforo)
                : $aforo->{$route->operationId}($ctx, new Body($raw, AforoRuntime::validator()), $route->params);
            if ($route->operationId === 'testReset') {
                array_map(static fn (RateLimiter $l) => $l->clear(), $limiters);
                $state->limiters->clear();
            }
        } catch (ProblemError $error) {
            $reply = self::problem($error, $ctx);
        }
        assert($reply instanceof Reply);
        $reply->headers = $limitHeaders + $reply->headers;
        foreach ($limiters as $name => $limiter) {
            foreach ($limiter->windows() as $key => $window) {
                $state->limiters[$name.'|'.$key] = $window;
            }
        }
        $aforo->metrics->inc('aforo_http_requests_total', [
            'method' => $request->getMethod(),
            'route' => $template,
            'status' => (string) $reply->status,
        ]);

        return $reply;
    }

    private function route(Request $request, string $path): Route
    {
        if (Router::isTestPath($path) && ! $this->runtime->testMode) {
            throw ProblemError::notFound();
        }
        $match = (self::$router ??= new Router(AforoRuntime::openapi()))->match($request->getMethod(), $path);
        if ($match === null) {
            throw ProblemError::notFound();
        }
        if (is_array($match)) {
            throw new ProblemError('method-not-allowed', null, [], ['Allow' => implode(', ', $match)]);
        }

        return $match;
    }

    private function operational(string $operation, Aforo $aforo): Reply
    {
        return match ($operation) {
            'healthz' => new Reply(200, ['status' => 'ok']),
            'readyz' => $this->readiness($aforo),
            'metrics' => new Reply(200, null, [], Prometheus::render($aforo->metrics), Prometheus::CONTENT_TYPE),
            'getOpenApi' => new Reply(200, null, [], (string) file_get_contents(AforoRuntime::contractPath('openapi.json'))),
            default => new Reply(200, $aforo->issuer()->jwks()),
        };
    }

    private function readiness(Aforo $aforo): Reply
    {
        $late = microtime(true) - self::OUTBOX_LAG;
        foreach ($aforo->store->deliveries->where('status', 'pending') as $delivery) {
            if ($delivery->status === 'pending' && ! $delivery->inFlight && $delivery->dueMonotonic < $late) {
                return new Reply(503, ['status' => 'degraded', 'checks' => ['store' => 'ok', 'outbox' => 'lagging']]);
            }
        }

        return new Reply(200, ['status' => 'ok', 'checks' => ['store' => 'ok', 'outbox' => 'ok']]);
    }

    /**
     * Limiters start empty: {@see self::limit()} restores only the windows a request hits, so a
     * unit reads one stored window per policy instead of all of them (ADR 0009).
     *
     * @return array<string, RateLimiter>
     */
    private function limiters(): array
    {
        $now = static fn (): float => microtime(true);
        $limiters = [
            'user' => new RateLimiter('user', 120, 60, $now),
            'login' => new RateLimiter('login', 10, 60, $now),
            'register' => new RateLimiter('register', 10, 60, $now),
            'refresh' => new RateLimiter('refresh', 30, 60, $now),
            'invite' => new RateLimiter('invite', 20, 600, $now),
        ];

        return $limiters;
    }

    /**
     * Applies every policy of a request and merges their headers (spec §3.5).
     *
     * @param  list<array{0: RateLimiter, 1: string}>  $checks
     * @return array<string, string>
     */
    private static function limit(AppState $state, array $checks): array
    {
        $policies = [];
        $states = [];
        $retryAfter = null;
        foreach ($checks as [$limiter, $key]) {
            $window = $state->limiters[$limiter->name.'|'.$key] ?? null;
            $limiter->restore($window === null ? [] : [$key => $window]);
            $decision = $limiter->hit($key);
            $policies[] = $decision->headers['RateLimit-Policy'];
            $states[] = $decision->headers['RateLimit'];
            if (! $decision->allowed) {
                $retryAfter = max($retryAfter ?? 0, $decision->resetSeconds);
            }
        }
        $headers = ['RateLimit-Policy' => implode(', ', $policies), 'RateLimit' => implode(', ', $states)];
        if ($retryAfter !== null) {
            throw new ProblemError('rate-limited', null, [], $headers + ['Retry-After' => (string) $retryAfter]);
        }

        return $headers;
    }

    private static function problem(ProblemError $error, Context $ctx): Reply
    {
        $renderer = AforoRuntime::problems();
        $body = $renderer->render($error, $ctx);
        $headers = ['Content-Language' => $renderer->language($ctx)];
        if ($body['status'] === 401) {
            $headers['WWW-Authenticate'] = 'Bearer';
        }

        return new Reply((int) $body['status'], $body, $headers + $error->headers, null, 'application/problem+json');
    }

    private static function toResponse(Reply $reply): Response
    {
        $headers = $reply->headers;
        $content = '';
        if ($reply->raw !== null) {
            $content = $reply->raw;
            $headers['Content-Type'] = $reply->mediaType;
        } elseif ($reply->status !== 204 && $reply->status !== 304 && $reply->body !== null) {
            $content = Aforo::json($reply->body);
            $headers['Content-Type'] = $reply->mediaType;
        }

        return new ApiResponse($content, $reply->status, $headers);
    }

    private function clientIp(Request $request): string
    {
        $peer = $request->server->getString('REMOTE_ADDR', 'unknown');
        $trusted = array_values(array_filter(array_map('trim', explode(',', (string) config('aforo.trusted_proxies')))));
        $forwarded = $request->headers->get('X-Forwarded-For');
        if (! in_array($peer, $trusted, true) || $forwarded === null) {
            return $peer;
        }
        $hops = array_values(array_filter(array_map('trim', explode(',', $forwarded))));
        for ($i = count($hops) - 1; $i >= 0; $i--) {
            if (! in_array($hops[$i], $trusted, true)) {
                return $hops[$i];
            }
        }

        return $hops[0] ?? $peer;
    }

    private static function requestId(?string $sent): string
    {
        if ($sent !== null && $sent !== '' && strlen($sent) <= 128) {
            return $sent;
        }
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0F) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3F) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }

    /** @return array{0: string, 1: string} trace id and the response `traceparent` */
    private static function trace(?string $sent): array
    {
        $trace = null;
        if ($sent !== null && preg_match('/^([0-9a-f]{2})-([0-9a-f]{32})-([0-9a-f]{16})-([0-9a-f]{2})$/', trim($sent), $m) === 1
            && $m[1] !== 'ff' && $m[2] !== str_repeat('0', 32) && $m[3] !== str_repeat('0', 16)) {
            $trace = $m[2];
        }
        $trace ??= bin2hex(random_bytes(16));

        return [$trace, '00-'.$trace.'-'.bin2hex(random_bytes(8)).'-01'];
    }
}
