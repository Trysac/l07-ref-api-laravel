<?php

declare(strict_types=1);

use App\Application\Aforo;
use App\Application\Errors\ProblemError;
use App\Application\Model\Booking;
use App\Application\Model\IdempotencyRecord;
use App\Infrastructure\Persistence\MysqlStateRepository;
use App\Infrastructure\Persistence\SnapshotRepository;
use App\Infrastructure\Runtime\AforoRuntime;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;

/*
 * Relational MySQL store (ADR 0009) against the compose MySQL 8.4.
 *   docker compose -f compose.yaml -f compose.mysql-tests.yaml up -d --wait mysql
 *   AFORO_TEST_MYSQL_PORT=20793 vendor/bin/pest --group=requires-docker
 * Uses the `aforo_test` database (deploy/mysql/init.sql); excluded from `make ci` (phpunit.xml).
 */

function mysqlConnection(string $name = 'mysql'): Connection
{
    $file = getenv('AFORO_TEST_MYSQL_PASSWORD_FILE') ?: dirname(__DIR__, 2).'/deploy/secrets/mysql.password';
    config(["database.connections.{$name}" => [
        'driver' => 'mysql', 'host' => '127.0.0.1', 'port' => (int) (getenv('AFORO_TEST_MYSQL_PORT') ?: 20793),
        'database' => 'aforo_test', 'username' => 'aforo', 'password' => trim((string) @file_get_contents($file)),
        'charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci', 'prefix' => '', 'strict' => true,
    ]]);
    DB::purge($name);

    return DB::connection($name);
}

function dropAforoTables(Connection $db): void
{
    foreach ($db->select("SELECT TABLE_NAME AS t FROM information_schema.TABLES WHERE TABLE_SCHEMA = 'aforo_test'") as $row) {
        $db->statement("DROP TABLE IF EXISTS `{$row->t}`");
    }
}

function bookingFor(string $id, string $status, string $event = 'event-1', string $user = 'user-1'): Booking
{
    $t = at('2027-03-01T12:00:00Z');

    return new Booking($id, 'org', $event, $user, 1, $status, $t, $t, null, null, 1);
}

function retriesOf(AforoRuntime $runtime, string $reason): int
{
    foreach ($runtime->run(fn (Aforo $aforo): array => $aforo->metrics->all()) as $counter) {
        if ($counter['name'] === 'aforo_db_retries_total' && $counter['labels'] === ['reason' => $reason]) {
            return $counter['value'];
        }
    }

    return 0;
}

beforeEach(function () {
    if (! getenv('AFORO_TEST_MYSQL_PORT')) {
        $this->markTestSkipped('needs the compose MySQL (AFORO_TEST_MYSQL_PORT)');
    }
    $this->db = mysqlConnection();
    dropAforoTables($this->db);
    config(['aforo.db_driver' => 'mysql']);
    $this->repo = new MysqlStateRepository($this->db, static fn (int $attempt) => null);
    $this->runtime = new AforoRuntime($this->repo, true, '2027-03-01T12:00:00Z', null, null);
    $this->runtime->prepare();
});

it('runs every unit at READ COMMITTED', function () {
    expect($this->repo->isolation())->toBe('READ-COMMITTED');
});

it('stores the seed as rows, one table per collection', function () {
    $db = $this->db;
    $counts = $this->runtime->run(fn (Aforo $aforo): array => [count($aforo->store->users), count($aforo->store->events), count($aforo->store->bookings)]);

    expect($db->table('aforo_users')->count())->toBe($counts[0])
        ->and($db->table('aforo_events')->count())->toBe($counts[1])
        ->and($db->table('aforo_bookings')->count())->toBe($counts[2])
        ->and($counts[1])->toBeGreaterThan(1)
        ->and($db->table('aforo_meta')->count())->toBe(1);
});

it('creates active_key as a stored generated column with a UNIQUE index', function () {
    $db = $this->db;
    $column = $db->selectOne("SELECT GENERATION_EXPRESSION AS expr, EXTRA AS extra FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = 'aforo_test' AND TABLE_NAME = 'aforo_bookings' AND COLUMN_NAME = 'active_key'");
    $unique = $db->selectOne("SELECT NON_UNIQUE AS non_unique FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = 'aforo_test' AND TABLE_NAME = 'aforo_bookings' AND INDEX_NAME = 'aforo_bookings_active_key_unique'");

    expect($column->extra)->toBe('STORED GENERATED')
        ->and($column->expr)->toContain('confirmed')
        ->and((int) $unique->non_unique)->toBe(0);
});

