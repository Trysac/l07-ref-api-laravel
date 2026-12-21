<?php

declare(strict_types=1);

namespace App\Application;

use Closure;

/**
 * A few Prometheus counters; rendered by the HTTP adapter.
 *
 * On MySQL (ADR 0009) a unit starts with no counters loaded: {@see self::inc()} only records the
 * increments ({@see self::deltas()}), which the store adds after the commit, and {@see self::all()}
 * loads the stored values when `/metrics` asks for them.
 */
final class Metrics
{
    /** @var array<string, array{name: string, labels: array<string, string>, value: int}> */
    private array $counters = [];

    /** @var array<string, array{name: string, labels: array<string, string>, value: int}> */
    private array $deltas = [];

    /** @param  (Closure(): array<string, array{name: string, labels: array<string, string>, value: int}>)|null  $loader */
    public function __construct(private ?Closure $loader = null) {}

    /** @param  array<string, string>  $labels */
    public function inc(string $name, array $labels = [], int $by = 1): void
    {
        ksort($labels, SORT_STRING);
        $key = $name.'|'.json_encode($labels);
        foreach (['counters', 'deltas'] as $bucket) {
            $this->{$bucket}[$key] ??= ['name' => $name, 'labels' => $labels, 'value' => 0];
            $this->{$bucket}[$key]['value'] += $by;
        }
    }

    /** @return array<string, array{name: string, labels: array<string, string>, value: int}> */
    public function all(): array
    {
        if ($this->loader !== null) {
            $stored = ($this->loader)();
            $this->loader = null;
            foreach ($this->deltas as $key => $delta) {
                $stored[$key] ??= ['name' => $delta['name'], 'labels' => $delta['labels'], 'value' => 0];
                $stored[$key]['value'] += $delta['value'];
            }
            $this->counters = $stored;
        }

        return $this->counters;
    }

    /** @return array<string, array{name: string, labels: array<string, string>, value: int}> increments of this unit */
    public function deltas(): array
    {
        return $this->deltas;
    }

    /** @return array{counters: array<string, array{name: string, labels: array<string, string>, value: int}>} */
    public function __serialize(): array
    {
        return ['counters' => $this->all()];
    }

    /** @param  array<string, mixed>  $data */
    public function __unserialize(array $data): void
    {
        $counters = is_array($data['counters'] ?? null) ? $data['counters'] : [];
        /** @var array<string, array{name: string, labels: array<string, string>, value: int}> $counters */
        $this->counters = $counters;
        $this->deltas = [];
        $this->loader = null;
    }
}
