<?php

declare(strict_types=1);

namespace App\Domain;

/**
 * Strong entity tags derived from the resource id and its version (RN-09).
 */
final class Etag
{
    public static function of(string $id, int $version): string
    {
        return '"'.substr(hash('sha256', $id.':'.$version), 0, 16).'"';
    }
}
