<?php

declare(strict_types=1);

namespace App\Application\Operations;

use App\Application\Errors\ProblemError;
use App\Application\Model\Invitation;
use App\Application\Model\Membership;
use App\Application\Model\Organization;
use App\Application\Request\Body;
use App\Application\Request\Context;
use App\Application\Request\Reply;
use App\Application\Views;
use App\Domain\Etag;
use App\Domain\JsonPatch;
use DateInterval;

/**
 * Organizations, memberships and invitations (spec §3.2, RN-11, RN-12, RN-15).
 */
trait OrganizationOperations
{
    private const INVITATION_TTL = 'P7D';

    /** @param  array<string, string>  $p */
    public function listOrgs(Context $ctx, Body $body, array $p): Reply
    {
        $orgs = [];
        foreach ($this->store->memberships->where('userId', $ctx->user()) as $membership) {
            $org = $this->store->orgs[$membership->orgId] ?? null;
            if ($org !== null) {
                $orgs[] = $org;
            }
        }
        usort($orgs, static fn ($a, $b): int => [$a->createdAt, $a->seq] <=> [$b->createdAt, $b->seq]);

        return new Reply(200, $this->page($ctx, 'orgs', $orgs, static fn (array $chunk): array => array_map(Views::organization(...), $chunk)));
    }

    /** @param  array<string, string>  $p */
    public function createOrg(Context $ctx, Body $body, array $p): Reply
    {
        $data = $body->validated('OrganizationCreate');
        if ($this->store->orgs->where('slug', (string) $data['slug']) !== []) {
            throw new ProblemError('slug-taken');
        }
        $now = $this->now();
        $org = new Organization($this->ids->next(), (string) $data['name'], (string) $data['slug'], (string) ($data['locale'] ?? 'en'), $now, $this->store->nextSeq());
        $this->store->orgs[$org->id] = $org;
        $membership = new Membership($org->id, $ctx->user(), 'owner', 1, $now, $this->store->nextSeq());
        $this->store->memberships[$org->id.'|'.$ctx->user()] = $membership;
        $this->audit($ctx, $org->id, 'organization.create', 'organization', $org->id, JsonPatch::creation(Views::organization($org)));
        $this->audit($ctx, $org->id, 'membership.create', 'membership', $ctx->user(), JsonPatch::creation(Views::membership($this->store, $membership)));

        return new Reply(201, Views::organization($org), ['Location' => self::API.'/orgs/'.$org->id]);
    }

    /** @param  array<string, string>  $p */
    public function getOrg(Context $ctx, Body $body, array $p): Reply
    {
        [$org] = $this->member($ctx, $p['orgId']);

        return new Reply(200, Views::organization($org));
    }

    /** @param  array<string, string>  $extra */
    private function memberReply(int $status, Membership $m, array $extra = []): Reply
    {
        return new Reply($status, Views::membership($this->store, $m), ['ETag' => Etag::of($m->orgId.'/'.$m->userId, $m->version)] + $extra);
    }

    /** @param  array<string, string>  $p */
    public function listMembers(Context $ctx, Body $body, array $p): Reply
    {
        [, $me] = $this->member($ctx, $p['orgId']);
        self::requireRole($me, self::STAFF);
        $members = $this->store->memberships->where('orgId', $me->orgId);
        usort($members, static fn ($a, $b): int => [$a->createdAt, $a->seq] <=> [$b->createdAt, $b->seq]);
        $store = $this->store;

        return new Reply(200, $this->page($ctx, 'members:'.$me->orgId, $members, static fn (array $chunk): array => array_map(static fn ($m): array => Views::membership($store, $m), $chunk)));
    }

