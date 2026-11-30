<?php

declare(strict_types=1);

namespace App\Application\Model;

use DateTimeImmutable;

/** An outbound webhook endpoint; the secret is sealed at rest. */
final class WebhookSubscription
{
    /**
     * @param  list<string>  $events
     */
    public function __construct(
        public string $id,
        public string $orgId,
        public string $url,
        public array $events,
        public string $sealedSecret,
        public ?string $description,
        public bool $active,
        public int $version,
        public DateTimeImmutable $createdAt,
        public int $seq,
    ) {}
}
