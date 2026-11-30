<?php

declare(strict_types=1);

namespace App\Domain;

use DateInterval;
use DateTimeImmutable;

/**
 * Pure booking rules (spec §3, RN-01 to RN-08).
 */
final class Rules
{
    /** Statuses that block a second active booking for the same member. */
    public const ACTIVE_FOR_UNIQUENESS = ['confirmed', 'waitlisted', 'checked_in'];

    /** Statuses whose seats count against capacity. */
    public const SEATED = ['confirmed', 'checked_in'];

    /** Statuses cancelled together with their event. */
    public const CANCELLED_WITH_EVENT = ['confirmed', 'waitlisted'];

    public const CHECK_IN_OPENS_BEFORE_MINUTES = 30;

    public static function waitlistCapacity(int $capacity, bool $enabled): int
    {
        return $enabled ? intdiv($capacity + 1, 2) : 0;
    }

    /**
     * @param  iterable<array{0: string, 1: int}>  $pairs  status and seats
     * @return array{0: int, 1: int} seats taken and waitlist taken
     */
    public static function counters(iterable $pairs): array
    {
        $seated = 0;
        $waiting = 0;
        foreach ($pairs as [$status, $seats]) {
            if (in_array($status, self::SEATED, true)) {
                $seated += $seats;
            } elseif ($status === 'waitlisted') {
                $waiting += $seats;
            }
        }

        return [$seated, $waiting];
    }

    public static function wireEventStatus(string $status, DateTimeImmutable $end, DateTimeImmutable $now): string
    {
        return $status === 'published' && $end <= $now ? 'finished' : $status;
    }

    public static function isBookable(string $status, DateTimeImmutable $start, DateTimeImmutable $now): bool
    {
        return $status === 'published' && $start > $now;
    }

    public static function decideBooking(int $capacity, bool $waitlistEnabled, int $seatsTaken, int $waitlistTaken, int $seats): ?string
    {
        if ($seatsTaken + $seats <= $capacity) {
            return 'confirmed';
        }
        if ($waitlistEnabled && $waitlistTaken + $seats <= self::waitlistCapacity($capacity, true)) {
            return 'waitlisted';
        }

        return null;
    }

    /**
     * @param  iterable<array{0: string, 1: int}>  $waitlist  FIFO of booking id and seats
     * @return list<string>
     */
    public static function selectPromotions(int $freeSeats, iterable $waitlist): array
    {
        $remaining = $freeSeats;
        $chosen = [];
        foreach ($waitlist as [$id, $seats]) {
            if ($remaining <= 0) {
                break;
            }
            if ($seats <= $remaining) {
                $chosen[] = $id;
                $remaining -= $seats;
            }
        }

        return $chosen;
    }

    public static function memberCancellationOpen(DateTimeImmutable $now, DateTimeImmutable $start, int $windowMinutes): bool
    {
        return $now < $start->sub(new DateInterval('PT'.$windowMinutes.'M'));
    }

    public static function checkInOpen(DateTimeImmutable $now, DateTimeImmutable $start, DateTimeImmutable $end): bool
    {
        $opens = $start->sub(new DateInterval('PT'.self::CHECK_IN_OPENS_BEFORE_MINUTES.'M'));

        return $opens <= $now && $now <= $end;
    }
}
