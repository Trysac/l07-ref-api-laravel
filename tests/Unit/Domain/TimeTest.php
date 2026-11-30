<?php

declare(strict_types=1);

use App\Domain\Time;
use App\Domain\Timezones;

it('accepts only full RFC 3339 date-times with an offset', function (string $value, bool $ok) {
    expect(Time::isRfc3339($value))->toBe($ok);
})->with([
    ['2027-03-01T12:00:00Z', true],
    ['2027-03-01t12:00:00z', true],
    ['2027-03-01T12:00:00.123456Z', true],
    ['2027-03-01T07:00:00-05:00', true],
    ['2027-03-01T12:00:00', false],
    ['2027-03-01 12:00:00Z', false],
    ['2027-02-30T12:00:00Z', false],
    ['2027-03-01T25:00:00Z', false],
    ['not a date', false],
]);

it('parses to UTC', function () {
    expect(Time::parse('2027-03-01T07:00:00-05:00')->format('Y-m-d\TH:i:sP'))->toBe('2027-03-01T12:00:00+00:00');
});

it('rejects an invalid timestamp when parsing', function () {
    Time::parse('2027-03-01');
})->throws(InvalidArgumentException::class);

it('formats UTC with Z and milliseconds only when present', function () {
    expect(Time::format(at('2027-03-01T12:00:00Z')))->toBe('2027-03-01T12:00:00Z')
        ->and(Time::format(at('2027-03-01T12:00:00.250Z')))->toBe('2027-03-01T12:00:00.250Z')
        ->and(Time::format(new DateTimeImmutable('2027-03-01T07:00:00-05:00')))->toBe('2027-03-01T12:00:00Z');
});

it('accepts well-formed, known IANA zones and UTC', function (string $zone, bool $ok) {
    expect(Timezones::isValid($zone))->toBe($ok);
})->with([
    ['America/Lima', true],
    ['Europe/Madrid', true],
    ['America/Argentina/Buenos_Aires', true],
    ['UTC', true],
    ['Mars/Olympus', false],
    ['lima', false],
    ['', false],
    ['America/', false],
]);

it('gives UTC offsets across daylight saving', function () {
    expect(Timezones::offsetMinutes('Europe/Madrid', at('2027-01-15T12:00:00Z')))->toBe(60)
        ->and(Timezones::offsetMinutes('Europe/Madrid', at('2027-07-15T12:00:00Z')))->toBe(120)
        ->and(Timezones::offsetMinutes('America/Lima', at('2027-07-15T12:00:00Z')))->toBe(-300)
        ->and(Timezones::formatOffset(-300))->toBe('-0500')
        ->and(Timezones::formatOffset(330))->toBe('+0530');
});
