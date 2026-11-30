<?php

declare(strict_types=1);

namespace App\Application\Operations;

use App\Application\Errors\FieldError;
use App\Application\Errors\ProblemError;
use App\Application\Model\Event;
use App\Application\Model\Venue;
use App\Application\Request\Body;
use App\Application\Request\Context;
use App\Application\Request\Reply;
use App\Application\Views;
use App\Domain\Etag;
use App\Domain\JsonPatch;
use App\Domain\Rules;
use App\Domain\Time;
use App\Domain\Timezones;

/**
 * Venues and events: CRUD, publication, cancellation and availability (spec §3.3, RN-06, RN-09, RN-10).
 */
trait VenueEventOperations
{
    /** @param  array<string, string>  $extra */
    private function venueReply(int $status, Venue $v, array $extra = []): Reply
    {
        return new Reply($status, Views::venue($v), ['ETag' => Etag::of($v->id, $v->version)] + $extra);
    }

    /** @param  array<string, string>  $extra */
    private function eventReply(int $status, Event $e, array $extra = []): Reply
    {
        return new Reply($status, Views::event($this->store, $e, $this->now()), ['ETag' => Etag::of($e->id, $e->version)] + $extra);
    }

    private function venue(string $orgId, string $venueId): Venue
    {
        $venue = $this->store->venues[$venueId] ?? null;
        if ($venue === null || $venue->orgId !== $orgId) {
            throw ProblemError::notFound();
        }

        return $venue;
    }

    /** @param  array<string, string>  $p */
    public function listVenues(Context $ctx, Body $body, array $p): Reply
    {
        [, $me] = $this->member($ctx, $p['orgId']);
        $items = array_values(array_filter($this->store->venues, static fn ($v): bool => $v->orgId === $me->orgId));
        usort($items, static fn ($a, $b): int => [$a->createdAt, $a->seq] <=> [$b->createdAt, $b->seq]);

        return new Reply(200, $this->page($ctx, 'venues:'.$me->orgId, $items, static fn (array $chunk): array => array_map(Views::venue(...), $chunk)));
    }

    /** @param  array<string, string>  $p */
    public function createVenue(Context $ctx, Body $body, array $p): Reply
    {
        [, $me] = $this->member($ctx, $p['orgId']);
        self::requireRole($me, self::OWNER);
        $data = $body->validated('VenueCreate');
        if (! Timezones::isValid((string) $data['timezone'])) {
            throw ProblemError::invalid('/timezone', 'timezone');
        }
        $now = $this->now();
        $venue = new Venue(
            $this->ids->next(), $me->orgId, (string) $data['name'],
            isset($data['address']) ? (string) $data['address'] : null, (string) $data['timezone'],
            1, $now, $now, $this->store->nextSeq(),
        );
        $this->store->venues[$venue->id] = $venue;
        $this->audit($ctx, $me->orgId, 'venue.create', 'venue', $venue->id, JsonPatch::creation(Views::venue($venue)));

        return $this->venueReply(201, $venue, ['Location' => self::API.'/orgs/'.$me->orgId.'/venues/'.$venue->id]);
    }

    /** @param  array<string, string>  $p */
    public function getVenue(Context $ctx, Body $body, array $p): Reply
    {
        [, $me] = $this->member($ctx, $p['orgId']);

        return $this->venueReply(200, $this->venue($me->orgId, $p['venueId']));
    }

    /** @param  array<string, string>  $p */
    public function updateVenue(Context $ctx, Body $body, array $p): Reply
    {
        [, $me] = $this->member($ctx, $p['orgId']);
        $venue = $this->venue($me->orgId, $p['venueId']);
        self::requireRole($me, self::OWNER);
        $data = $body->validated('VenueUpdate');
        if (array_key_exists('timezone', $data) && ! Timezones::isValid((string) $data['timezone'])) {
            throw ProblemError::invalid('/timezone', 'timezone');
        }
        self::ifMatch($ctx, Etag::of($venue->id, $venue->version));
        $before = Views::venue($venue);
        if (array_key_exists('name', $data)) {
            $venue->name = (string) $data['name'];
        }
        if (array_key_exists('address', $data)) {
            $venue->address = $data['address'] === null ? null : (string) $data['address'];
        }
        if (array_key_exists('timezone', $data)) {
            $venue->timezone = (string) $data['timezone'];
        }
        $patch = JsonPatch::diff($before, Views::venue($venue));
        if ($patch !== []) {
            $venue->version++;
            $venue->updatedAt = $this->now();
            $this->audit($ctx, $me->orgId, 'venue.update', 'venue', $venue->id, JsonPatch::diff($before, Views::venue($venue)));
        }

        return $this->venueReply(200, $venue);
    }

