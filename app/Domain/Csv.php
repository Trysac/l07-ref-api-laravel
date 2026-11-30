<?php

declare(strict_types=1);

namespace App\Domain;

/**
 * Attendee CSV export (RFC 4180, formula injection neutralised).
 */
final class Csv
{
    public const HEADER = ['bookingId', 'displayName', 'email', 'seats', 'status', 'createdAt', 'checkedInAt'];

    private const FORMULA_PREFIXES = ['=', '+', '-', '@', "\t", "\r"];

    public static function escapeCell(string $value): string
    {
        if ($value !== '' && in_array($value[0], self::FORMULA_PREFIXES, true)) {
            return "'".$value;
        }

        return $value;
    }

    public static function quoteCell(string $value): string
    {
        if (strpbrk($value, ",\"\r\n") !== false) {
            return '"'.str_replace('"', '""', $value).'"';
        }

        return $value;
    }

    /**
     * @param  iterable<list<string>>  $rows
     */
    public static function render(iterable $rows): string
    {
        $lines = [implode(',', self::HEADER)];
        foreach ($rows as $row) {
            $lines[] = implode(',', array_map(
                static fn (string $cell): string => self::quoteCell(self::escapeCell($cell)),
                $row,
            ));
        }

        return implode("\r\n", $lines)."\r\n";
    }
}
