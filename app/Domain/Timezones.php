<?php

declare(strict_types=1);

namespace App\Domain;

use DateTimeImmutable;
use DateTimeZone;
use Throwable;

/**
 * Venue time zones (spec §3.8), backed by PHP's bundled IANA database.
 */
final class Timezones
{
    private const PATTERN = '/^[A-Za-z_]+(?:\/[A-Za-z0-9_+-]+)+$|^UTC$/';

    public static function isValid(string $name): bool
    {
        if (preg_match(self::PATTERN, $name) !== 1) {
            return false;
        }

        return self::zone($name) !== null;
    }

    public static function offsetMinutes(string $name, DateTimeImmutable $utc): int
    {
        $zone = self::zone($name);

        return $zone === null ? 0 : intdiv($zone->getOffset($utc), 60);
    }

    public static function toLocal(string $name, DateTimeImmutable $utc): DateTimeImmutable
    {
        $zone = self::zone($name) ?? new DateTimeZone('UTC');

        return $utc->setTimezone($zone);
    }

    public static function formatOffset(int $minutes): string
    {
        $sign = $minutes >= 0 ? '+' : '-';
        $absolute = abs($minutes);

        return sprintf('%s%02d%02d', $sign, intdiv($absolute, 60), $absolute % 60);
    }

    private static function zone(string $name): ?DateTimeZone
    {
        if (! in_array($name, DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC), true)) {
            return null;
        }
        try {
            return new DateTimeZone($name);
        } catch (Throwable) {
            return null;
        }
    }
}
