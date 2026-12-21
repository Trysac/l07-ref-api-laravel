<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use App\Application\Metrics;
use App\Application\Store;
use App\Application\Table;

/**
 * Everything one Aforo instance keeps between requests (ADR 0006): one serialized snapshot.
 */
final class AppState
{
    /**
     * @param  Table<array{0: float, 1: int}>  $limiters  "limiter|key" => window start and hits used
     */
    public function __construct(
        public Store $store,
        public Metrics $metrics,
        public string $jwtPem,
        public string $kid,
        public string $hmacKey,
        public string $boxKey,
        public string $seedPasswordHash,
        public int $idLast = 0,
        public Table $limiters = new Table,
    ) {}

    /** @return array<string, mixed> */
    public function __serialize(): array
    {
        return get_object_vars($this);
    }

    /**
     * Also reads snapshots from before ADR 0009, whose limiters were `name => [key => window]`.
     *
     * @param  array<string, mixed>  $data
     */
    public function __unserialize(array $data): void
    {
        $limiters = $data['limiters'] ?? [];
        unset($data['limiters']);
        foreach ($data as $name => $value) {
            $this->{$name} = $value;
        }
        if (! $limiters instanceof Table) {
            $rows = [];
            foreach (is_array($limiters) ? $limiters : [] as $name => $windows) {
                foreach (is_array($windows) ? $windows : [] as $key => $window) {
                    $rows[$name.'|'.$key] = $window;
                }
            }
            $limiters = new Table($rows);
        }
        $this->limiters = $limiters;
    }
}
