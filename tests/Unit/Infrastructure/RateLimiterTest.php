<?php

declare(strict_types=1);

use App\Http\RateLimit\RateLimiter;

it('allows the quota per fixed window and then denies with Retry-After', function () {
    $now = 100.0;
    $limiter = new RateLimiter('login', 2, 60, function () use (&$now): float {
        return $now;
    });

    $first = $limiter->hit('1.2.3.4');
    expect($first->allowed)->toBeTrue()
        ->and($first->remaining)->toBe(1)
        ->and($first->headers)->toBe([
            'RateLimit-Policy' => '"login";q=2;w=60',
            'RateLimit' => '"login";r=1;t=60',
        ]);

    $now = 110.5;
    $limiter->hit('1.2.3.4');
    $denied = $limiter->hit('1.2.3.4');
    expect($denied->allowed)->toBeFalse()
        ->and($denied->remaining)->toBe(0)
        ->and($denied->resetSeconds)->toBe(50)
        ->and($denied->headers['Retry-After'])->toBe('50')
        ->and($limiter->hit('5.6.7.8')->allowed)->toBeTrue();

    $now = 160.0;
    expect($limiter->hit('1.2.3.4')->allowed)->toBeTrue();
});

it('forgets every window on clear', function () {
    $limiter = new RateLimiter('user', 1, 60, fn (): float => 0.0);
    $limiter->hit('u');
    expect($limiter->hit('u')->allowed)->toBeFalse();
    $limiter->clear();
    expect($limiter->hit('u')->allowed)->toBeTrue();
});
