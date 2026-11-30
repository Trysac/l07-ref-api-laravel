<?php

declare(strict_types=1);

namespace App\Application;

use App\Application\Errors\FieldError;
use App\Application\Errors\ProblemError;
use App\Application\Model\AuditEntry;
use App\Application\Model\Booking;
use App\Application\Model\Delivery;
use App\Application\Model\Event;
use App\Application\Model\Membership;
use App\Application\Model\Organization;
use App\Application\Model\User;
use App\Application\Operations\AuthOperations;
use App\Application\Operations\BookingOperations;
use App\Application\Operations\IntegrationOperations;
use App\Application\Operations\OrganizationOperations;
use App\Application\Operations\VenueEventOperations;
use App\Application\Ports\Clock;
use App\Application\Ports\IdGenerator;
use App\Application\Ports\Notifier;
use App\Application\Ports\PasswordHasher;
use App\Application\Ports\ProblemRenderer;
use App\Application\Ports\SecretSealer;
use App\Application\Ports\Signer;
use App\Application\Ports\TokenIssuer;
use App\Application\Ports\UrlPolicy;
use App\Application\Request\Context;
use App\Domain\Time;
use DateTimeImmutable;
use InvalidArgumentException;

/**
 * The use cases of the Aforo API: one method per operation over one in-memory store.
 *
 * The HTTP adapter loads the store, holds the database lock for the whole request and saves
 * the store afterwards (ADR 0006), so every use case sees and changes a consistent state.
 */
final class Aforo
{
    use AuthOperations;
    use BookingOperations;
    use IntegrationOperations;
    use OrganizationOperations;
    use VenueEventOperations;

    public const API = '/api/v1';

    public const MAX_ETAG_HEADER = 128;

    public const BOOKING_STATUSES = ['confirmed', 'waitlisted', 'cancelled', 'checked_in'];

    public const EVENT_STATUSES = ['draft', 'published', 'cancelled', 'finished'];

    public const INVITATION_STATUSES = ['pending', 'accepted', 'revoked', 'expired'];

    public const AUDIT_TYPES = ['organization', 'membership', 'invitation', 'venue', 'event', 'booking', 'webhook', 'calendar_token'];

    public const STAFF = ['staff', 'owner'];

    public const OWNER = ['owner'];

    private const UUID = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i';

    public Store $store;

    public Metrics $metrics;

    /**
     * @param  array<string, mixed>  $seed
     */
    public function __construct(
        private readonly Clock $clock,
        private readonly TokenIssuer $issuer,
        private readonly PasswordHasher $hasher,
        private readonly Signer $signer,
        private readonly SecretSealer $box,
        private readonly IdGenerator $ids,
        private readonly ProblemRenderer $renderer,
        private readonly Notifier $notifier,
        private readonly UrlPolicy $urls,
        private readonly array $seed,
        private readonly string $seedPasswordHash,
    ) {
        $this->store = $this->freshStore();
        $this->metrics = new Metrics;
    }

    public function freshStore(): Store
    {
        return SeedLoader::load($this->seed, $this->seedPasswordHash, $this->box);
    }

    public function now(): DateTimeImmutable
    {
        return $this->clock->now();
    }

    public function issuer(): TokenIssuer
    {
        return $this->issuer;
    }

    public static function isUuid(string $value): bool
    {
        return preg_match(self::UUID, $value) === 1;
    }

    /** Spec §3.1 step 1: a valid ES256 bearer token of an existing user, else 401. */
    public function authenticate(?string $authorization): User
    {
        if ($authorization === null || ! str_starts_with($authorization, 'Bearer ')) {
            throw new ProblemError('unauthorized');
        }
        $token = trim(substr($authorization, strlen('Bearer ')));
        $userId = $token === '' ? null : $this->issuer->verify($token, $this->now());
        $user = $userId === null ? null : ($this->store->users[$userId] ?? null);
        if ($user === null) {
            throw new ProblemError('unauthorized');
        }

        return $user;
    }

    // ------------------------------------------------------------------ access

    /** @return array{0: Organization, 1: Membership} */
    private function member(Context $ctx, string $orgId): array
    {
        $org = $this->store->orgs[$orgId] ?? null;
        $membership = $this->store->membership($orgId, $ctx->user());
        if ($org === null || $membership === null) {
            throw ProblemError::notFound();
        }

        return [$org, $membership];
    }

    /** @param  list<string>  $roles */
    private static function requireRole(Membership $membership, array $roles): void
    {
        if (! in_array($membership->role, $roles, true)) {
            throw ProblemError::forbidden();
        }
    }

    private function visibleEvent(Membership $membership, string $eventId): Event
    {
        $event = $this->store->events[$eventId] ?? null;
        if ($event === null || $event->orgId !== $membership->orgId) {
            throw ProblemError::notFound();
        }
        if ($event->status === 'draft' && $membership->role === 'member') {
            throw ProblemError::notFound();
        }

        return $event;
    }

    private function visibleBooking(Context $ctx, Membership $membership, string $bookingId): Booking
    {
        $booking = $this->store->bookings[$bookingId] ?? null;
        if ($booking === null || $booking->orgId !== $membership->orgId) {
            throw ProblemError::notFound();
        }
        if ($membership->role === 'member' && $booking->userId !== $ctx->userId) {
            throw ProblemError::notFound();
        }

        return $booking;
    }

    /** @return list<string> entity tags of a header value, `W/` prefixes removed */
    private static function tags(string $header): array
    {
        return array_map(static function (string $tag): string {
            $tag = trim($tag);

            return str_starts_with($tag, 'W/') ? substr($tag, 2) : $tag;
        }, explode(',', $header));
    }