    /** @param  array<string, string>  $p */
    public function addMember(Context $ctx, Body $body, array $p): Reply
    {
        [, $me] = $this->member($ctx, $p['orgId']);
        self::requireRole($me, self::OWNER);
        $data = $body->validated('MembershipCreate');
        $email = strtolower((string) $data['email']);
        $now = $this->now();
        $currentId = $this->store->invitationsByEmail[$me->orgId.'|'.$email] ?? null;
        $current = $currentId === null ? null : ($this->store->invitations[$currentId] ?? null);
        if ($current !== null && Views::invitationStatus($current, $now) === 'pending') {
            $invitation = $current;
        } else {
            $invitation = new Invitation($this->ids->next(), $me->orgId, $email, (string) $data['role'], 'pending', $now, $now->add(new DateInterval(self::INVITATION_TTL)), $this->store->nextSeq());
            $this->store->invitations[$invitation->id] = $invitation;
            $this->store->invitationsByEmail[$me->orgId.'|'.$email] = $invitation->id;
            $this->audit($ctx, $me->orgId, 'invitation.create', 'invitation', $invitation->id, JsonPatch::creation(Views::invitation($invitation, $now)));
        }

        return new Reply(202, Views::invitation($invitation, $now), ['Location' => self::API.'/orgs/'.$me->orgId.'/invitations/'.$invitation->id]);
    }

    /** @param  array<string, string>  $p */
    public function listInvitations(Context $ctx, Body $body, array $p): Reply
    {
        [, $me] = $this->member($ctx, $p['orgId']);
        self::requireRole($me, self::OWNER);
        $status = self::enumParam($ctx, 'status', self::INVITATION_STATUSES);
        $now = $this->now();
        $items = array_values(array_filter(
            $this->store->invitations->where('orgId', $me->orgId),
            static fn ($i): bool => $status === null || Views::invitationStatus($i, $now) === $status,
        ));
        usort($items, static fn ($a, $b): int => [$b->createdAt, $b->seq] <=> [$a->createdAt, $a->seq]);

        return new Reply(200, $this->page($ctx, 'invitations:'.$me->orgId, $items, static fn (array $chunk): array => array_map(static fn ($i): array => Views::invitation($i, $now), $chunk)));
    }

    /** @param  array<string, string>  $p */
    public function revokeInvitation(Context $ctx, Body $body, array $p): Reply
    {
        [, $me] = $this->member($ctx, $p['orgId']);
        $invitation = $this->store->invitations[$p['invitationId']] ?? null;
        if ($invitation === null || $invitation->orgId !== $me->orgId) {
            throw ProblemError::notFound();
        }
        self::requireRole($me, self::OWNER);
        $status = Views::invitationStatus($invitation, $this->now());
        if ($status === 'accepted') {
            throw new ProblemError('invalid-transition');
        }
        if ($status === 'pending') {
            $invitation->status = 'revoked';
            $this->audit($ctx, $me->orgId, 'invitation.revoke', 'invitation', $invitation->id, [['op' => 'replace', 'path' => '/status', 'value' => 'revoked']]);
        }

        return new Reply(204);
    }

    /** @return list<Invitation> */
    private function myPending(Context $ctx): array
    {
        $email = strtolower($this->store->users[$ctx->user()]->email);
        $now = $this->now();

        return array_values(array_filter(
            $this->store->invitations->where('email', $email),
            static fn ($i): bool => Views::invitationStatus($i, $now) === 'pending',
        ));
    }

    /** @param  array<string, string>  $p */
    public function listMyInvitations(Context $ctx, Body $body, array $p): Reply
    {
        $items = $this->myPending($ctx);
        usort($items, static fn ($a, $b): int => [$b->createdAt, $b->seq] <=> [$a->createdAt, $a->seq]);
        $store = $this->store;
        $now = $this->now();

        return new Reply(200, $this->page($ctx, 'myinvitations:'.$ctx->user(), $items, static fn (array $chunk): array => array_map(static fn ($i): array => Views::myInvitation($store, $i, $now), $chunk)));
    }

