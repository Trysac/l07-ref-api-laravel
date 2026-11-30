<?php

declare(strict_types=1);

namespace App\Application\Ports;

use DateTimeImmutable;

interface Clock
{
    public function now(): DateTimeImmutable;

    /** Seconds on a clock that never goes backwards, shared by every process of one database. */
    public function monotonic(): float;
}
