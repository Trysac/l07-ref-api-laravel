<?php

declare(strict_types=1);

namespace App\Application;

use App\Application\Model\AuditEntry;
use App\Application\Model\Booking;
use App\Application\Model\Delivery;
use App\Application\Model\Event;
use App\Application\Model\Invitation;
use App\Application\Model\Membership;
use App\Application\Model\Organization;
use App\Application\Model\User;
use App\Application\Model\Venue;
use App\Application\Model\WebhookSubscription;
use App\Domain\Rules;
use App\Domain\Time;
use DateTimeImmutable;

/**
 * Wire shapes of every resource (contract schemas); nulls are kept.
 */
final class Views
{
    public static function ts(?DateTimeImmutable $value): ?string
    {
        return $value === null ? null : Time::format($value);
    }

    /** @return array<string, mixed> */
    public static function user(User $u): array
    {
        return ['id' => $u->id, 'email' => $u->email, 'displayName' => $u->displayName, 'locale' => $u->locale];
    }

    /** @return array<string, mixed> */
    public static function organization(Organization $o): array
    {
        return ['id' => $o->id, 'name' => $o->name, 'slug' => $o->slug, 'locale' => $o->locale, 'createdAt' => self::ts($o->createdAt)];
    }

    /** @return array<string, mixed> */
    public static function membership(Store $store, Membership $m): array
    {
        $u = $store->users[$m->userId];

        return [
            'orgId' => $m->orgId, 'userId' => $m->userId, 'role' => $m->role,
            'displayName' => $u->displayName, 'email' => $u->email,
            'version' => $m->version, 'createdAt' => self::ts($m->createdAt),
        ];
    }

    public static function invitationStatus(Invitation $i, DateTimeImmutable $now): string
    {
        return $i->status === 'pending' && $i->expiresAt <= $now ? 'expired' : $i->status;
    }

    /** @return array<string, mixed> */
    public static function invitation(Invitation $i, DateTimeImmutable $now): array
    {
        return [
            'id' => $i->id, 'orgId' => $i->orgId, 'email' => $i->email, 'role' => $i->role,
            'status' => self::invitationStatus($i, $now),
            'createdAt' => self::ts($i->createdAt), 'expiresAt' => self::ts($i->expiresAt),
        ];
    }

    /** @return array<string, mixed> */
    public static function myInvitation(Store $store, Invitation $i, DateTimeImmutable $now): array
    {
        return self::invitation($i, $now) + ['orgName' => $store->orgs[$i->orgId]->name];
    }

    /** @return array<string, mixed> */
    public static function venue(Venue $v): array
    {
        return [
            'id' => $v->id, 'orgId' => $v->orgId, 'name' => $v->name, 'address' => $v->address,
            'timezone' => $v->timezone, 'version' => $v->version,
            'createdAt' => self::ts($v->createdAt), 'updatedAt' => self::ts($v->updatedAt),
        ];
    }

    /** @return array{0: int, 1: int} */
    public static function counters(Store $store, string $eventId): array
    {
        $pairs = [];
        foreach ($store->eventBookings($eventId) as $b) {
            $pairs[] = [$b->status, $b->seats];
        }
        $counters = Rules::counters($pairs);

        return [(int) $counters[0], (int) $counters[1]];
    }

    /** @return array<string, mixed> */
    public static function event(Store $store, Event $e, DateTimeImmutable $now): array
    {
        [$taken, $waiting] = self::counters($store, $e->id);

        return [
            'id' => $e->id, 'orgId' => $e->orgId, 'venueId' => $e->venueId, 'title' => $e->title,
            'description' => $e->description, 'start' => self::ts($e->start), 'end' => self::ts($e->end),
            'capacity' => $e->capacity, 'waitlistEnabled' => $e->waitlistEnabled,
            'cancellationWindowMinutes' => $e->cancellationWindowMinutes,
            'status' => Rules::wireEventStatus($e->status, $e->end, $now),
            'seatsTaken' => $taken, 'waitlistTaken' => $waiting, 'version' => $e->version,
            'createdAt' => self::ts($e->createdAt), 'updatedAt' => self::ts($e->updatedAt),
        ];
    }