it('reads bookings from aforo_bookings and lets the active_key index reject a second active booking (RN-02)', function () {
    $this->runtime->run(function (Aforo $aforo): void {
        $aforo->store->addBooking(bookingFor('b-1', 'confirmed'));
    });
    $db = $this->db;
    expect($db->table('aforo_bookings')->where('id', 'b-1')->value('active_key'))->toBe('event-1:user-1')
        ->and($this->runtime->run(fn (Aforo $aforo): array => array_map(fn (Booking $b): string => $b->id, $aforo->store->eventBookings('event-1'))))->toBe(['b-1']);

    // A code path that forgot the RN-02 check: the index stops it and the whole unit rolls back.
    expect(fn () => $this->runtime->run(function (Aforo $aforo): void {
        $aforo->store->addBooking(bookingFor('b-2', 'waitlisted'));
    }))->toThrow(ProblemError::class, 'booking-exists');
    expect($db->table('aforo_bookings')->where('id', 'like', 'b-%')->count())->toBe(1);

    // Cancelled rows leave the index (NULL key), so the user may book again in the same unit.
    $this->runtime->run(function (Aforo $aforo): void {
        $aforo->store->bookings['b-1']->status = 'cancelled';
        $aforo->store->addBooking(bookingFor('b-3', 'confirmed'));
    });
    expect($db->table('aforo_bookings')->where('id', 'like', 'b-%')->whereNull('active_key')->pluck('id')->all())->toBe(['b-1'])
        ->and($db->table('aforo_bookings')->where('active_key', 'event-1:user-1')->value('id'))->toBe('b-3')
        ->and((int) $db->table('aforo_bookings')->where('id', 'b-1')->value('ver'))->toBe(2);
});

it('locks the event row, not the whole state: a writer of another event does not wait (ADR 0001)', function () {
    [$first, $second] = $this->runtime->run(fn (Aforo $aforo): array => array_slice(array_keys($aforo->store->events->all()), 0, 2));
    $other = mysqlConnection('mysql_b');
    $other->beginTransaction();
    $other->table('aforo_events')->where('id', $first)->lockForUpdate()->value('ver');
    try {
        $started = microtime(true);
        expect($this->runtime->run(fn (Aforo $aforo): string => $aforo->store->events[$second]->id))->toBe($second)
            ->and(microtime(true) - $started)->toBeLessThan(1.0);

        // The same event: the write unit waits on the row lock (1205 after 1 s, on every attempt).
        $this->db->statement('SET SESSION innodb_lock_wait_timeout = 1');
        expect(fn () => $this->runtime->run(fn (Aforo $aforo): string => $aforo->store->events[$first]->id))
            ->toThrow(QueryException::class, '1205');

        // A read-only (GET) unit takes no row lock and answers at once.
        expect($this->runtime->run(fn (Aforo $aforo): string => $aforo->store->events[$first]->id, true))->toBe($first);
    } finally {
        $other->rollBack();
    }
    expect(retriesOf($this->runtime, 'deadlock_or_lock_timeout'))->toBe(MysqlStateRepository::ATTEMPTS - 1);
});

it('takes no gap locks at READ COMMITTED: an insert next to a locked empty range does not wait', function () {
    $a = $this->db;
    $b = mysqlConnection('mysql_b');
    foreach ([$a, $b] as $db) {
        $db->statement('SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED');
    }
    $b->statement('SET SESSION innodb_lock_wait_timeout = 1');
    $a->beginTransaction();
    expect($a->table('aforo_bookings')->where('event_id', 'event-gap')->lockForUpdate()->get())->toHaveCount(0);
    try {
        $b->table('aforo_bookings')->insert(['id' => 'b-gap', 'ver' => 1, 'body' => serialize(bookingFor('b-gap', 'confirmed', 'event-gap', 'u')), 'event_id' => 'event-gap', 'user_id' => 'u', 'status' => 'confirmed', 'seats' => 1]);
        expect($b->table('aforo_bookings')->where('id', 'b-gap')->exists())->toBeTrue();
    } finally {
        $a->rollBack();
    }
});

