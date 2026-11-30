<?php

declare(strict_types=1);

namespace App\Application\Ports;

interface UrlPolicy
{
    /** Whether a webhook may target this URL (SSRF guard, spec §3.9). */
    public function allowed(string $url): bool;
}