    /** @param  array<string, string>  $p */
    public function listEvents(Context $ctx, Body $body, array $p): Reply
    {
        [, $me] = $this->member($ctx, $p['orgId']);
        $from = self::timeParam($ctx, 'from');
        $to = self::timeParam($ctx, 'to');
        $venueId = self::uuidParam($ctx, 'venueId');
        $q = $ctx->query['q'] ?? null;
        if ($q !== null && (mb_strlen($q) < 1 || mb_strlen($q) > 100)) {
            throw ProblemError::malformed('q', 'length');
        }
        $status = self::enumParam($ctx, 'status', self::EVENT_STATUSES);
        $now = $this->now();
        $member = $me->role === 'member';
        $needle = $q === null ? null : mb_strtolower($q);
        $items = array_values(array_filter($this->store->events, static function (Event $e) use ($me, $member, $from, $to, $venueId, $needle, $status, $now): bool {
            return $e->orgId === $me->orgId
                && ! ($member && $e->status === 'draft')
                && ($from === null || $e->start >= $from)
                && ($to === null || $e->start < $to)
                && ($venueId === null || $e->venueId === $venueId)
                && ($needle === null || str_contains(mb_strtolower($e->title), $needle))
                && ($status === null || Rules::wireEventStatus($e->status, $e->end, $now) === $status);
        }));
        usort($items, static fn ($a, $b): int => [$a->start, $a->seq] <=> [$b->start, $b->seq]);
        $store = $this->store;

        return new Reply(200, $this->page(
            $ctx, 'events:'.$me->orgId.':'.($member ? 'True' : 'False'), $items,
            static fn (array $chunk): array => array_map(static fn ($e): array => Views::event($store, $e, $now), $chunk),
        ));
    }

    /** @param  array<string, string>  $p */
    public function createEvent(Context $ctx, Body $body, array $p): Reply
    {
        [, $me] = $this->member($ctx, $p['orgId']);
        self::requireRole($me, self::OWNER);
        $data = $body->validated('EventCreate');
        $venue = $this->store->venues[strtolower((string) $data['venueId'])] ?? null;
        if ($venue === null || $venue->orgId !== $me->orgId) {
            throw ProblemError::invalid('/venueId', 'venue_unknown');
        }
        $now = $this->now();
        $start = Time::parse((string) $data['start']);
        $end = Time::parse((string) $data['end']);
        $errors = [];
        if ($start <= $now) {
            $errors[] = new FieldError('/start', 'start_future');
        }
        if ($start >= $end) {
            $errors[] = new FieldError('/end', 'start_before_end');
        }
        self::failIf($errors);
        $event = new Event(
            $this->ids->next(), $me->orgId, $venue->id, (string) $data['title'],
            isset($data['description']) ? (string) $data['description'] : null, $start, $end,
            (int) $data['capacity'], (bool) ($data['waitlistEnabled'] ?? false),
            (int) ($data['cancellationWindowMinutes'] ?? 120), 'draft', 1, $now, $now, $this->store->nextSeq(),
        );
        $this->store->events[$event->id] = $event;
        $this->audit($ctx, $me->orgId, 'event.create', 'event', $event->id, JsonPatch::creation(Views::event($this->store, $event, $now)));

        return $this->eventReply(201, $event, ['Location' => self::API.'/orgs/'.$me->orgId.'/events/'.$event->id]);
    }

    /** @param  array<string, string>  $p */
    public function getEvent(Context $ctx, Body $body, array $p): Reply
    {
        [, $me] = $this->member($ctx, $p['orgId']);

        return $this->eventReply(200, $this->visibleEvent($me, $p['eventId']));
    }

    private function editable(Event $e): bool
    {
        return in_array(Rules::wireEventStatus($e->status, $e->end, $this->now()), ['draft', 'published'], true);
    }

