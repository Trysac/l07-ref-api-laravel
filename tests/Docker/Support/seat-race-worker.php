<?php

declare(strict_types=1);

/*
 * One process of the seat-count race (ADR 0010, MysqlStoreTest): books one seat per unit on the
 * given event, deciding with Store::eventCounters() (the event row's counts, read under its lock),
 * and after every fifth unit but the last cancels one of its bookings without touching the event row.
 *   php seat-race-worker.php <eventId> <units> <tag>
 */

use App\Application\Aforo;
use App\Application\Model\Booking;
use App\Domain\Rules;
use App\Infrastructure\Persistence\MysqlStateRepository;
use App\Infrastructure\Runtime\AforoRuntime;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require dirname(__DIR__, 3).'/vendor/autoload.php';
$app = require dirname(__DIR__, 3).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

[, $eventId, $units, $tag] = $argv;
$file = getenv('AFORO_TEST_MYSQL_PASSWORD_FILE') ?: dirname(__DIR__, 3).'/deploy/secrets/mysql.password';
config(['database.connections.mysql' => [
    'driver' => 'mysql', 'host' => '127.0.0.1', 'port' => (int) (getenv('AFORO_TEST_MYSQL_PORT') ?: 20793),
    'database' => 'aforo_test', 'username' => 'aforo', 'password' => trim((string) @file_get_contents($file)),
    'charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci', 'prefix' => '', 'strict' => true,
], 'aforo.db_driver' => 'mysql']);
DB::purge('mysql');
$runtime = new AforoRuntime(new MysqlStateRepository(DB::connection('mysql')), true, '2027-03-01T12:00:00Z', null, null);

$outcomes = ['confirmed' => 0, 'waitlisted' => 0, 'full' => 0, 'cancelled' => 0];
$mine = [];
for ($i = 1; $i <= (int) $units; $i++) {
    $outcome = $runtime->run(function (Aforo $aforo) use ($eventId, $tag, $i): string {
        $store = $aforo->store;
        $event = $store->events[$eventId];
        [$taken, $waiting] = $store->eventCounters($eventId);
        $status = Rules::decideBooking($event->capacity, $event->waitlistEnabled, $taken, $waiting, 1);
        if ($status === null) {
            return 'full';
        }
        $at = new DateTimeImmutable('2027-03-01T12:00:00Z');
        $store->addBooking(new Booking("race-{$tag}-{$i}", $event->orgId, $eventId, "race-user-{$tag}-{$i}", 1, $status, $at, $at, null, null, $store->nextSeq()));

        return $status;
    });
    $outcomes[$outcome]++;
    if ($outcome !== 'full') {
        $mine[] = "race-{$tag}-{$i}";
    }
    if ($i % 5 === 0 && $i < (int) $units && $mine !== []) {
        $id = array_shift($mine);
        $runtime->run(function (Aforo $aforo) use ($id): void {
            $aforo->store->bookings[$id]->status = 'cancelled';
        });
        $outcomes['cancelled']++;
    }
}
echo json_encode($outcomes), PHP_EOL;
