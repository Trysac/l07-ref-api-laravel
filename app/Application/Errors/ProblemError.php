<?php

declare(strict_types=1);

namespace App\Application\Errors;

use RuntimeException;

/**
 * Raised by use cases; the HTTP adapter renders it as `application/problem+json`.
 */
final class ProblemError extends RuntimeException
{
    /**
     * @param  list<FieldError>  $errors
     * @param  array<string, string>  $headers
     */
    public function __construct(
        public readonly string $problem,
        public readonly ?string $detail = null,
        public readonly array $errors = [],
        public readonly array $headers = [],
    ) {
        parent::__construct($problem);
    }

    public static function notFound(): self
    {
        return new self('not-found');
    }

    public static function forbidden(): self
    {
        return new self('forbidden');
    }

    public static function invalid(string $field, string $key): self
    {
        return new self('validation-failed', errors: [new FieldError($field, $key)]);
    }

    public static function malformed(string $param, string $key = 'invalid'): self
    {
        return new self('malformed-request', errors: [new FieldError($param, $key)]);
    }
}