    /** @return array<string, mixed> */
    public static function availability(Store $store, Event $e, DateTimeImmutable $now): array
    {
        [$taken, $waiting] = self::counters($store, $e->id);

        return [
            'eventId' => $e->id,
            'status' => Rules::wireEventStatus($e->status, $e->end, $now),
            'capacity' => $e->capacity,
            'seatsTaken' => $taken,
            'seatsAvailable' => max(0, $e->capacity - $taken),
            'waitlistEnabled' => $e->waitlistEnabled,
            'waitlistCapacity' => Rules::waitlistCapacity($e->capacity, $e->waitlistEnabled),
            'waitlistTaken' => $waiting,
            'version' => $e->version,
        ];
    }

    /** @param  array<string, mixed>  $data */
    public static function availabilityEtag(array $data): string
    {
        $key = sprintf('%s:%s:%s:%s:%s', $data['eventId'], $data['version'], $data['seatsTaken'], $data['waitlistTaken'], $data['status']);

        return '"'.substr(hash('sha256', $key), 0, 16).'"';
    }

    /** @return list<Booking> waitlisted bookings in FIFO order */
    public static function fifoWaitlist(Store $store, string $eventId): array
    {
        $waiting = array_values(array_filter($store->eventBookings($eventId), fn (Booking $b): bool => $b->status === 'waitlisted'));
        usort($waiting, fn (Booking $a, Booking $b): int => [$a->createdAt, $a->seq] <=> [$b->createdAt, $b->seq]);

        return $waiting;
    }

    /** @return array<string, mixed> */
    public static function booking(Store $store, Booking $b, ?int $position = null, bool $known = false): array
    {
        if (! $known) {
            $position = null;
            if ($b->status === 'waitlisted') {
                foreach (self::fifoWaitlist($store, $b->eventId) as $index => $other) {
                    if ($other->id === $b->id) {
                        $position = $index + 1;
                        break;
                    }
                }
            }
        }

        return [
            'id' => $b->id, 'orgId' => $b->orgId, 'eventId' => $b->eventId, 'userId' => $b->userId,
            'seats' => $b->seats, 'status' => $b->status, 'waitlistPosition' => $position,
            'createdAt' => self::ts($b->createdAt), 'updatedAt' => self::ts($b->updatedAt),
            'cancelledAt' => self::ts($b->cancelledAt), 'checkedInAt' => self::ts($b->checkedInAt),
        ];
    }

    /**
     * @param  list<Booking>  $items
     * @return list<array<string, mixed>>
     */
    public static function bookings(Store $store, array $items): array
    {
        $positions = [];
        $out = [];
        foreach ($items as $b) {
            if (! isset($positions[$b->eventId])) {
                $positions[$b->eventId] = [];
                foreach (self::fifoWaitlist($store, $b->eventId) as $index => $w) {
                    $positions[$b->eventId][$w->id] = $index + 1;
                }
            }
            $out[] = self::booking($store, $b, $positions[$b->eventId][$b->id] ?? null, true);
        }

        return $out;
    }

    /** @return array<string, mixed> */
    public static function webhook(WebhookSubscription $w): array
    {
        return [
            'id' => $w->id, 'orgId' => $w->orgId, 'url' => $w->url, 'events' => $w->events,
            'description' => $w->description, 'active' => $w->active, 'version' => $w->version,
            'createdAt' => self::ts($w->createdAt),
        ];
    }

    /** @return array<string, mixed> */
    public static function delivery(Delivery $d): array
    {
        return [
            'id' => $d->id, 'webhookId' => $d->webhookId, 'eventType' => $d->eventType,
            'payloadId' => $d->payloadId, 'status' => $d->status, 'attempts' => $d->attempts,
            'responseStatus' => $d->responseStatus, 'lastAttemptAt' => self::ts($d->lastAttemptAt),
            'nextAttemptAt' => self::ts($d->nextAttemptAt), 'createdAt' => self::ts($d->createdAt),
        ];
    }

    /** @return array<string, mixed> */
    public static function audit(AuditEntry $a): array
    {
        return [
            'id' => $a->id, 'at' => self::ts($a->at), 'actorId' => $a->actorId, 'action' => $a->action,
            'resourceType' => $a->resourceType, 'resourceId' => $a->resourceId,
            'patch' => $a->patch, 'traceId' => $a->traceId,
        ];
    }
}
