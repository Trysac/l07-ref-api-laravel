<?php

declare(strict_types=1);

namespace App\Infrastructure\Time;

use App\Application\Ports\Clock;
use DateTimeImmutable;
use DateTimeZone;

/**
 * Business time is `AFORO_CLOCK_FIXED` when set, else the system clock (UTC, millisecond precision).
 * Rate limits and webhook timing always use real elapsed time (spec §3.5, §4).
 */
final readonly class AppClock implements Clock
{
    private ?DateTimeImmutable $fixed;

    public function __construct(?string $fixed)
    {
        $this->fixed = $fixed === null || $fixed === ''
            ? null
            : (new DateTimeImmutable($fixed))->setTimezone(new DateTimeZone('UTC'));
    }

    public function now(): DateTimeImmutable
    {
        if ($this->fixed !== null) {
            return $this->fixed;
        }
        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));

        return $now->setTime((int) $now->format('H'), (int) $now->format('i'), (int) $now->format('s'), intdiv((int) $now->format('u'), 1000) * 1000);
    }

    public function monotonic(): float
    {
        return microtime(true);
    }
}
