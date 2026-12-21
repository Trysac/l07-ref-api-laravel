<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use RuntimeException;
use Throwable;

/**
 * A row this unit read changed (or a unique key was taken) before the unit wrote it (ADR 0009).
 * The MySQL repository reruns the whole unit from fresh reads.
 */
final class ConcurrencyConflict extends RuntimeException
{
    public function __construct(string $message, ?Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }

    public function isActiveKey(): bool
    {
        return str_contains($this->getMessage(), 'active_key');
    }
}
