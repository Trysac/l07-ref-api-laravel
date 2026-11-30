<?php

declare(strict_types=1);

use App\Application\Errors\FieldError;
use App\Infrastructure\Contract\SchemaValidator;

function contractValidator(): SchemaValidator
{
    $openapi = json_decode((string) file_get_contents(__DIR__.'/../../../resources/contract/openapi.json'), true, flags: JSON_THROW_ON_ERROR);

    return new SchemaValidator($openapi);
}

/** @return list<array{string, string}> */
function pairs(string $schema, string $json): array
{
    return array_map(
        fn (FieldError $e): array => [$e->field, $e->key],
        contractValidator()->errors($schema, json_decode($json, false, flags: JSON_THROW_ON_ERROR)),
    );
}

it('accepts a valid body', function () {
    expect(pairs('BookingCreate', '{"seats":2}'))->toBe([])
        ->and(pairs('RegisterRequest', '{"email":"a@b.example","password":"long-enough-pw","displayName":"A","locale":"es"}'))->toBe([]);
});

it('reports missing, unknown, type and range errors by JSON pointer', function () {
    expect(pairs('BookingCreate', '{}'))->toBe([['/seats', 'required']])
        ->and(pairs('BookingCreate', '{"seats":2,"x":1}'))->toBe([['/x', 'unknown']])
        ->and(pairs('BookingCreate', '{"seats":"2"}'))->toBe([['/seats', 'type']])
        ->and(pairs('BookingCreate', '{"seats":2.5}'))->toBe([['/seats', 'type']])
        ->and(pairs('BookingCreate', '{"seats":7}'))->toBe([['/seats', 'range']])
        ->and(pairs('BookingCreate', '{"seats":0}'))->toBe([['/seats', 'range']])
        ->and(pairs('BookingCreate', '[]'))->toBe([['', 'type']]);
});

it('treats 2.0 as an integer like JSON Schema does', function () {
    expect(pairs('BookingCreate', '{"seats":2.0}'))->toBe([]);
});

it('checks formats, lengths, patterns, enums and unique items, sorted by pointer', function () {
    expect(pairs('RegisterRequest', '{"email":"nope","password":"short","displayName":"","locale":"fr"}'))
        ->toBe([['/displayName', 'length'], ['/email', 'format'], ['/locale', 'enum'], ['/password', 'length']])
        ->and(pairs('WebhookSubscriptionCreate', '{"url":"ftp://x.example/h","events":["booking.confirmed","booking.confirmed"]}'))
        ->toBe([['/events', 'unique'], ['/url', 'pattern']])
        ->and(pairs('WebhookSubscriptionCreate', '{"url":"https://x.example/h","events":[]}'))->toBe([['/events', 'length']])
        ->and(pairs('WebhookSubscriptionCreate', '{"url":"https://x.example/h","events":["nope"]}'))->toBe([['/events/0', 'enum']])
        ->and(pairs('EventCreate', '{"venueId":"x","title":"T","start":"2027-03-01","end":"2027-03-01T12:00:00Z","capacity":10}'))
        ->toBe([['/start', 'format'], ['/venueId', 'format']]);
});

it('accepts null where the type allows it', function () {
    expect(pairs('WebhookSubscriptionCreate', '{"url":"https://x.example/h","events":["booking.confirmed"],"description":null}'))->toBe([]);
});

it('requires at least one property in update schemas', function () {
    expect(pairs('VenueUpdate', '{}'))->toBe([['', 'empty']]);
});
