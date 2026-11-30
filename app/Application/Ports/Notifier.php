<?php

declare(strict_types=1);

namespace App\Application\Ports;

interface Notifier
{
    /** Tells the webhook dispatcher that a delivery may be due. */
    public function wake(): void;
}
