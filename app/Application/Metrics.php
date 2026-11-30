<?php

declare(strict_types=1);

namespace App\Application;

/**
 * A few Prometheus counters; rendered by the HTTP adapter.
 */
final class Metrics
{
    /** @var array<string, array{name: string, labels: array<string, string>, value: int}> */
    public array $counters = [];

    /** @param  array<string, string>  $labels */
    public function inc(string $name, array $labels = []): void
    {
        ksort($labels, SORT_STRING);
        $key = $name.'|'.json_encode($labels);
        $this->counters[$key] ??= ['name' => $name, 'labels' => $labels, 'value' => 0];
        $this->counters[$key]['value']++;
    }
}
