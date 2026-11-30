<?php

declare(strict_types=1);

namespace App\Infrastructure\Ids;

use App\Application\Ports\IdGenerator;
use Closure;

/**
 * Time-ordered UUIDv7 ids, strictly increasing within the generator (spec §3.3, §3.8).
 *
 * The 48-bit millisecond stamp and the 12-bit counter form one 60-bit sequence value that
 * never goes backwards, even when the clock does.
 */
final class Uuid7Generator implements IdGenerator
{
    private Closure $millis;

    /**
     * @param  int  $last  the last sequence value handed out (persisted between requests)
     * @param  callable(): int  $millis  the current Unix time in milliseconds
     */
    public function __construct(private int $last, callable $millis)
    {
        $this->millis = Closure::fromCallable($millis);
    }

    public function next(): string
    {
        $candidate = ($this->millis)() << 12;
        $this->last = max($candidate, $this->last + 1);
        $stamp = $this->last;

        $millis = $stamp >> 12;
        $counter = $stamp & 0xFFF;
        $random = random_bytes(8);
        $random[0] = chr((ord($random[0]) & 0x3F) | 0x80);

        $hex = sprintf('%012x', $millis).sprintf('7%03x', $counter).bin2hex($random);

        return substr($hex, 0, 8).'-'.substr($hex, 8, 4).'-'.substr($hex, 12, 4).'-'
            .substr($hex, 16, 4).'-'.substr($hex, 20, 12);
    }

    public function last(): int
    {
        return $this->last;
    }
}