    /** Spec §3.4 / RN-09: missing `If-Match` → 428, stale → 412. */
    private static function ifMatch(Context $ctx, string $current): void
    {
        $header = $ctx->header('if-match');
        if ($header !== null) {
            $length = mb_strlen($header);
            if ($length < 1 || $length > self::MAX_ETAG_HEADER) {
                throw ProblemError::malformed('If-Match', 'length');
            }
        }
        if ($header === null || trim($header) === '') {
            throw new ProblemError('precondition-required');
        }
        $tags = self::tags($header);
        if (! in_array('*', $tags, true) && ! in_array($current, $tags, true)) {
            throw new ProblemError('precondition-failed');
        }
    }

    /** @param  list<array<string, mixed>>  $patch */
    private function audit(Context $ctx, string $orgId, string $action, string $type, string $resourceId, array $patch, bool $system = false): void
    {
        $this->store->audit[] = new AuditEntry(
            $this->ids->next(), $orgId, $this->now(), $system ? null : $ctx->userId,
            $action, $type, $resourceId, $patch, $ctx->traceId, $this->store->nextSeq(),
        );
    }

    /**
     * Transactional outbox (spec §3.6): deliveries are created with the change.
     *
     * @param  array<string, mixed>  $data
     */
    private function emit(string $orgId, string $type, string $resourceId, array $data): void
    {
        $subscriptions = array_values(array_filter(
            $this->store->webhooks,
            static fn ($w): bool => $w->orgId === $orgId && $w->active && in_array($type, $w->events, true),
        ));
        if ($subscriptions === []) {
            return;
        }
        usort($subscriptions, static fn ($a, $b): int => $a->seq <=> $b->seq);
        $now = $this->now();
        $payloadId = $this->ids->next();
        $body = self::json(['id' => $payloadId, 'type' => $type, 'occurredAt' => Time::format($now), 'orgId' => $orgId, 'data' => $data]);
        foreach ($subscriptions as $subscription) {
            $delivery = new Delivery(
                $this->ids->next(), $subscription->id, $orgId, $type, $payloadId, $resourceId, $body,
                'pending', 0, null, null, $now, $now, $this->store->nextSeq(), $this->clock->monotonic(),
            );
            $this->store->deliveries[$delivery->id] = $delivery;
        }
        $this->notifier->wake();
    }

    /** Compact JSON with unescaped unicode and slashes, as on the wire. */
    public static function json(mixed $value): string
    {
        return (string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
    }

    // ------------------------------------------------------------------ pagination

    private static function limit(Context $ctx): int
    {
        $raw = $ctx->query['limit'] ?? null;
        if ($raw === null) {
            return 20;
        }
        if (preg_match('/^[0-9]+$/', $raw) !== 1 || (int) $raw < 1 || (int) $raw > 100) {
            throw ProblemError::malformed('limit', 'range');
        }

        return (int) $raw;
    }

    /**
     * Offset pagination behind an HMAC-signed opaque cursor bound to the query.
     *
     * @template T
     *
     * @param  list<T>  $items
     * @param  callable(list<T>): list<array<string, mixed>>  $render
     * @return array{data: list<array<string, mixed>>, nextCursor: ?string}
     */
    private function page(Context $ctx, string $scope, array $items, callable $render): array
    {
        $limit = self::limit($ctx);
        $filters = [];
        foreach ($ctx->query as $key => $value) {
            if ($key !== 'limit' && $key !== 'cursor') {
                $filters[] = [(string) $key, $value];
            }
        }
        sort($filters);
        $bound = $scope.'?'.self::json($filters);
        $offset = 0;
        $raw = $ctx->query['cursor'] ?? null;
        if ($raw !== null) {
            $payload = $this->signer->verify($raw);
            $decoded = $payload === null ? null : json_decode($payload, true);
            if (! is_array($decoded) || ($decoded['s'] ?? null) !== $bound || ! is_int($decoded['o'] ?? null) || $decoded['o'] < 0) {
                throw new ProblemError('invalid-cursor');
            }
            $offset = $decoded['o'];
        }
        $chunk = array_slice($items, $offset, $limit);
        $next = null;
        if ($offset + $limit < count($items)) {
            $next = $this->signer->sign(self::json(['s' => $bound, 'o' => $offset + $limit]));
        }

        return ['data' => $render($chunk), 'nextCursor' => $next];
    }

    /** @param  list<string>  $allowed */
    private static function enumParam(Context $ctx, string $name, array $allowed): ?string
    {
        $value = $ctx->query[$name] ?? null;
        if ($value !== null && ! in_array($value, $allowed, true)) {
            throw ProblemError::malformed($name, 'enum');
        }

        return $value;
    }

    private static function uuidParam(Context $ctx, string $name): ?string
    {
        $value = $ctx->query[$name] ?? null;
        if ($value !== null && ! self::isUuid($value)) {
            throw ProblemError::malformed($name, 'format');
        }

        return $value === null ? null : strtolower($value);
    }

    private static function timeParam(Context $ctx, string $name): ?DateTimeImmutable
    {
        $value = $ctx->query[$name] ?? null;
        if ($value === null) {
            return null;
        }
        try {
            return Time::parse($value);
        } catch (InvalidArgumentException) {
            throw ProblemError::malformed($name, 'format');
        }
    }

    /** @param  list<FieldError>  $errors */
    private static function failIf(array $errors): void
    {
        if ($errors !== []) {
            throw new ProblemError('validation-failed', errors: $errors);
        }
    }
}
