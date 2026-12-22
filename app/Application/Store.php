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
use App\Domain\Rules;

/**
 * The whole application state as keyed tables (ADR 0006, ADR 0009). On SQLite it is serialized as
 * one snapshot per unit of work; on MySQL every table reads and writes its own rows.
 */
final class Store
{
    /** Tables in a fixed order (MySQL writes them in this order). */
    public const TABLES = [
        'users', 'usersByEmail', 'orgs', 'memberships', 'invitations', 'invitationsByEmail', 'venues',
        'events', 'bookings', 'webhooks', 'deliveries', 'audit', 'calendarTokens', 'refreshTokens',
        'revokedFamilies', 'idempotency',
    ];

    /** @var Table<Organization> */
    public Table $orgs;

    /** @var Table<User> */
    public Table $users;

    /** @var Table<string> lower-cased email => user id */
    public Table $usersByEmail;

    /** @var Table<Membership> "org|user" => membership */
    public Table $memberships;

    /** @var Table<Invitation> */
    public Table $invitations;

    /** @var Table<string> "org|email" => id of the latest invitation (RN-15) */
    public Table $invitationsByEmail;

    /** @var Table<Venue> */
    public Table $venues;

    /** @var Table<Event> */
    public Table $events;

    /** @var Table<Booking> */
    public Table $bookings;

    /** @var Table<WebhookSubscription> */
    public Table $webhooks;

    /** @var Table<Delivery> */
    public Table $deliveries;

    /** @var Table<AuditEntry> audit entry id => entry */
    public Table $audit;

    /** @var Table<CalendarToken> */
    public Table $calendarTokens;

    /** @var Table<RefreshToken> sha256 hex of the token => record */
    public Table $refreshTokens;

    /** @var Table<bool> */
    public Table $revokedFamilies;

    /** @var Table<IdempotencyRecord> "user|key" => record */
    public Table $idempotency;

    public string $seedVersion = '';

    private int $seq = 0;

    /** Left in the block handed out by {@see self::$allocator}. */
    private int $seqLeft = 0;

    /**
     * Hands out a block of {@see self::SEQ_BLOCK} sequence values when several processes share
     * the store (MySQL); null keeps the counter in the store itself.
     *
     * @var (\Closure(): int)|null
     */
    private ?\Closure $allocator = null;

    public const SEQ_BLOCK = 1 << 20;

    /** @param  (\Closure(string): Table<mixed>)|null  $tables  builds each table (MySQL) */
    public function __construct(?\Closure $tables = null)
    {
        foreach (self::TABLES as $name) {
            $this->{$name} = $tables === null ? new Table : $tables($name);
        }
    }

    /** @param  \Closure(): int  $allocator  returns the first value of a fresh block */
    public function allocateSeqWith(\Closure $allocator): void
    {
        $this->allocator = $allocator;
        $this->seqLeft = 0;
    }

    public function nextSeq(): int
    {
        if ($this->allocator === null) {
            return ++$this->seq;
        }
        if ($this->seqLeft === 0) {
            $this->seq = ($this->allocator)();
            $this->seqLeft = self::SEQ_BLOCK;
        }
        $this->seqLeft--;

        return $this->seq++;
    }

    public function addUser(User $user): void
    {
        $this->users[$user->id] = $user;
        $this->usersByEmail[strtolower($user->email)] = $user->id;
    }

    public function addBooking(Booking $booking): void
    {
        $this->bookings[$booking->id] = $booking;
    }

    /** @return list<Booking> the event's bookings in creation order */
    public function eventBookings(string $eventId): array
    {
        $out = $this->bookings->where('eventId', $eventId);
        usort($out, static fn (Booking $a, Booking $b): int => $a->seq <=> $b->seq);

        return $out;
    }

    /**
     * Seats taken and waitlist seats of an event (RN-04). On MySQL the event row carries both counts,
     * kept in step by every unit that writes bookings (ADR 0010), so a list of events needs no
     * bookings query; a unit that holds bookings of the event counts them itself, as SQLite does.
     *
     * @return array{0: int, 1: int}
     */
    public function eventCounters(string $eventId): array
    {
        $stored = $this->events->derived($eventId);
        if ($stored !== null && ! $this->bookings->holds('eventId', $eventId)) {
            return [$stored['seats_taken'] ?? 0, $stored['waitlist_taken'] ?? 0];
        }
        $pairs = [];
        foreach ($this->bookings->where('eventId', $eventId) as $b) {
            $pairs[] = [$b->status, $b->seats];
        }
        $counters = Rules::counters($pairs);

        return [(int) $counters[0], (int) $counters[1]];
    }

    /**
     * Drops state that can no longer change any answer (bounded state, docker phase D7): expired
     * idempotency records (24 h) and refresh tokens (14 d), revoked token families no token points
     * to any more, and audit entries older than the retention. Returns how many of each it dropped.
     *
     * @return array{idempotency: int, refreshTokens: int, revokedFamilies: int, audit: int}
     */
    public function prune(\DateTimeImmutable $now, int $auditRetentionDays): array
    {
        $idempotency = $this->idempotency->deleteBefore('expiresAt', $now, true);
        $refreshTokens = $this->refreshTokens->deleteBefore('expiresAt', $now, true);
        $revokedFamilies = $this->revokedFamilies->deleteUnreferenced($this->refreshTokens, 'familyId');
        $audit = 0;
        if ($auditRetentionDays > 0) {
            $audit = $this->audit->deleteBefore('at', $now->sub(new \DateInterval('P'.$auditRetentionDays.'D')), false);
        }

        return ['idempotency' => $idempotency, 'refreshTokens' => $refreshTokens, 'revokedFamilies' => $revokedFamilies, 'audit' => $audit];
    }

    public function membership(string $orgId, string $userId): ?Membership
    {
        return $this->memberships[$orgId.'|'.$userId] ?? null;
    }

    /** @return array<string, mixed> */
    public function __serialize(): array
    {
        $data = ['seedVersion' => $this->seedVersion, 'seq' => $this->seq];
        foreach (self::TABLES as $name) {
            $data[$name] = $this->{$name}->all();
        }

        return $data;
    }

    /**
     * Reads this format and the one before ADR 0009 (plain arrays, the audit as a list,
     * `bookingsByEvent`), so stored SQLite snapshots keep working.
     *
     * @param  array<string, mixed>  $data
     */
    public function __unserialize(array $data): void
    {
        $this->seedVersion = is_string($data['seedVersion'] ?? null) ? $data['seedVersion'] : '';
        $seq = $data['seq'] ?? $data["\0".self::class."\0seq"] ?? 0;
        $this->seq = is_int($seq) ? $seq : 0;
        foreach (self::TABLES as $name) {
            $rows = $data[$name] ?? [];
            $rows = $rows instanceof Table ? $rows->all() : (is_array($rows) ? $rows : []);
            if ($name === 'audit' && array_is_list($rows)) {
                $keyed = [];
                foreach ($rows as $entry) {
                    if ($entry instanceof AuditEntry) {
                        $keyed[$entry->id] = $entry;
                    }
                }
                $rows = $keyed;
            }
            $this->{$name} = new Table($rows);
        }
    }
}
