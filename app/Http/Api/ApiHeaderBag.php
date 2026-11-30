<?php

declare(strict_types=1);

namespace App\Http\Api;

use Symfony\Component\HttpFoundation\ResponseHeaderBag;

/** Keeps an explicit `Cache-Control` exactly as set (Symfony appends `private` otherwise). */
final class ApiHeaderBag extends ResponseHeaderBag
{
    protected function computeCacheControlValue(): string
    {
        return $this->cacheControl === [] ? parent::computeCacheControlValue() : $this->getCacheControlHeader();
    }
}
