<?php

use App\Infrastructure\Runtime\AforoRuntime;
use App\Infrastructure\Security\Es256Issuer;
use App\Infrastructure\Webhooks\OutboxWorker;
use Illuminate\Support\Facades\Artisan;

Artisan::command('aforo:prepare', function (): int {
    AforoRuntime::fromConfig()->prepare();
    $this->info('Aforo database ready.');

    return 0;
})->purpose('Create the Aforo database and its initial state');

Artisan::command('aforo:keygen', function (): int {
    $this->getOutput()->write(Es256Issuer::generatePem());

    return 0;
})->purpose('Print a new ES256 (P-256) private key in PEM');

Artisan::command('aforo:work {--once : Run one polling step and exit}', function (): int {
    $runtime = AforoRuntime::fromConfig();
    $runtime->assertConfigured();
    $worker = new OutboxWorker($runtime);
    do {
        if ($worker->step() === 0 && ! $this->option('once')) {
            usleep(250_000);
        }
    } while (! $this->option('once'));

    return 0;
})->purpose('Send due webhook deliveries (the transactional outbox worker)');
