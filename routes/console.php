<?php

use App\Http\Server\LoopbackServer;
use App\Infrastructure\Runtime\AforoRuntime;
use App\Infrastructure\Security\Es256Issuer;
use App\Infrastructure\Webhooks\OutboxWorker;
use Illuminate\Contracts\Http\Kernel;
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
    if (! $this->option('once')) {
        $worker->recover();
    }
    $pruned = 0.0;
    do {
        if (! $this->option('once') && microtime(true) - $pruned >= 60) { // bounded state (docker phase D7)
            $runtime->prune((int) config('aforo.audit_retention_days'));
            $pruned = microtime(true);
        }
        if ($worker->step() === 0 && ! $this->option('once')) {
            usleep(250_000);
        }
    } while (! $this->option('once'));

    return 0;
})->purpose('Send due webhook deliveries (the transactional outbox worker); prunes expired state every minute');

Artisan::command('aforo:prune', function (): int {
    $runtime = AforoRuntime::fromConfig();
    $runtime->assertConfigured();
    $counts = $runtime->prune((int) config('aforo.audit_retention_days'));
    $this->info('Pruned: '.json_encode($counts));

    return 0;
})->purpose('Drop expired idempotency records, refresh tokens and old audit entries (bounded state)');

Artisan::command('aforo:serve {--host=127.0.0.1} {--port=20780}', function (): int {
    $host = $this->option('host');
    $port = $this->option('port');
    if (! is_string($host) || ! is_string($port) || ! ctype_digit($port)) {
        $this->error('Usage: aforo:serve --host=127.0.0.1 --port=20780');

        return 1;
    }
    $port = (int) $port;
    if (config('aforo.test_mode') && ! config('aforo.test_bind_any') && ! AforoRuntime::isLoopback($host)) {
        $this->error('Test mode serves loopback only (set AFORO_TEST_BIND_ANY=true for an isolated network).');

        return 1;
    }
    $this->info("Aforo API listening on http://{$host}:{$port}");
    (new LoopbackServer(app(Kernel::class), public_path('index.php')))->serve($host, $port);
})->purpose('Serve the API on loopback, one worker (local-lite, ADR 0007)');
