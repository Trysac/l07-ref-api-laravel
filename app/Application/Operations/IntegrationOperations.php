<?php

declare(strict_types=1);

namespace App\Application\Operations;

use App\Application\Errors\ProblemError;
use App\Application\Model\CalendarToken;
use App\Application\Model\Membership;
use App\Application\Model\User;
use App\Application\Model\WebhookSubscription;
use App\Application\Request\Body;
use App\Application\Request\Context;
use App\Application\Request\Reply;
use App\Application\Views;
use App\Domain\Etag;
use App\Domain\FeedEvent;
use App\Domain\Ical;
use App\Domain\JsonPatch;
use App\Domain\Rules;
use App\Domain\Time;

/**
 * Calendar feed, webhooks, audit log and the test-mode endpoints (spec §3.5–§3.8).
 */
trait IntegrationOperations
{
    // ------------------------------------------------------------------ calendar

    /** @param  array<string, string>  $p */
    public function createCalendarToken(Context $ctx, Body $body, array $p): Reply
    {
        [, $me] = $this->member($ctx, $p['orgId']);
        self::requireRole($me, self::OWNER);
        $record = new CalendarToken($this->ids->next(), $me->orgId, $this->now());
        $this->store->calendarTokens[$record->id] = $record;
        $token = $this->signer->sign(self::json(['o' => $me->orgId, 't' => $record->id]));
        $created = Time::format($record->createdAt);
        $this->audit($ctx, $me->orgId, 'calendar_token.create', 'calendar_token', $record->id, JsonPatch::creation(['id' => $record->id, 'orgId' => $me->orgId, 'createdAt' => $created]));

        return new Reply(201, [
            'id' => $record->id,
            'token' => $token,
            'url' => self::API.'/orgs/'.$me->orgId.'/calendar.ics?token='.$token,
            'createdAt' => $created,
        ]);
    }

    /** @param  array<string, string>  $p */
    public function revokeCalendarToken(Context $ctx, Body $body, array $p): Reply
    {
        [, $me] = $this->member($ctx, $p['orgId']);
        $record = $this->store->calendarTokens[$p['tokenId']] ?? null;
        if ($record === null || $record->orgId !== $me->orgId) {
            throw ProblemError::notFound();
        }
        self::requireRole($me, self::OWNER);
        if (! $record->revoked) {
            $record->revoked = true;
            $this->audit($ctx, $me->orgId, 'calendar_token.revoke', 'calendar_token', $record->id, [['op' => 'add', 'path' => '/revoked', 'value' => true]]);
        }

        return new Reply(204);
    }

    /** @param  array<string, string>  $p */
    public function getCalendarFeed(Context $ctx, Body $body, array $p): Reply
    {
        $org = $this->store->orgs[$p['orgId']] ?? null;
        $payload = $this->signer->verify((string) ($ctx->query['token'] ?? ''));
        $decoded = $payload === null ? null : json_decode($payload, true);
        if ($org === null || ! is_array($decoded) || ($decoded['o'] ?? null) !== $org->id || ! is_string($decoded['t'] ?? null)) {
            throw ProblemError::notFound();
        }
        $record = $this->store->calendarTokens[$decoded['t']] ?? null;
        if ($record === null || $record->revoked || $record->orgId !== $org->id) {
            throw ProblemError::notFound();
        }
        $events = array_values(array_filter($this->store->events, static fn ($e): bool => $e->orgId === $org->id && $e->status === 'published'));
        usort($events, static fn ($a, $b): int => [$a->start, $a->seq] <=> [$b->start, $b->seq]);
        $feed = [];
        foreach ($events as $e) {
            $venue = $this->store->venues[$e->venueId];
            $feed[] = new FeedEvent($e->id, $e->title, $e->description, $e->start, $e->end, $venue->timezone, $venue->name, $e->updatedAt);
        }

        return new Reply(200, null, [], Ical::render($org->name, $feed, $this->now()), 'text/calendar; charset=utf-8');
    }

    // ------------------------------------------------------------------ webhooks

    private function webhook(Membership $me, string $webhookId): WebhookSubscription
    {
        $webhook = $this->store->webhooks[$webhookId] ?? null;
        if ($webhook === null || $webhook->orgId !== $me->orgId) {
            throw ProblemError::notFound();
        }
        self::requireRole($me, self::OWNER);

        return $webhook;
    }

