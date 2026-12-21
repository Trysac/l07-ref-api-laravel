<?php

declare(strict_types=1);

namespace App\Application\Operations;

use App\Application\Errors\ProblemError;
use App\Application\Model\RefreshToken;
use App\Application\Model\User;
use App\Application\Ports\TokenIssuer;
use App\Application\Request\Body;
use App\Application\Request\Context;
use App\Application\Request\Reply;
use App\Application\Views;

/**
 * Registration, login, refresh rotation with reuse detection, logout and `/me` (spec §3.1).
 */
trait AuthOperations
{
    private const REFRESH_TTL = 'P14D';

    private const NO_STORE = ['Cache-Control' => 'no-store'];

    /** @param  array<string, string>  $p */
    public function register(Context $ctx, Body $body, array $p): Reply
    {
        $data = $body->validated('RegisterRequest');
        $hash = $this->hasher->hash((string) $data['password']);
        $email = strtolower((string) $data['email']);
        if (isset($this->store->usersByEmail[$email])) {
            throw new ProblemError('email-taken');
        }
        $user = new User(
            $this->ids->next(), (string) $data['email'], (string) $data['displayName'],
            (string) ($data['locale'] ?? 'en'), $hash, $this->store->nextSeq(),
        );
        $this->store->addUser($user);

        return new Reply(201, $this->tokenPair($user), self::NO_STORE);
    }

    /** @param  array<string, string>  $p */
    public function login(Context $ctx, Body $body, array $p): Reply
    {
        $data = $body->validated('LoginRequest');
        $id = $this->store->usersByEmail[strtolower((string) $data['email'])] ?? null;
        $user = $id === null ? null : ($this->store->users[$id] ?? null);
        $ok = $this->hasher->verify($user->passwordHash ?? $this->seedPasswordHash, (string) $data['password']);
        if (! $ok || $user === null) {
            throw new ProblemError('invalid-credentials');
        }

        return new Reply(200, $this->tokenPair($user), self::NO_STORE);
    }

    /** @param  array<string, string>  $p */
    public function refreshToken(Context $ctx, Body $body, array $p): Reply
    {
        $data = $body->validated('RefreshRequest');
        $record = $this->store->refreshTokens[hash('sha256', (string) $data['refreshToken'])] ?? null;
        if ($record === null || isset($this->store->revokedFamilies[$record->familyId]) || $record->expiresAt <= $this->now()) {
            throw new ProblemError('unauthorized');
        }
        $user = $this->store->users[$record->userId] ?? null;
        if ($user === null) {
            throw new ProblemError('unauthorized');
        }
        if ($record->used) {
            $this->store->revokedFamilies[$record->familyId] = true;
            throw new ProblemError('refresh-reused');
        }
        $record->used = true;

        return new Reply(200, $this->tokenPair($user, $record->familyId), self::NO_STORE);
    }

    /** @param  array<string, string>  $p */
    public function logout(Context $ctx, Body $body, array $p): Reply
    {
        $data = $body->validated('RefreshRequest');
        $record = $this->store->refreshTokens[hash('sha256', (string) $data['refreshToken'])] ?? null;
        if ($record !== null && $record->userId === $ctx->userId) {
            $this->store->revokedFamilies[$record->familyId] = true;
        }

        return new Reply(204);
    }

    /** @param  array<string, string>  $p */
    public function getMe(Context $ctx, Body $body, array $p): Reply
    {
        $user = $this->store->users[$ctx->user()];
        $memberships = $this->store->memberships->where('userId', $user->id);
        $seq = [];
        foreach ($memberships as $m) {
            $seq[$m->orgId] = $this->store->orgs[$m->orgId]->seq ?? 0;
        }
        usort($memberships, static fn ($a, $b): int => $seq[$a->orgId] <=> $seq[$b->orgId]);

        return new Reply(200, Views::user($user) + [
            'memberships' => array_map(static fn ($m): array => ['orgId' => $m->orgId, 'role' => $m->role], $memberships),
        ]);
    }

    /** @return array<string, mixed> */
    private function tokenPair(User $user, ?string $family = null): array
    {
        $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $now = $this->now();
        $this->store->refreshTokens[hash('sha256', $token)] = new RefreshToken(
            $user->id, $family ?? $this->ids->next(), $now->add(new \DateInterval(self::REFRESH_TTL)),
        );

        return [
            'accessToken' => $this->issuer->issue($user->id, $now),
            'refreshToken' => $token,
            'tokenType' => 'Bearer',
            'expiresIn' => TokenIssuer::TTL,
            'user' => Views::user($user),
        ];
    }
}
