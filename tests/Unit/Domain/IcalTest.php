<?php

declare(strict_types=1);

use App\Domain\FeedEvent;
use App\Domain\Ical;

it('escapes TEXT values (RFC 5545 3.3.11)', function () {
    expect(Ical::escapeText("a\\b;c,d\r\ne\nf\rg"))->toBe('a\\\\b\\;c\\,d\\ne\\nf\\ng');
});

it('folds lines at 75 octets counting UTF-8 width', function () {
    expect(Ical::fold(str_repeat('a', 80)))->toBe([str_repeat('a', 75), ' '.str_repeat('a', 5)])
        ->and(Ical::fold('short'))->toBe(['short']);
    $folded = Ical::fold(str_repeat('é', 40)); // 80 octets
    expect($folded[0])->toBe(str_repeat('é', 37))
        ->and($folded[1])->toBe(' '.str_repeat('é', 3));
});

it('renders a UTC calendar without VTIMEZONE', function () {
    $event = new FeedEvent(
        id: 'e1',
        title: 'Talk, live',
        description: null,
        start: at('2027-03-12T14:00:00Z'),
        end: at('2027-03-12T16:00:00Z'),
        timezone: 'America/Lima',
        venueName: 'Hall; A',
        updatedAt: at('2027-01-20T12:00:00Z'),
    );
    expect(Ical::render('Northwind', [$event], at('2027-03-01T12:00:00Z')))->toBe(implode("\r\n", [
        'BEGIN:VCALENDAR',
        'VERSION:2.0',
        'PRODID:-//Aforo//Reference Oracle 1.0//EN',
        'CALSCALE:GREGORIAN',
        'X-WR-CALNAME:Northwind',
        'BEGIN:VEVENT',
        'UID:e1@aforo',
        'DTSTAMP:20270301T120000Z',
        'DTSTART:20270312T140000Z',
        'DTEND:20270312T160000Z',
        'SUMMARY:Talk\\, live',
        'LOCATION:Hall\\; A',
        'LAST-MODIFIED:20270120T120000Z',
        'END:VEVENT',
        'END:VCALENDAR',
    ])."\r\n");
});

it('adds DESCRIPTION only when the event has one', function () {
    $event = new FeedEvent('e1', 'T', 'Line 1', at('2027-03-12T14:00:00Z'), at('2027-03-12T16:00:00Z'), 'UTC', 'V', at('2027-01-20T12:00:00Z'));
    expect(Ical::render('O', [$event], at('2027-03-01T12:00:00Z')))->toContain("DESCRIPTION:Line 1\r\nEND:VEVENT");
});
