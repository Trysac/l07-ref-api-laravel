<?php

declare(strict_types=1);

namespace App\Application\Operations;

use App\Application\Errors\ProblemError;
use App\Application\Model\Booking;
use App\Application\Model\Event;
use App\Application\Model\IdempotencyRecord;
use App\Application\Model\Membership;
use App\Application\Request\Body;
use App\Application\Request\Context;
use App\Application\Request\Reply;
use App\Application\Views;
use App\Domain\Csv;
use App\Domain\JsonPatch;
use App\Domain\Rules;
use App\Domain\Time;
use DateInterval;

/**
 * Bookings: idempotent creation, waitlist, promotion, cancellation, check-in, CSV (RN-01..RN-08).
 */
trait BookingOperations
{
    private const IDEMPOTENCY_TTL = 'PT24H';

    private const BOOKING_CONFLICTS = ['event-not-bookable', 'booking-exists', 'event-full'];

    /** @param  array<string, string>  $p */
    public function listEventBookings(Context $ctx, Body $body, array $p): Reply
    {
        [, $me] = $this->member($ctx, $p['orgId']);
        $event = $this->visibleEvent($me, $p['eventId']);
        self::requireRole($me, self::STAFF);
        $status = self::enumParam($ctx, 'status', self::BOOKING_STATUSES);
        $items = array_values(array_filter($this->store->eventBookings($event->id), static fn ($b): bool => $status === null || $b->status === $status));
        usort($items, static fn ($a, $b): int => [$a->createdAt, $a->seq] <=> [$b->createdAt, $b->seq]);
        $store = $this->store;

        return new Reply(200, $this->page($ctx, 'bookings:'.$event->id, $items, static fn (array $chunk): array => Views::bookings($store, $chunk)));
    }

    /** @param  array<string, string>  $p */
    public function createBooking(Context $ctx, Body $body, array $p): Reply
    {
        [, $me] = $this->member($ctx, $p['orgId']);
        $event = $this->visibleEvent($me, $p['eventId']);
        $key = trim((string) $ctx->header('idempotency-key'));
        if ($key === '' || ! self::isUuid($key)) {
            throw new ProblemError('idempotency-key-required');
        }
        $data = $body->validated('BookingCreate');
        $canonical = Body::canonical($data);
        $recordKey = $ctx->user().'|'.strtolower($key);
        $now = $this->now();
        $record = $this->store->idempotency[$recordKey] ?? null;
        if ($record !== null && $record->expiresAt <= $now) {
            unset($this->store->idempotency[$recordKey]);
            $record = null;
        }
        if ($record !== null) {
            if ($record->bodyHash !== $canonical) {
                throw new ProblemError('idempotency-mismatch');
            }

            return new Reply(
                $record->status, $record->body, $record->headers + ['Idempotency-Replayed' => 'true'],
                null, $record->status >= 400 ? 'application/problem+json' : 'application/json',
            );
        }
        try {
            $reply = $this->book($ctx, $me, $event, (int) $data['seats']);
        } catch (ProblemError $error) {
            if (! in_array($error->problem, self::BOOKING_CONFLICTS, true)) {
                throw $error;
            }
            $reply = new Reply(409, $this->renderer->render($error, $ctx), ['Content-Language' => $this->renderer->language($ctx)], null, 'application/problem+json');
        }
        $this->store->idempotency[$recordKey] = new IdempotencyRecord($canonical, $reply->status, $reply->body, $reply->headers, $now->add(new DateInterval(self::IDEMPOTENCY_TTL)));

        return $reply;
    }

    private function book(Context $ctx, Membership $me, Event $event, int $seats): Reply
    {
        $now = $this->now();
        if (! Rules::isBookable($event->status, $event->start, $now)) {
            throw new ProblemError('event-not-bookable');
        }
        foreach ($this->store->eventBookings($event->id) as $existing) {
            if ($existing->userId === $ctx->userId && in_array($existing->status, Rules::ACTIVE_FOR_UNIQUENESS, true)) {
                throw new ProblemError('booking-exists');
            }
        }
        [$taken, $waiting] = Views::counters($this->store, $event->id);
        $decision = Rules::decideBooking($event->capacity, $event->waitlistEnabled, $taken, $waiting, $seats);
        if ($decision === null) {
            $this->metrics->inc('aforo_bookings_total', ['outcome' => 'full']);
            throw new ProblemError('event-full');
        }
        $booking = new Booking($this->ids->next(), $me->orgId, $event->id, $ctx->user(), $seats, $decision, $now, $now, null, null, $this->store->nextSeq());
        $this->store->addBooking($booking);
        $this->metrics->inc('aforo_bookings_total', ['outcome' => $decision]);
        $wire = Views::booking($this->store, $booking);
        $this->audit($ctx, $me->orgId, 'booking.create', 'booking', $booking->id, JsonPatch::creation($wire));
        $this->emit($me->orgId, 'booking.'.$decision, $booking->id, ['booking' => $wire]);

        return new Reply(201, $wire, ['Location' => self::API.'/orgs/'.$me->orgId.'/bookings/'.$booking->id]);
    }

    private function cancelOne(Context $ctx, Booking $booking): void
    {
        $before = Views::booking($this->store, $booking);
        $now = $this->now();
        $booking->status = 'cancelled';
        $booking->cancelledAt = $now;
        $booking->updatedAt = $now;
        $after = Views::booking($this->store, $booking);
        $this->audit($ctx, $booking->orgId, 'booking.cancel', 'booking', $booking->id, JsonPatch::diff($before, $after));
        $this->emit($booking->orgId, 'booking.cancelled', $booking->id, ['booking' => $after]);
    }

