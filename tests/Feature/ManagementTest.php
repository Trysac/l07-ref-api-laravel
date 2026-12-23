<?php

declare(strict_types=1);

// Venues, events and membership through the HTTP API: the happy paths and the guards around them.

const MGMT_ORG = 'a35371ea-7ea7-5fdc-8683-300fcba5912f';

beforeEach(function () {
    $this->post('/__test__/reset')->assertNoContent();
    $token = $this->postJson('/api/v1/auth/login', ['email' => 'ava@aforo.example', 'password' => 'Aforo-Demo-2027!'])
        ->assertOk()->json('accessToken');
    $this->auth = ['Authorization' => 'Bearer '.$token];
    $this->org = '/api/v1/orgs/'.MGMT_ORG;
});

it('creates and updates a venue under optimistic concurrency', function () {
    $this->postJson($this->org.'/venues', ['name' => 'Hall', 'timezone' => 'Mars/Olympus'], $this->auth)
        ->assertStatus(422)->assertJsonPath('code', 'validation-failed');

    $created = $this->postJson($this->org.'/venues', ['name' => 'Hall', 'timezone' => 'America/Lima'], $this->auth)
        ->assertCreated();
    $url = $this->org.'/venues/'.$created->json('id');
    $etag = $created->headers->get('ETag');
    $this->getJson($url, $this->auth)->assertOk()->assertHeader('ETag', $etag)->assertJsonPath('name', 'Hall');
    expect($this->getJson($this->org.'/venues', $this->auth)->assertOk()->json('data.*.id'))->toContain($created->json('id'));

    $this->patchJson($url, ['name' => 'Big hall'], $this->auth)
        ->assertStatus(428)->assertJsonPath('code', 'precondition-required');
    $updated = $this->patchJson($url, ['name' => 'Big hall', 'address' => 'Main 1'], $this->auth + ['If-Match' => $etag])
        ->assertOk()->assertJsonPath('name', 'Big hall')->assertJsonPath('address', 'Main 1');
    expect($updated->headers->get('ETag'))->not->toBe($etag);
    $this->patchJson($url, ['name' => 'Stale'], $this->auth + ['If-Match' => $etag])
        ->assertStatus(412)->assertJsonPath('code', 'precondition-failed');
});

it('takes an event from draft to published to cancelled', function () {
    $venue = $this->postJson($this->org.'/venues', ['name' => 'Hall', 'timezone' => 'America/Lima'], $this->auth)
        ->assertCreated()->json('id');
    $body = ['venueId' => $venue, 'title' => 'Launch night', 'start' => '2027-04-01T18:00:00Z', 'end' => '2027-04-01T20:00:00Z', 'capacity' => 10];

    $this->postJson($this->org.'/events', ['start' => '2027-01-01T10:00:00Z', 'end' => '2027-01-01T09:00:00Z'] + $body, $this->auth)
        ->assertStatus(422)->assertJsonPath('errors.*.field', ['/start', '/end']);

    $created = $this->postJson($this->org.'/events', $body, $this->auth)->assertCreated()->assertJsonPath('status', 'draft');
    $url = $this->org.'/events/'.$created->json('id');

    $published = $this->postJson($url.'/publish', [], $this->auth)->assertOk()->assertJsonPath('status', 'published');
    $this->postJson($url.'/publish', [], $this->auth)->assertStatus(409)->assertJsonPath('code', 'invalid-transition');
    $this->patchJson($url, ['title' => 'Launch', 'capacity' => 20], $this->auth + ['If-Match' => $published->headers->get('ETag')])
        ->assertOk()->assertJsonPath('title', 'Launch')->assertJsonPath('capacity', 20);
    $this->getJson($url, $this->auth)->assertOk()->assertJsonPath('title', 'Launch');

    $availability = $this->getJson($url.'/availability', $this->auth)->assertOk();
    $this->getJson($url.'/availability', $this->auth + ['If-None-Match' => $availability->headers->get('ETag')])
        ->assertStatus(304);

    $found = $this->getJson($this->org.'/events?q=launch&status=published&venueId='.$venue, $this->auth)->assertOk();
    expect($found->json('data.*.id'))->toBe([$created->json('id')]);

    $this->postJson($url.'/cancel', [], $this->auth)->assertOk()->assertJsonPath('status', 'cancelled');
    $this->postJson($url.'/cancel', [], $this->auth)->assertStatus(409)->assertJsonPath('code', 'invalid-transition');
});

it('invites a new user, changes their role and removes them, keeping the last owner', function () {
    $invitation = $this->postJson($this->org.'/members', ['email' => 'neo@example.test', 'role' => 'member'], $this->auth)
        ->assertStatus(202)->json('id');
    expect($this->getJson($this->org.'/invitations?status=pending', $this->auth)->assertOk()->json('data.*.id'))
        ->toContain($invitation);

    $neo = $this->postJson('/api/v1/auth/register', [
        'email' => 'neo@example.test', 'password' => 'long-enough-pw', 'displayName' => 'Neo', 'locale' => 'en',
    ])->assertCreated();
    $neoAuth = ['Authorization' => 'Bearer '.$neo->json('accessToken')];
    expect($this->getJson('/api/v1/me/invitations', $neoAuth)->assertOk()->json('data.*.id'))->toBe([$invitation]);

    $accepted = $this->postJson('/api/v1/me/invitations/'.$invitation.'/accept', [], $neoAuth)
        ->assertCreated()->assertJsonPath('role', 'member');
    $url = $this->org.'/members/'.$neo->json('user.id');
    $this->getJson($this->org.'/members', $neoAuth)->assertForbidden();

    $updated = $this->patchJson($url, ['role' => 'staff'], $this->auth + ['If-Match' => $accepted->headers->get('ETag')])
        ->assertOk()->assertJsonPath('role', 'staff');
    $this->getJson($url, $this->auth)->assertOk()->assertJsonPath('role', 'staff');
    $this->getJson($this->org.'/members', $neoAuth)->assertOk();

    $this->deleteJson($url, [], $this->auth + ['If-Match' => $updated->headers->get('ETag')])->assertNoContent();
    $this->getJson($url, $this->auth)->assertNotFound();

    $mine = $this->postJson('/api/v1/orgs', ['name' => 'Solo', 'slug' => 'solo-org'], $neoAuth)->assertCreated()->json('id');
    $self = '/api/v1/orgs/'.$mine.'/members/'.$neo->json('user.id');
    $this->deleteJson($self, [], $neoAuth + ['If-Match' => '*'])->assertStatus(409)->assertJsonPath('code', 'last-owner');
    expect($this->getJson('/api/v1/orgs', $neoAuth)->assertOk()->json('data.*.id'))->toBe([$mine]);
});
