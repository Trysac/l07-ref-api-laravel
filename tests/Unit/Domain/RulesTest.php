<?php

declare(strict_types=1);

use App\Domain\Rules;

it('gives the waitlist half the capacity rounded up, or nothing when disabled', function () {
    expect(Rules::waitlistCapacity(10, true))->toBe(5)
        ->and(Rules::waitlistCapacity(7, true))->toBe(4)
        ->and(Rules::waitlistCapacity(1, true))->toBe(1)
        ->and(Rules::waitlistCapacity(10, false))->toBe(0);
});

it('counts seated and waitlisted seats only', function () {
    $pairs = [['confirmed', 2], ['checked_in', 3], ['waitlisted', 4], ['cancelled', 5], ['waitlisted', 1]];
    expect(Rules::counters($pairs))->toBe([5, 5])
        ->and(Rules::counters([]))->toBe([0, 0]);
});

it('derives finished for a published event whose end has passed', function () {
    $now = at('2027-03-01T12:00:00Z');
    expect(Rules::wireEventStatus('published', at('2027-03-01T12:00:00Z'), $now))->toBe('finished')
        ->and(Rules::wireEventStatus('published', at('2027-03-01T12:00:01Z'), $now))->toBe('published')
        ->and(Rules::wireEventStatus('cancelled', at('2027-01-01T00:00:00Z'), $now))->toBe('cancelled')
        ->and(Rules::wireEventStatus('draft', at('2027-01-01T00:00:00Z'), $now))->toBe('draft');
});

it('only books published events that have not started (RN-01)', function () {
    $now = at('2027-03-01T12:00:00Z');
    expect(Rules::isBookable('published', at('2027-03-01T12:00:01Z'), $now))->toBeTrue()
        ->and(Rules::isBookable('published', $now, $now))->toBeFalse()
        ->and(Rules::isBookable('draft', at('2027-04-01T00:00:00Z'), $now))->toBeFalse();
});

it('confirms, waitlists or rejects a booking (RN-03)', function () {
    expect(Rules::decideBooking(capacity: 10, waitlistEnabled: false, seatsTaken: 8, waitlistTaken: 0, seats: 2))->toBe('confirmed')
        ->and(Rules::decideBooking(capacity: 10, waitlistEnabled: false, seatsTaken: 9, waitlistTaken: 0, seats: 2))->toBeNull()
        ->and(Rules::decideBooking(capacity: 10, waitlistEnabled: true, seatsTaken: 9, waitlistTaken: 3, seats: 2))->toBe('waitlisted')
        ->and(Rules::decideBooking(capacity: 10, waitlistEnabled: true, seatsTaken: 9, waitlistTaken: 4, seats: 2))->toBeNull();
});

it('promotes every waitlisted booking that fits, skipping the ones that do not (RN-06)', function () {
    $fifo = [['a', 3], ['b', 1], ['c', 2], ['d', 1]];
    expect(Rules::selectPromotions(2, $fifo))->toBe(['b', 'd'])
        ->and(Rules::selectPromotions(3, $fifo))->toBe(['a'])
        ->and(Rules::selectPromotions(0, $fifo))->toBe([])
        ->and(Rules::selectPromotions(7, $fifo))->toBe(['a', 'b', 'c', 'd']);
});

it('closes member cancellation at start minus the window (RN-07)', function () {
    $start = at('2027-03-01T14:00:00Z');
    expect(Rules::memberCancellationOpen(at('2027-03-01T11:59:59Z'), $start, 120))->toBeTrue()
        ->and(Rules::memberCancellationOpen(at('2027-03-01T12:00:00Z'), $start, 120))->toBeFalse();
});

it('opens check-in 30 minutes before start until the end (RN-08)', function () {
    $start = at('2027-03-01T14:00:00Z');
    $end = at('2027-03-01T16:00:00Z');
    expect(Rules::checkInOpen(at('2027-03-01T13:29:59Z'), $start, $end))->toBeFalse()
        ->and(Rules::checkInOpen(at('2027-03-01T13:30:00Z'), $start, $end))->toBeTrue()
        ->and(Rules::checkInOpen($end, $start, $end))->toBeTrue()
        ->and(Rules::checkInOpen(at('2027-03-01T16:00:01Z'), $start, $end))->toBeFalse();
});
