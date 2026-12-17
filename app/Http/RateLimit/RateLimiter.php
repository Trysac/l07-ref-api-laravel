<?php

declare(strict_types=1);

namespace App\Http\RateLimit;

use Closure;

/**
 * Fixed-window rate limits measured in real elapsed time (spec §3.5), with the
 * `RateLimit-Policy` and `RateLimit` headers of draft-ietf-httpapi-ratelimit-headers.
 */
final class RateLimiter
{
    private Closure $now;

    /** @var array<string, array{0: float, 1: int}> key => window start and hits used */
    private array $windows = [];

    /**
     * @param  callable(): float  $now  monotonic seconds
     */
    public function __construct(
        public readonly string $name,
        public readonly int $quota,
        public readonly int $window,
        callable $now,
    ) {
        $this->now = Closure::fromCallable($now);
    }

    public function hit(string $key): RateLimitDecision
    {
        $current = ($this->now)();
        [$started, $used] = $this->windows[$key] ?? [$current, 0];
        if ($current - $started >= $this->window) {
            $started = $current;
            $used = 0;
        }
        $allowed = $used < $this->quota;
        if ($allowed) {
            $used++;
        }
        $this->windows[$key] = [$started, $used];

        $reset = max(1, (int) ceil($this->window - ($current - $started)));
        $remaining = max(0, $this->quota - $used);
        $headers = [
            'RateLimit-Policy' => sprintf('"%s";q=%d;w=%d', $this->name, $this->quota, $this->window),
            'RateLimit' => sprintf('"%s";r=%d;t=%d', $this->name, $remaining, $reset),
        ];
        if (! $allowed) {
            $headers['Retry-After'] = (string) $reset;
        }

        return new RateLimitDecision($allowed, $remaining, $reset, $headers);
    }

    /**
     * The open windows; elapsed ones are dropped so the stored state stays bounded (docker phase D7).
     *
     * @return array<string, array{0: float, 1: int}>
     */
    public function windows(): array
    {
        $current = ($this->now)();

        return array_filter($this->windows, fn (array $w): bool => $current - $w[0] < $this->window);
    }

    /** @param  array<string, array{0: float, 1: int}>  $windows */
    public function restore(array $windows): void
    {
        $this->windows = $windows;
    }

    public function clear(): void
    {
        $this->windows = [];
    }
}
