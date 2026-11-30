<?php

declare(strict_types=1);

namespace App\Application\Ports;

use App\Application\Errors\FieldError;

interface Validator
{
    /** @return list<FieldError> */
    public function errors(string $schema, mixed $instance): array;
}
