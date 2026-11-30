<?php

declare(strict_types=1);

namespace App\Http\Api;

use App\Application\Metrics;

/** Prometheus text exposition format 0.0.4. */
final class Prometheus
{
    public const CONTENT_TYPE = 'text/plain; version=0.0.4; charset=utf-8';

    public static function render(Metrics $metrics): string
    {
        $byName = [];
        foreach ($metrics->counters as $counter) {
            $byName[$counter['name']][] = $counter;
        }
        ksort($byName, SORT_STRING);
        $out = '';
        foreach ($byName as $name => $counters) {
            $out .= "# TYPE {$name} counter\n";
            foreach ($counters as $counter) {
                $labels = [];
                foreach ($counter['labels'] as $key => $value) {
                    $labels[] = $key.'="'.addcslashes($value, "\\\"\n").'"';
                }
                $out .= $name.($labels === [] ? '' : '{'.implode(',', $labels).'}').' '.$counter['value']."\n";
            }
        }

        return $out;
    }
}