    /** RN-04: free seats go to the FIFO waitlist, skipping bookings that do not fit. */
    private function promote(Context $ctx, Event $event): void
    {
        $now = $this->now();
        if (Rules::wireEventStatus($event->status, $event->end, $now) !== 'published') {
            return;
        }
        [$taken] = Views::counters($this->store, $event->id);
        $queue = array_map(static fn (Booking $b): array => [$b->id, $b->seats], Views::fifoWaitlist($this->store, $event->id));
        foreach (Rules::selectPromotions($event->capacity - $taken, $queue) as $id) {
            $booking = $this->store->bookings[$id];
            $before = Views::booking($this->store, $booking);
            $booking->status = 'confirmed';
            $booking->updatedAt = $now;
            $after = Views::booking($this->store, $booking);
            $this->audit($ctx, $booking->orgId, 'booking.promote', 'booking', $booking->id, JsonPatch::diff($before, $after), true);
            $this->emit($booking->orgId, 'booking.promoted', $booking->id, ['booking' => $after]);
            $this->metrics->inc('aforo_bookings_total', ['outcome' => 'promoted']);
        }
    }

    /** @param  array<string, string>  $p */
    public function exportAttendeesCsv(Context $ctx, Body $body, array $p): Reply
    {
        [, $me] = $this->member($ctx, $p['orgId']);
        $event = $this->visibleEvent($me, $p['eventId']);
        self::requireRole($me, self::STAFF);
        $items = array_values(array_filter($this->store->eventBookings($event->id), static fn ($b): bool => in_array($b->status, Rules::SEATED, true)));
        usort($items, static fn ($a, $b): int => [$a->createdAt, $a->seq] <=> [$b->createdAt, $b->seq]);
        $rows = [];
        foreach ($items as $b) {
            $user = $this->store->users[$b->userId];
            $rows[] = [
                $b->id, $user->displayName, $user->email, (string) $b->seats, $b->status,
                Time::format($b->createdAt), $b->checkedInAt === null ? '' : Time::format($b->checkedInAt),
            ];
        }

        return new Reply(200, null, ['Content-Disposition' => 'attachment; filename="attendees-'.$event->id.'.csv"'], Csv::render($rows), 'text/csv; charset=utf-8');
    }

    /** @param  array<string, string>  $p */
    public function getBooking(Context $ctx, Body $body, array $p): Reply
    {
        [, $me] = $this->member($ctx, $p['orgId']);

        return new Reply(200, Views::booking($this->store, $this->visibleBooking($ctx, $me, $p['bookingId'])));
    }

    /** @param  array<string, string>  $p */
    public function cancelBooking(Context $ctx, Body $body, array $p): Reply
    {
        [, $me] = $this->member($ctx, $p['orgId']);
        $booking = $this->visibleBooking($ctx, $me, $p['bookingId']);
        if (in_array($booking->status, ['cancelled', 'checked_in'], true)) {
            throw new ProblemError('invalid-transition');
        }
        $event = $this->store->events[$booking->eventId];
        if ($me->role === 'member' && ! Rules::memberCancellationOpen($this->now(), $event->start, $event->cancellationWindowMinutes)) {
            throw new ProblemError('cancellation-window-closed');
        }
        $freed = $booking->status === 'confirmed';
        $this->cancelOne($ctx, $booking);
        if ($freed) {
            $this->promote($ctx, $event);
        }

        return new Reply(200, Views::booking($this->store, $booking));
    }

    /** @param  array<string, string>  $p */
    public function checkInBooking(Context $ctx, Body $body, array $p): Reply
    {
        [, $me] = $this->member($ctx, $p['orgId']);
        $booking = $this->visibleBooking($ctx, $me, $p['bookingId']);
        self::requireRole($me, self::STAFF);
        if ($booking->status !== 'confirmed') {
            throw new ProblemError('invalid-transition');
        }
        $event = $this->store->events[$booking->eventId];
        $now = $this->now();
        if (! Rules::checkInOpen($now, $event->start, $event->end)) {
            throw new ProblemError('check-in-window-closed');
        }
        $before = Views::booking($this->store, $booking);
        $booking->status = 'checked_in';
        $booking->checkedInAt = $now;
        $booking->updatedAt = $now;
        $after = Views::booking($this->store, $booking);
        $this->audit($ctx, $me->orgId, 'booking.check_in', 'booking', $booking->id, JsonPatch::diff($before, $after));
        $this->emit($me->orgId, 'booking.checked_in', $booking->id, ['booking' => $after]);

        return new Reply(200, $after);
    }

    /** @param  array<string, string>  $p */
    public function listMyBookings(Context $ctx, Body $body, array $p): Reply
    {
        [, $me] = $this->member($ctx, $p['orgId']);
        $status = self::enumParam($ctx, 'status', self::BOOKING_STATUSES);
        $user = $ctx->user();
        $items = array_values(array_filter(
            $this->store->bookings,
            static fn ($b): bool => $b->orgId === $me->orgId && $b->userId === $user && ($status === null || $b->status === $status),
        ));
        usort($items, static fn ($a, $b): int => [$b->createdAt, $b->seq] <=> [$a->createdAt, $a->seq]);
        $store = $this->store;

        return new Reply(200, $this->page($ctx, 'mybookings:'.$me->orgId.':'.$user, $items, static fn (array $chunk): array => Views::bookings($store, $chunk)));
    }
}
