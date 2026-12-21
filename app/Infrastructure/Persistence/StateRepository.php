<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use Closure;

/**
 * Where the {@see AppState} snapshot lives (ADR 0006): SQLite for local-lite, MySQL 8.4 for the
 * compose stack (ADR 0008). Every unit of work runs under one write lock.
 */
interface StateRepository
{
    /** Creates the schema when missing (forward-only). */
    public function prepare(): void;

    /**
     * Runs $work with the current state (null when none exists yet) under the write lock and
     * saves the state it returns. `$readOnly` units (GET) take no entity row locks on MySQL.
     *
     * @template T
     *
     * @param  Closure(?AppState): array{0: AppState, 1: T}  $work
     * @return T
     */
    public function transaction(Closure $work, bool $readOnly = false): mixed;
}