    /** @param  array<string, string>  $p */
    public function listWebhooks(Context $ctx, Body $body, array $p): Reply
    {
        [, $me] = $this->member($ctx, $p['orgId']);
        self::requireRole($me, self::OWNER);
        $items = array_values(array_filter($this->store->webhooks, static fn ($w): bool => $w->orgId === $me->orgId));
        usort($items, static fn ($a, $b): int => [$a->createdAt, $a->seq] <=> [$b->createdAt, $b->seq]);

        return new Reply(200, $this->page($ctx, 'webhooks:'.$me->orgId, $items, static fn (array $chunk): array => array_map(Views::webhook(...), $chunk)));
    }

    /** @param  array<string, string>  $p */
    public function createWebhook(Context $ctx, Body $body, array $p): Reply
    {
        [, $me] = $this->member($ctx, $p['orgId']);
        self::requireRole($me, self::OWNER);
        $data = $body->validated('WebhookSubscriptionCreate');
        if (! $this->urls->allowed((string) $data['url'])) {
            throw ProblemError::invalid('/url', 'url_private');
        }
        $secret = 'whsec_'.bin2hex(random_bytes(20));
        /** @var list<string> $events */
        $events = array_values(array_map('strval', (array) $data['events']));
        $description = isset($data['description']) ? (string) $data['description'] : null;
        $webhook = new WebhookSubscription(
            $this->ids->next(), $me->orgId, (string) $data['url'], $events, $this->box->seal($secret),
            $description, true, 1, $this->now(), $this->store->nextSeq(),
        );
        $this->store->webhooks[$webhook->id] = $webhook;
        $this->audit($ctx, $me->orgId, 'webhook.create', 'webhook', $webhook->id, JsonPatch::creation(Views::webhook($webhook)));

        return new Reply(201, Views::webhook($webhook) + ['secret' => $secret], [
            'ETag' => Etag::of($webhook->id, $webhook->version),
            'Location' => self::API.'/orgs/'.$me->orgId.'/webhooks/'.$webhook->id,
        ]);
    }

    /** @param  array<string, string>  $p */
    public function getWebhook(Context $ctx, Body $body, array $p): Reply
    {
        [, $me] = $this->member($ctx, $p['orgId']);
        $webhook = $this->webhook($me, $p['webhookId']);

        return new Reply(200, Views::webhook($webhook), ['ETag' => Etag::of($webhook->id, $webhook->version)]);
    }

    /** @param  array<string, string>  $p */
    public function deleteWebhook(Context $ctx, Body $body, array $p): Reply
    {
        [, $me] = $this->member($ctx, $p['orgId']);
        $webhook = $this->webhook($me, $p['webhookId']);
        self::ifMatch($ctx, Etag::of($webhook->id, $webhook->version));
        unset($this->store->webhooks[$webhook->id]);
        foreach ($this->store->deliveries as $id => $delivery) {
            if ($delivery->webhookId === $webhook->id) {
                unset($this->store->deliveries[$id]);
            }
        }
        $this->audit($ctx, $me->orgId, 'webhook.delete', 'webhook', $webhook->id, JsonPatch::removal());

        return new Reply(204);
    }

    /** @param  array<string, string>  $p */
    public function listWebhookDeliveries(Context $ctx, Body $body, array $p): Reply
    {
        [, $me] = $this->member($ctx, $p['orgId']);
        $webhook = $this->webhook($me, $p['webhookId']);
        $items = array_values(array_filter($this->store->deliveries, static fn ($d): bool => $d->webhookId === $webhook->id));
        usort($items, static fn ($a, $b): int => $b->seq <=> $a->seq);

        return new Reply(200, $this->page($ctx, 'deliveries:'.$webhook->id, $items, static fn (array $chunk): array => array_map(Views::delivery(...), $chunk)));
    }

    /** @param  array<string, string>  $p */
    public function redeliverWebhook(Context $ctx, Body $body, array $p): Reply
    {
        [, $me] = $this->member($ctx, $p['orgId']);
        $webhook = $this->store->webhooks[$p['webhookId']] ?? null;
        $delivery = $this->store->deliveries[$p['deliveryId']] ?? null;
        if ($webhook === null || $webhook->orgId !== $me->orgId || $delivery === null || $delivery->webhookId !== $webhook->id) {
            throw ProblemError::notFound();
        }
        self::requireRole($me, self::OWNER);
        if ($delivery->inFlight) {
            $delivery->redeliverRequested = true;
        } else {
            $delivery->status = 'pending';
            $delivery->nextAttemptAt = $this->now();
            $delivery->dueMonotonic = $this->clock->monotonic();
        }
        $this->notifier->wake();

        return new Reply(202, Views::delivery($delivery));
    }

