<?php

declare(strict_types=1);

namespace App\Domain;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use InvalidArgumentException;

/**
 * RFC 3339 timestamps: strict parsing and the wire format (UTC, `Z`, milliseconds when present).
 */
final class Time
{
    private const PATTERN = '/^(\d{4})-(\d{2})-(\d{2})[Tt](\d{2}):(\d{2}):(\d{2})(\.\d+)?([Zz]|[+-]\d{2}:\d{2})$/';

    public static function isRfc3339(string $value): bool
    {
        if (preg_match(self::PATTERN, $value, $m) !== 1) {
            return false;
        }
        [$year, $month, $day, $hour, $minute, $second] = array_map('intval', array_slice($m, 1, 6));
        if (! checkdate($month, $day, $year) || $hour > 23 || $minute > 59 || $second > 59) {
            return false;
        }
        if ($m[8] !== 'Z' && $m[8] !== 'z') {
            $offsetHours = (int) substr($m[8], 1, 2);
            $offsetMinutes = (int) substr($m[8], 4, 2);
            if ($offsetHours > 23 || $offsetMinutes > 59) {
                return false;
            }
        }

        return true;
    }

    public static function parse(string $value): DateTimeImmutable
    {
        if (! self::isRfc3339($value)) {
            throw new InvalidArgumentException('Not an RFC 3339 date-time: '.$value);
        }
        $normalised = strtoupper($value);
        // PHP keeps at most microseconds.
        $normalised = (string) preg_replace_callback('/\.(\d+)/', static fn (array $m): string => '.'.substr($m[1], 0, 6), $normalised);
        $parsed = new DateTimeImmutable($normalised);

        return $parsed->setTimezone(new DateTimeZone('UTC'));
    }

    public static function format(DateTimeInterface $value): string
    {
        $utc = DateTimeImmutable::createFromInterface($value)->setTimezone(new DateTimeZone('UTC'));
        $micro = (int) $utc->format('u');
        $text = $utc->format('Y-m-d\TH:i:s');
        if ($micro !== 0) {
            $text .= '.'.sprintf('%03d', intdiv($micro, 1000));
        }

        return $text.'Z';
    }

    public static function utc(DateTimeInterface $value): DateTimeImmutable
    {
        return DateTimeImmutable::createFromInterface($value)->setTimezone(new DateTimeZone('UTC'));
    }
}