    /** @param  array<string, string>  $p */
    public function acceptInvitation(Context $ctx, Body $body, array $p): Reply
    {
        $invitation = null;
        foreach ($this->myPending($ctx) as $candidate) {
            if ($candidate->id === $p['invitationId']) {
                $invitation = $candidate;
            }
        }
        if ($invitation === null) {
            throw ProblemError::notFound();
        }
        if ($this->store->membership($invitation->orgId, $ctx->user()) !== null) {
            throw new ProblemError('member-exists');
        }
        $invitation->status = 'accepted';
        $membership = new Membership($invitation->orgId, $ctx->user(), $invitation->role, 1, $this->now(), $this->store->nextSeq());
        $this->store->memberships[$invitation->orgId.'|'.$ctx->user()] = $membership;
        $this->audit($ctx, $invitation->orgId, 'invitation.accept', 'invitation', $invitation->id, [['op' => 'replace', 'path' => '/status', 'value' => 'accepted']]);
        $this->audit($ctx, $invitation->orgId, 'membership.create', 'membership', $ctx->user(), JsonPatch::creation(Views::membership($this->store, $membership)));

        return $this->memberReply(201, $membership, ['Location' => self::API.'/orgs/'.$invitation->orgId.'/members/'.$ctx->user()]);
    }

    private function targetMember(string $orgId, string $userId): Membership
    {
        return $this->store->membership($orgId, $userId) ?? throw ProblemError::notFound();
    }

    private function owners(string $orgId): int
    {
        // Two owners demoting each other at once must not both pass (write skew): take the
        // organization's lock before counting (ADR 0009; a no-op under the SQLite snapshot lock).
        $this->store->orgs->lock($orgId);

        return count(array_filter($this->store->memberships->where('orgId', $orgId), static fn ($m): bool => $m->role === 'owner'));
    }

    /** @param  array<string, string>  $p */
    public function getMember(Context $ctx, Body $body, array $p): Reply
    {
        [, $me] = $this->member($ctx, $p['orgId']);
        $target = $this->targetMember($me->orgId, $p['userId']);
        if ($me->role === 'member' && $target->userId !== $ctx->userId) {
            throw ProblemError::forbidden();
        }

        return $this->memberReply(200, $target);
    }

    /** @param  array<string, string>  $p */
    public function updateMember(Context $ctx, Body $body, array $p): Reply
    {
        [, $me] = $this->member($ctx, $p['orgId']);
        $target = $this->targetMember($me->orgId, $p['userId']);
        self::requireRole($me, self::OWNER);
        $data = $body->validated('MembershipUpdate');
        self::ifMatch($ctx, Etag::of($target->orgId.'/'.$target->userId, $target->version));
        $role = (string) $data['role'];
        if ($target->role === 'owner' && $role !== 'owner' && $this->owners($me->orgId) <= 1) {
            throw new ProblemError('last-owner');
        }
        if ($role !== $target->role) {
            $before = Views::membership($this->store, $target);
            $target->role = $role;
            $target->version++;
            $this->audit($ctx, $me->orgId, 'membership.update', 'membership', $target->userId, JsonPatch::diff($before, Views::membership($this->store, $target)));
        }

        return $this->memberReply(200, $target);
    }

    /** @param  array<string, string>  $p */
    public function removeMember(Context $ctx, Body $body, array $p): Reply
    {
        [, $me] = $this->member($ctx, $p['orgId']);
        $target = $this->targetMember($me->orgId, $p['userId']);
        self::requireRole($me, self::OWNER);
        self::ifMatch($ctx, Etag::of($target->orgId.'/'.$target->userId, $target->version));
        if ($target->role === 'owner' && $this->owners($me->orgId) <= 1) {
            throw new ProblemError('last-owner');
        }
        unset($this->store->memberships[$target->orgId.'|'.$target->userId]);
        $this->audit($ctx, $me->orgId, 'membership.delete', 'membership', $target->userId, JsonPatch::removal());

        return new Reply(204);
    }
}
