<?php

declare(strict_types=1);

namespace App\Application\Ports;

interface SecretSealer
{
    public function seal(string $secret): string;

    public function open(string $sealed): string;
}
