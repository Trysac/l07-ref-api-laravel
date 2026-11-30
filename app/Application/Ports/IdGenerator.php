<?php

declare(strict_types=1);

namespace App\Application\Ports;

interface IdGenerator
{
    /** A new UUIDv7, greater than every id generated before it. */
    public function next(): string;
}
