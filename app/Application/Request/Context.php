<?php

declare(strict_types=1);

namespace App\Application\Request;

/**
 * Per-request facts the use cases need.
 */
final class Context
{
    /**
     * @param  array<string, string>  $query
     * @param  array<string, string>  $headers  lower-cased names
     */
    public function __construct(
        public readonly string $traceId,
        public ?string $userId = null,
        public readonly array $query = [],
        public readonly array $headers = [],
        public readonly string $clientIp = 'unknown',
        public readonly string $path = '',
    ) {}

    public function header(string $name): ?string
    {
        return $this->headers[strtolower($name)] ?? null;
    }

    public function user(): string
    {
        return (string) $this->userId;
    }
}
