<?php

declare(strict_types=1);

namespace App\Application\Model;

use DateTimeImmutable;

/** One audit log record with a JSON Patch. */
final class AuditEntry
{
    /**
     * @param  list<array<string, mixed>>  $patch
     */
    public function __construct(
        public string $id,
        public string $orgId,
        public DateTimeImmutable $at,
        public ?string $actorId,
        public string $action,
        public string $resourceType,
        public string $resourceId,
        public array $patch,
        public string $traceId,
        public int $seq,
    ) {}
}
