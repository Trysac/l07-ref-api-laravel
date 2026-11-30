<?php

declare(strict_types=1);

namespace App\Application\Errors;

/**
 * One field error: a JSON pointer and the key of its localised message (RN-14).
 */
final readonly class FieldError
{
    public function __construct(
        public string $field,
        public string $key,
    ) {}
}