it('retries a unit that hit a deadlock from a fresh read and counts the retry in /metrics', function () {
    $calls = 0;
    $result = $this->runtime->run(function (Aforo $aforo) use (&$calls): string {
        $calls++;
        $aforo->store->addBooking(bookingFor('b-'.$calls, 'confirmed'));
        if ($calls === 1) {
            throw new QueryException('mysql', 'UPDATE x', [], new PDOException('SQLSTATE[40001]: Serialization failure: 1213 Deadlock found when trying to get lock; try restarting transaction'));
        }

        return 'done';
    });

    expect($result)->toBe('done')->and($calls)->toBe(2)
        ->and(retriesOf($this->runtime, 'deadlock_or_lock_timeout'))->toBe(1)
        ->and($this->db->table('aforo_bookings')->where('id', 'like', 'b-%')->pluck('id')->all())->toBe(['b-2']);
});

it('reruns a unit whose row changed after it was read (version check), so no update is lost', function () {
    $venue = $this->runtime->run(fn (Aforo $aforo): string => (string) array_key_first($aforo->store->venues->all()));
    $calls = 0;
    $this->runtime->run(function (Aforo $aforo) use ($venue, &$calls): void {
        $calls++;
        $row = $aforo->store->venues[$venue];
        if ($calls === 1) { // another unit commits a change to the same row meanwhile
            $other = mysqlConnection('mysql_b');
            $copy = SnapshotRepository::decodeValue((string) $other->table('aforo_venues')->where('id', $venue)->value('body'));
            $copy->name = 'Changed elsewhere';
            $other->table('aforo_venues')->where('id', $venue)->update(['body' => serialize($copy), 'ver' => DB::raw('ver + 1')]);
        }
        $row->address = 'Changed here';
    });

    $stored = $this->runtime->run(fn (Aforo $aforo): array => [$aforo->store->venues[$venue]->name, $aforo->store->venues[$venue]->address]);
    expect($calls)->toBe(2)
        ->and($stored)->toBe(['Changed elsewhere', 'Changed here'])
        ->and(retriesOf($this->runtime, 'conflict'))->toBe(1);
});

it('deletes expired rows through the TTL indexes (D7)', function () {
    $this->runtime->run(function (Aforo $aforo): void {
        $aforo->store->idempotency['u|old'] = new IdempotencyRecord('h', 201, [], [], at('2027-03-01T11:00:00Z'));
        $aforo->store->idempotency['u|new'] = new IdempotencyRecord('h', 201, [], [], at('2027-03-02T11:00:00Z'));
    });

    expect($this->runtime->prune(365)['idempotency'])->toBe(1)
        ->and($this->db->table('aforo_idempotency')->pluck('id')->all())->toBe(['u|new']);
});

it('imports an ADR 0008 snapshot row once and keeps the old row', function () {
    SnapshotRepository::forgetMemory();
    $memory = new AforoRuntime(new SnapshotRepository(':memory:'), true, '2027-03-01T12:00:00Z', null, null);
    $memory->run(function (Aforo $aforo): void {
        $aforo->store->addBooking(bookingFor('b-old', 'confirmed'));
    });
    $snapshot = (new ReflectionProperty(SnapshotRepository::class, 'memory'))->getValue();
    SnapshotRepository::forgetMemory();
    $db = $this->db;
    dropAforoTables($db);
    $db->statement('CREATE TABLE aforo_snapshot (id TINYINT UNSIGNED NOT NULL PRIMARY KEY, body LONGBLOB NOT NULL)');
    $db->table('aforo_snapshot')->insert(['id' => 1, 'body' => $snapshot]);

    $this->repo->prepare();
    $this->repo->prepare(); // a second prepare does not import again

    expect($db->table('aforo_bookings')->where('id', 'b-old')->value('active_key'))->toBe('event-1:user-1')
        ->and($db->table('aforo_snapshot')->count())->toBe(1)
        ->and($this->runtime->run(fn (Aforo $aforo): string => $aforo->store->bookings['b-old']->status))->toBe('confirmed');
});

it('writes a key put without reading it even when the row exists (logout twice, E012)', function () {
    $this->runtime->run(function (Aforo $aforo): void {
        $aforo->store->revokedFamilies['fam-1'] = true;
    });
    $this->runtime->run(function (Aforo $aforo): void {
        $aforo->store->revokedFamilies['fam-1'] = true; // blind write of an existing row
        $aforo->store->revokedFamilies['fam-2'] = true;
    });

    expect($this->db->table('aforo_revoked_families')->orderBy('id')->pluck('id')->all())->toBe(['fam-1', 'fam-2'])
        ->and(retriesOf($this->runtime, 'conflict'))->toBe(0);
});

