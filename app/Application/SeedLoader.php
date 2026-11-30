<?php

declare(strict_types=1);

namespace App\Application;

use App\Application\Model\Booking;
use App\Application\Model\Event;
use App\Application\Model\Membership;
use App\Application\Model\Organization;
use App\Application\Model\User;
use App\Application\Model\Venue;
use App\Application\Model\WebhookSubscription;
use App\Application\Ports\SecretSealer;
use App\Domain\Time;

/**
 * Builds a fresh store from `seed-v1.json`; every seed user shares one password hash.
 */
final class SeedLoader
{
    /**
     * @param  array<string, mixed>  $seed
     */
    public static function load(array $seed, string $passwordHash, SecretSealer $box): Store
    {
        $store = new Store;
        $store->seedVersion = (string) $seed['version'];

        foreach (self::rows($seed, 'users') as $raw) {
            $store->addUser(new User(
                (string) $raw['id'], (string) $raw['email'], (string) $raw['displayName'],
                (string) $raw['locale'], $passwordHash, $store->nextSeq(),
            ));
        }
        foreach (self::rows($seed, 'organizations') as $raw) {
            $store->orgs[(string) $raw['id']] = new Organization(
                (string) $raw['id'], (string) $raw['name'], (string) $raw['slug'], (string) $raw['locale'],
                Time::parse((string) $raw['createdAt']), $store->nextSeq(),
            );
        }
        foreach (self::rows($seed, 'memberships') as $raw) {
            $store->memberships[$raw['orgId'].'|'.$raw['userId']] = new Membership(
                (string) $raw['orgId'], (string) $raw['userId'], (string) $raw['role'],
                (int) ($raw['version'] ?? 1), Time::parse((string) $raw['createdAt']), $store->nextSeq(),
            );
        }
        foreach (self::rows($seed, 'venues') as $raw) {
            $store->venues[(string) $raw['id']] = new Venue(
                (string) $raw['id'], (string) $raw['orgId'], (string) $raw['name'],
                isset($raw['address']) ? (string) $raw['address'] : null, (string) $raw['timezone'],
                (int) ($raw['version'] ?? 1), Time::parse((string) $raw['createdAt']),
                Time::parse((string) $raw['updatedAt']), $store->nextSeq(),
            );
        }
        foreach (self::rows($seed, 'events') as $raw) {
            $store->events[(string) $raw['id']] = new Event(
                (string) $raw['id'], (string) $raw['orgId'], (string) $raw['venueId'], (string) $raw['title'],
                isset($raw['description']) ? (string) $raw['description'] : null,
                Time::parse((string) $raw['start']), Time::parse((string) $raw['end']),
                (int) $raw['capacity'], (bool) $raw['waitlistEnabled'],
                (int) ($raw['cancellationWindowMinutes'] ?? 120), (string) $raw['status'],
                (int) ($raw['version'] ?? 1), Time::parse((string) $raw['createdAt']),
                Time::parse((string) $raw['updatedAt']), $store->nextSeq(),
            );
        }
        foreach (self::rows($seed, 'bookings') as $raw) {
            $store->addBooking(new Booking(
                (string) $raw['id'], (string) $raw['orgId'], (string) $raw['eventId'], (string) $raw['userId'],
                (int) $raw['seats'], (string) $raw['status'],
                Time::parse((string) $raw['createdAt']), Time::parse((string) $raw['updatedAt']),
                empty($raw['cancelledAt']) ? null : Time::parse((string) $raw['cancelledAt']),
                empty($raw['checkedInAt']) ? null : Time::parse((string) $raw['checkedInAt']),
                $store->nextSeq(),
            ));
        }
        foreach (self::rows($seed, 'webhookSubscriptions') as $raw) {
            $store->webhooks[(string) $raw['id']] = new WebhookSubscription(
                (string) $raw['id'], (string) $raw['orgId'], (string) $raw['url'],
                array_values(array_map(strval(...), (array) $raw['events'])),
                $box->seal((string) $raw['secret']),
                isset($raw['description']) ? (string) $raw['description'] : null,
                (bool) ($raw['active'] ?? true), (int) ($raw['version'] ?? 1),
                Time::parse((string) $raw['createdAt']), $store->nextSeq(),
            );
        }

        return $store;
    }

    /**
     * @param  array<string, mixed>  $seed
     * @return list<array<string, mixed>>
     */
    private static function rows(array $seed, string $name): array
    {
        $rows = $seed[$name] ?? [];

        return is_array($rows) ? array_values($rows) : [];
    }
}
