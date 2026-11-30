<?php

declare(strict_types=1);

namespace App\Application\Request;

/**
 * What a use case answers; the HTTP adapter serializes it.
 */
final class Reply
{
    /**
     * @param  array<string, string>  $headers
     */
    public function __construct(
        public int $status,
        public mixed $body = null,
        public array $headers = [],
        public ?string $raw = null,
        public string $mediaType = 'application/json',
    ) {}
}
