<?php

declare(strict_types=1);

namespace App\Application;

use App\Application\Model\AuditEntry;
use App\Application\Model\Booking;
use App\Application\Model\CalendarToken;
use App\Application\Model\Delivery;
use App\Application\Model\Event;
use App\Application\Model\IdempotencyRecord;
use App\Application\Model\Invitation;
use App\Application\Model\Membership;
use App\Application\Model\Organization;
use App\Application\Model\RefreshToken;
use App\Application\Model\User;
use App\Application\Model\Venue;
use App\Application\Model\WebhookSubscription;

/**
 * The whole application state; persisted as one snapshot per request (ADR 0006).
 */
final class Store
{
    /** @var array<string, Organization> */
    public array $orgs = [];

    /** @var array<string, User> */
    public array $users = [];

    /** @var array<string, string> lower-cased email => user id */
    public array $usersByEmail = [];

    /** @var array<string, Membership> "org|user" => membership */
    public array $memberships = [];

    /** @var array<string, Invitation> */
    public array $invitations = [];

    /** @var array<string, string> "org|email" => id of the latest invitation (RN-15) */
    public array $invitationsByEmail = [];

    /** @var array<string, Venue> */
    public array $venues = [];

    /** @var array<string, Event> */
    public array $events = [];

    /** @var array<string, Booking> */
    public array $bookings = [];

    /** @var array<string, list<string>> event id => booking ids in creation order */
    public array $bookingsByEvent = [];

    /** @var array<string, WebhookSubscription> */
    public array $webhooks = [];

    /** @var array<string, Delivery> */
    public array $deliveries = [];

    /** @var list<AuditEntry> */
    public array $audit = [];

    /** @var array<string, CalendarToken> */
    public array $calendarTokens = [];

    /** @var array<string, RefreshToken> sha256 hex of the token => record */
    public array $refreshTokens = [];

    /** @var array<string, true> */
    public array $revokedFamilies = [];

    /** @var array<string, IdempotencyRecord> "user|key" => record */
    public array $idempotency = [];

    public string $seedVersion = '';

    private int $seq = 0;

    public function nextSeq(): int
    {
        return ++$this->seq;
    }

    public function addUser(User $user): void
    {
        $this->users[$user->id] = $user;
        $this->usersByEmail[strtolower($user->email)] = $user->id;
    }

    public function addBooking(Booking $booking): void
    {
        $this->bookings[$booking->id] = $booking;
        $this->bookingsByEvent[$booking->eventId][] = $booking->id;
    }

    /** @return list<Booking> */
    public function eventBookings(string $eventId): array
    {
        $out = [];
        foreach ($this->bookingsByEvent[$eventId] ?? [] as $id) {
            if (isset($this->bookings[$id])) {
                $out[] = $this->bookings[$id];
            }
        }

        return $out;
    }

    public function membership(string $orgId, string $userId): ?Membership
    {
        return $this->memberships[$orgId.'|'.$userId] ?? null;
    }
}
