<?php

declare(strict_types=1);

namespace App\Domain;

use DateTimeImmutable;
use DateTimeZone;

/**
 * RFC 5545 feed of an organisation's published events (RN-13). Times are UTC (spec 1.1).
 */
final class Ical
{
    private const LIMIT = 75;

    public static function escapeText(string $value): string
    {
        return str_replace(
            ['\\', ';', ',', "\r\n", "\n", "\r"],
            ['\\\\', '\\;', '\\,', '\\n', '\\n', '\\n'],
            $value,
        );
    }

    /**
     * Folds a content line at 75 octets without splitting a UTF-8 character.
     *
     * @return list<string>
     */
    public static function fold(string $line): array
    {
        $out = [];
        $current = '';
        $size = 0;
        $chars = preg_split('//u', $line, -1, PREG_SPLIT_NO_EMPTY);
        foreach ($chars === false ? [] : $chars as $char) {
            $width = strlen($char);
            if ($size + $width > self::LIMIT) {
                $out[] = $current;
                $current = ' ';
                $size = 1;
            }
            $current .= $char;
            $size += $width;
        }
        $out[] = $current;

        return $out;
    }

    /**
     * @param  iterable<FeedEvent>  $events
     */
    public static function render(string $orgName, iterable $events, DateTimeImmutable $now): string
    {
        $lines = [
            'BEGIN:VCALENDAR',
            'VERSION:2.0',
            'PRODID:-//Aforo//Reference Oracle 1.0//EN',
            'CALSCALE:GREGORIAN',
            'X-WR-CALNAME:'.self::escapeText($orgName),
        ];
        foreach ($events as $event) {
            array_push(
                $lines,
                'BEGIN:VEVENT',
                'UID:'.$event->id.'@aforo',
                'DTSTAMP:'.self::utc($now),
                'DTSTART:'.self::utc($event->start),
                'DTEND:'.self::utc($event->end),
                'SUMMARY:'.self::escapeText($event->title),
                'LOCATION:'.self::escapeText($event->venueName),
                'LAST-MODIFIED:'.self::utc($event->updatedAt),
            );
            if ($event->description !== null && $event->description !== '') {
                $lines[] = 'DESCRIPTION:'.self::escapeText($event->description);
            }
            $lines[] = 'END:VEVENT';
        }
        $lines[] = 'END:VCALENDAR';

        $folded = [];
        foreach ($lines as $line) {
            array_push($folded, ...self::fold($line));
        }

        return implode("\r\n", $folded)."\r\n";
    }

    private static function utc(DateTimeImmutable $value): string
    {
        return $value->setTimezone(new DateTimeZone('UTC'))->format('Ymd\THis\Z');
    }
}
