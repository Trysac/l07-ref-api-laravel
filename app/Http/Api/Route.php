<?php

declare(strict_types=1);

namespace App\Http\Api;

/** One matched OpenAPI operation. */
final readonly class Route
{
    /** @param  array<string, string>  $params */
    public function __construct(
        public string $operationId,
        public string $template,
        public array $params,
        public bool $authenticated,
        public bool $testOnly,
    ) {}
}