    // ------------------------------------------------------------------ audit

    /** @param  array<string, string>  $p */
    public function listAudit(Context $ctx, Body $body, array $p): Reply
    {
        [, $me] = $this->member($ctx, $p['orgId']);
        self::requireRole($me, self::OWNER);
        $type = self::enumParam($ctx, 'resourceType', self::AUDIT_TYPES);
        $resource = self::uuidParam($ctx, 'resourceId');
        $items = array_values(array_filter(
            array_reverse($this->store->audit),
            static fn ($a): bool => $a->orgId === $me->orgId && ($type === null || $a->resourceType === $type) && ($resource === null || $a->resourceId === $resource),
        ));

        return new Reply(200, $this->page($ctx, 'audit:'.$me->orgId, $items, static fn (array $chunk): array => array_map(Views::audit(...), $chunk)));
    }

    // ------------------------------------------------------------------ test mode

    /** @param  array<string, string>  $p */
    public function testReset(Context $ctx, Body $body, array $p): Reply
    {
        $this->store = $this->freshStore();

        return new Reply(204);
    }

    /** @param  array<string, string>  $p */
    public function testFingerprint(Context $ctx, Body $body, array $p): Reply
    {
        $now = $this->now();
        $seats = 0;
        $waiting = 0;
        $eventsByStatus = [];
        foreach ($this->store->events as $event) {
            [$taken, $queued] = Views::counters($this->store, $event->id);
            $seats += $taken;
            $waiting += $queued;
            $status = Rules::wireEventStatus($event->status, $event->end, $now);
            $eventsByStatus[$status] = ($eventsByStatus[$status] ?? 0) + 1;
        }
        $bookingsByStatus = [];
        foreach ($this->store->bookings as $booking) {
            $bookingsByStatus[$booking->status] = ($bookingsByStatus[$booking->status] ?? 0) + 1;
        }
        ksort($eventsByStatus);
        ksort($bookingsByStatus);

        return new Reply(200, [
            'seedVersion' => $this->store->seedVersion,
            'counts' => [
                'organizations' => count($this->store->orgs),
                'users' => count($this->store->users),
                'memberships' => count($this->store->memberships),
                'venues' => count($this->store->venues),
                'events' => count($this->store->events),
                'bookings' => count($this->store->bookings),
                'webhookSubscriptions' => count($this->store->webhooks),
            ],
            'checksums' => [
                'seatsTaken' => $seats,
                'waitlistTaken' => $waiting,
                'eventsByStatus' => (object) $eventsByStatus,
                'bookingsByStatus' => (object) $bookingsByStatus,
            ],
        ]);
    }

    /** @param  array<string, string>  $p */
    public function testCreateUsers(Context $ctx, Body $body, array $p): Reply
    {
        $data = $body->validated('TestUsersRequest');
        $orgId = strtolower((string) $data['orgId']);
        if (! isset($this->store->orgs[$orgId])) {
            throw ProblemError::notFound();
        }
        $role = (string) ($data['role'] ?? 'member');
        $emails = [];
        for ($i = 1; $i <= (int) $data['count']; $i++) {
            $email = sprintf('%s-%03d@aforo.example', (string) $data['emailPrefix'], $i);
            if (isset($this->store->usersByEmail[$email])) {
                throw new ProblemError('email-taken');
            }
            $emails[] = $email;
        }
        $now = $this->now();
        $out = [];
        foreach ($emails as $email) {
            $user = new User($this->ids->next(), $email, explode('@', $email)[0], 'en', $this->seedPasswordHash, $this->store->nextSeq());
            $this->store->addUser($user);
            $this->store->memberships[$orgId.'|'.$user->id] = new Membership($orgId, $user->id, $role, 1, $now, $this->store->nextSeq());
            $out[] = ['id' => $user->id, 'email' => $email, 'accessToken' => $this->issuer->issue($user->id, $now)];
        }

        return new Reply(201, ['users' => $out]);
    }
}
