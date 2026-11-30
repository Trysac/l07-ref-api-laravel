<?php

declare(strict_types=1);

namespace App\Http\Api;

use Symfony\Component\HttpFoundation\Response;

/** A response whose headers are exactly what the API sets. */
final class ApiResponse extends Response
{
    /** @param  array<string, string>  $headers */
    public function __construct(string $content = '', int $status = 200, array $headers = [])
    {
        parent::__construct($content, $status);
        $this->headers = new ApiHeaderBag($headers);
    }
}