it('stores keys of the longest e-mail the contract allows (254 characters, E013)', function () {
    $email = str_repeat('a', 64).'@'.str_repeat('b', 63).'.'.str_repeat('c', 63).'.'.str_repeat('d', 61);
    expect(strlen($email))->toBe(254);
    $this->runtime->run(function (Aforo $aforo) use ($email): void {
        $aforo->store->invitationsByEmail['01890000-0000-7000-8000-000000000000|'.$email] = 'inv-1';
    });

    expect($this->db->table('aforo_invitations_by_email')->count())->toBe(1);
});

it('keeps the seat counts of the event row equal to its bookings under a race of processes (ADR 0010)', function () {
    $eventId = $this->runtime->run(function (Aforo $aforo): string {
        foreach ($aforo->store->events->all() as $event) {
            if ($aforo->store->eventBookings($event->id) === []) {
                $event->capacity = 12;
                $event->waitlistEnabled = true;

                return $event->id;
            }
        }
        throw new RuntimeException('no event without bookings in the seed');
    });
    $workers = [];
    foreach (range(1, 6) as $n) {
        $process = new Process([PHP_BINARY, __DIR__.'/Support/seat-race-worker.php', $eventId, '10', "p{$n}"]);
        $process->setTimeout(240);
        $process->start();
        $workers[] = $process;
    }
    $outcomes = ['confirmed' => 0, 'waitlisted' => 0, 'full' => 0, 'cancelled' => 0];
    foreach ($workers as $process) {
        $process->wait();
        expect($process->getExitCode())->toBe(0, $process->getErrorOutput().$process->getOutput());
        foreach ((array) json_decode(trim($process->getOutput()), true) as $key => $count) {
            $outcomes[$key] += (int) $count;
        }
    }

    $db = $this->db;
    $row = $db->table('aforo_events')->where('id', $eventId)->first(['seats_taken', 'waitlist_taken']);
    $seated = (int) $db->table('aforo_bookings')->where('event_id', $eventId)->whereIn('status', ['confirmed', 'checked_in'])->sum('seats');
    $waiting = (int) $db->table('aforo_bookings')->where('event_id', $eventId)->where('status', 'waitlisted')->sum('seats');
    expect(array_sum($outcomes) - $outcomes['cancelled'])->toBe(60)
        ->and($outcomes['full'])->toBeGreaterThan(0)
        ->and((int) $row->seats_taken)->toBe($seated)
        ->and((int) $row->waitlist_taken)->toBe($waiting)
        ->and($seated)->toBeLessThanOrEqual(12)
        ->and($waiting)->toBeLessThanOrEqual(6)
        ->and($seated)->toBe(12); // the last bookings refill every seat a cancel freed
});

it('lists events with their seat counts from the event rows, without a bookings query (ADR 0010)', function () {
    [$orgId, $eventId] = $this->runtime->run(function (Aforo $aforo): array {
        $event = array_values($aforo->store->events->all())[0];
        $aforo->store->addBooking(bookingFor('count-1', 'confirmed', $event->id, 'u-a'));
        $aforo->store->addBooking(bookingFor('count-2', 'waitlisted', $event->id, 'u-b'));

        return [$event->orgId, $event->id];
    });
    $this->db->enableQueryLog();
    $this->db->flushQueryLog();
    $counts = $this->runtime->run(function (Aforo $aforo) use ($orgId): array {
        $out = [];
        foreach ($aforo->store->events->where('orgId', $orgId) as $event) {
            $out[$event->id] = $aforo->store->eventCounters($event->id);
        }

        return $out;
    }, true);
    $bookingQueries = array_filter($this->db->getQueryLog(), static fn (array $q): bool => str_contains($q['query'], 'aforo_bookings'));
    $this->db->disableQueryLog();

    $seated = (int) $this->db->table('aforo_bookings')->where('event_id', $eventId)->whereIn('status', ['confirmed', 'checked_in'])->sum('seats');
    $waiting = (int) $this->db->table('aforo_bookings')->where('event_id', $eventId)->where('status', 'waitlisted')->sum('seats');
    expect($bookingQueries)->toBe([])
        ->and($counts[$eventId])->toBe([$seated, $waiting])
        ->and($seated + $waiting)->toBeGreaterThanOrEqual(2);
});
