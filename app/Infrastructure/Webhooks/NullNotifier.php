<?php

declare(strict_types=1);

namespace App\Infrastructure\Webhooks;

use App\Application\Ports\Notifier;

/** The outbox worker polls the snapshot every 250 ms, so a commit needs no wake-up signal. */
final class NullNotifier implements Notifier
{
    public function wake(): void {}
}