    /** @param  array<string, string>  $p */
    public function updateEvent(Context $ctx, Body $body, array $p): Reply
    {
        [, $me] = $this->member($ctx, $p['orgId']);
        $event = $this->visibleEvent($me, $p['eventId']);
        self::requireRole($me, self::OWNER);
        $data = $body->validated('EventUpdate');
        $start = array_key_exists('start', $data) ? Time::parse((string) $data['start']) : $event->start;
        $end = array_key_exists('end', $data) ? Time::parse((string) $data['end']) : $event->end;
        if ($start >= $end) {
            throw ProblemError::invalid(array_key_exists('end', $data) ? '/end' : '/start', 'start_before_end');
        }
        self::ifMatch($ctx, Etag::of($event->id, $event->version));
        if (! $this->editable($event)) {
            throw new ProblemError('event-not-editable');
        }
        [$taken] = Views::counters($this->store, $event->id);
        if (array_key_exists('capacity', $data) && (int) $data['capacity'] < $taken) {
            throw new ProblemError('capacity-below-taken');
        }
        $now = $this->now();
        $before = Views::event($this->store, $event, $now);
        if (array_key_exists('title', $data)) {
            $event->title = (string) $data['title'];
        }
        if (array_key_exists('description', $data)) {
            $event->description = $data['description'] === null ? null : (string) $data['description'];
        }
        $event->start = $start;
        $event->end = $end;
        if (array_key_exists('capacity', $data)) {
            $event->capacity = (int) $data['capacity'];
        }
        if (array_key_exists('waitlistEnabled', $data)) {
            $event->waitlistEnabled = (bool) $data['waitlistEnabled'];
        }
        if (array_key_exists('cancellationWindowMinutes', $data)) {
            $event->cancellationWindowMinutes = (int) $data['cancellationWindowMinutes'];
        }
        if (JsonPatch::diff($before, Views::event($this->store, $event, $now)) !== []) {
            $event->version++;
            $event->updatedAt = $now;
            $after = Views::event($this->store, $event, $now);
            $this->audit($ctx, $me->orgId, 'event.update', 'event', $event->id, JsonPatch::diff($before, $after));
            $this->emit($me->orgId, 'event.updated', $event->id, ['event' => $after]);
            $this->promote($ctx, $event);
        }

        return $this->eventReply(200, $event);
    }

    /** @param  array<string, string>  $p */
    public function publishEvent(Context $ctx, Body $body, array $p): Reply
    {
        [, $me] = $this->member($ctx, $p['orgId']);
        $event = $this->visibleEvent($me, $p['eventId']);
        self::requireRole($me, self::OWNER);
        $now = $this->now();
        if ($event->status !== 'draft' || $event->start <= $now) {
            throw new ProblemError('invalid-transition');
        }
        $before = Views::event($this->store, $event, $now);
        $event->status = 'published';
        $event->version++;
        $event->updatedAt = $now;
        $after = Views::event($this->store, $event, $now);
        $this->audit($ctx, $me->orgId, 'event.publish', 'event', $event->id, JsonPatch::diff($before, $after));
        $this->emit($me->orgId, 'event.updated', $event->id, ['event' => $after]);

        return $this->eventReply(200, $event);
    }

    /** @param  array<string, string>  $p */
    public function cancelEvent(Context $ctx, Body $body, array $p): Reply
    {
        [, $me] = $this->member($ctx, $p['orgId']);
        $event = $this->visibleEvent($me, $p['eventId']);
        self::requireRole($me, self::OWNER);
        if (! $this->editable($event)) {
            throw new ProblemError('invalid-transition');
        }
        $bookings = $this->store->eventBookings($event->id);
        usort($bookings, static fn ($a, $b): int => $a->seq <=> $b->seq);
        foreach ($bookings as $booking) {
            if (in_array($booking->status, Rules::CANCELLED_WITH_EVENT, true)) {
                $this->cancelOne($ctx, $booking);
            }
        }
        $now = $this->now();
        $before = Views::event($this->store, $event, $now);
        $event->status = 'cancelled';
        $event->version++;
        $event->updatedAt = $now;
        $after = Views::event($this->store, $event, $now);
        $this->audit($ctx, $me->orgId, 'event.cancel', 'event', $event->id, JsonPatch::diff($before, $after));
        $this->emit($me->orgId, 'event.cancelled', $event->id, ['event' => $after]);

        return $this->eventReply(200, $event);
    }

    /** @param  array<string, string>  $p */
    public function getAvailability(Context $ctx, Body $body, array $p): Reply
    {
        [, $me] = $this->member($ctx, $p['orgId']);
        $event = $this->visibleEvent($me, $p['eventId']);
        $data = Views::availability($this->store, $event, $this->now());
        $etag = Views::availabilityEtag($data);
        $headers = ['ETag' => $etag, 'Cache-Control' => 'no-cache'];
        $header = $ctx->header('if-none-match');
        if ($header !== null) {
            $length = mb_strlen($header);
            if ($length < 1 || $length > self::MAX_ETAG_HEADER) {
                throw ProblemError::malformed('If-None-Match', 'length');
            }
            $tags = self::tags($header);
            if (in_array('*', $tags, true) || in_array($etag, $tags, true)) {
                return new Reply(304, null, $headers);
            }
        }

        return new Reply(200, $data, $headers);
    }
}
