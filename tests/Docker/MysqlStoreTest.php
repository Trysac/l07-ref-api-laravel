<?php

declare(strict_types=1);

use App\Application\Aforo;
use App\Application\Errors\ProblemError;
use App\Application\Model\Booking;
use App\Infrastructure\Persistence\MysqlSnapshotRepository;
use App\Infrastructure\Runtime\AforoRuntime;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/*
 * Docker phase D2 (odd/tasks/docker-phase.md): MySQL 8.4 from the compose stack.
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

function bookingFor(string $id, string $status): Booking
{
    $t = at('2027-03-01T12:00:00Z');

    return new Booking($id, 'org', 'event-1', 'user-1', 1, $status, $t, $t, null, null, 1);
}

beforeEach(function () {
    if (! getenv('AFORO_TEST_MYSQL_PORT')) {
        $this->markTestSkipped('needs the compose MySQL (AFORO_TEST_MYSQL_PORT)');
    }
    $db = mysqlConnection();
    foreach (['aforo_bookings', 'aforo_snapshot', 'migrations'] as $table) {
        $db->statement("DROP TABLE IF EXISTS {$table}");
    }
    config(['aforo.db_driver' => 'mysql']);
    $this->repo = new MysqlSnapshotRepository($db, static fn (int $attempt) => null);
    $this->repo->prepare();
    $this->runtime = new AforoRuntime($this->repo, true, '2027-03-01T12:00:00Z', null, null);
});

it('runs every unit at READ COMMITTED', function () {
    expect($this->repo->isolation())->toBe('READ-COMMITTED');
});

it('creates active_key as a stored generated column with a UNIQUE index', function () {
    $db = mysqlConnection();
    $column = $db->selectOne("SELECT GENERATION_EXPRESSION AS expr, EXTRA AS extra FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = 'aforo_test' AND TABLE_NAME = 'aforo_bookings' AND COLUMN_NAME = 'active_key'");
    $unique = $db->selectOne("SELECT NON_UNIQUE AS non_unique FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = 'aforo_test' AND TABLE_NAME = 'aforo_bookings' AND INDEX_NAME = 'aforo_bookings_active_key_unique'");

    expect($column->extra)->toBe('STORED GENERATED')
        ->and($column->expr)->toContain('confirmed')
        ->and((int) $unique->non_unique)->toBe(0);
});

it('mirrors bookings and lets the active_key index reject a second active booking (RN-02)', function () {
    $this->runtime->prepare();
    $this->runtime->run(function (Aforo $aforo): void {
        $aforo->store->addBooking(bookingFor('b-1', 'confirmed'));
    });
    $db = mysqlConnection();
    expect($db->table('aforo_bookings')->where('id', 'b-1')->value('active_key'))->toBe('event-1:user-1');

    // A code path that forgot the RN-02 check: the index stops it and the whole unit rolls back.
    expect(fn () => $this->runtime->run(function (Aforo $aforo): void {
        $aforo->store->addBooking(bookingFor('b-2', 'waitlisted'));
    }))->toThrow(ProblemError::class, 'booking-exists');
    expect($db->table('aforo_bookings')->where('id', 'like', 'b-%')->count())->toBe(1) // the seed's bookings are mirrored too
        ->and($this->runtime->run(fn (Aforo $aforo): bool => isset($aforo->store->bookings['b-2'])))->toBeFalse();

    // Cancelled rows leave the index (NULL key), so the user may book again.
    $this->runtime->run(function (Aforo $aforo): void {
        $aforo->store->bookings['b-1']->status = 'cancelled';
        $aforo->store->addBooking(bookingFor('b-3', 'confirmed'));
    });
    expect($db->table('aforo_bookings')->where('id', 'like', 'b-%')->whereNull('active_key')->pluck('id')->all())->toBe(['b-1'])
        ->and($db->table('aforo_bookings')->where('active_key', 'event-1:user-1')->value('id'))->toBe('b-3');
});

it('holds the snapshot row with lockForUpdate: a second writer waits', function () {
    $a = mysqlConnection();
    $b = mysqlConnection('mysql_b');
    $b->statement('SET SESSION innodb_lock_wait_timeout = 1');
    $a->beginTransaction();
    $a->table('aforo_snapshot')->where('id', 1)->lockForUpdate()->value('body');
    try {
        $b->transaction(fn () => $b->table('aforo_snapshot')->where('id', 1)->lockForUpdate()->value('body'));
        $this->fail('the second writer did not wait');
    } catch (QueryException $error) {
        expect($error->errorInfo[1])->toBe(1205); // lock wait timeout
    } finally {
        $a->rollBack();
    }
});

it('takes no gap locks at READ COMMITTED: an insert next to a locked empty range does not wait', function () {
    $a = mysqlConnection();
    $b = mysqlConnection('mysql_b');
    foreach ([$a, $b] as $db) {
        $db->statement('SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED');
    }
    $b->statement('SET SESSION innodb_lock_wait_timeout = 1');
    $a->beginTransaction();
    expect($a->table('aforo_bookings')->where('event_id', 'event-gap')->lockForUpdate()->get())->toHaveCount(0);
    try {
        $b->table('aforo_bookings')->insert(['id' => 'b-gap', 'event_id' => 'event-gap', 'user_id' => 'u', 'status' => 'confirmed', 'seats' => 1]);
        expect($b->table('aforo_bookings')->where('id', 'b-gap')->exists())->toBeTrue();
    } finally {
        $a->rollBack();
    }
});

it('retries a unit that hit a deadlock from a fresh read and counts the retry in /metrics', function () {
    $this->runtime->prepare();
    $calls = 0;
    $result = $this->runtime->run(function (Aforo $aforo) use (&$calls): string {
        $calls++;
        $aforo->store->addBooking(bookingFor('b-'.$calls, 'confirmed'));
        if ($calls === 1) {
            throw new QueryException('mysql', 'UPDATE x', [], new PDOException('SQLSTATE[40001]: Serialization failure: 1213 Deadlock found when trying to get lock; try restarting transaction'));
        }

        return 'done';
    });

    expect($result)->toBe('done')->and($calls)->toBe(2);
    $metrics = $this->runtime->run(fn (Aforo $aforo): array => $aforo->metrics->counters);
    $retries = array_values(array_filter($metrics, fn (array $c): bool => $c['name'] === 'aforo_db_retries_total'));
    expect($retries[0]['value'] ?? 0)->toBe(1)
        ->and(mysqlConnection()->table('aforo_bookings')->where('id', 'like', 'b-%')->pluck('id')->all())->toBe(['b-2']);
});

it('refuses a unit when the snapshot row is missing instead of racing to create it (review finding 5)', function () {
    mysqlConnection()->table('aforo_snapshot')->delete();
    expect(fn () => $this->runtime->run(fn (): null => null))
        ->toThrow(RuntimeException::class, 'aforo_snapshot row 1 is missing');
    expect(mysqlConnection()->table('aforo_snapshot')->count())->toBe(0);
});

it('rolls back when a mirror update finds no row, and prepare refuses a drifted mirror (review finding 6)', function () {
    $this->runtime->prepare();
    $this->runtime->run(function (Aforo $aforo): void {
        $aforo->store->addBooking(bookingFor('b-1', 'confirmed'));
    });
    $db = mysqlConnection();
    $db->table('aforo_bookings')->where('id', 'b-1')->delete();

    expect(fn () => $this->runtime->run(function (Aforo $aforo): void {
        $aforo->store->bookings['b-1']->status = 'cancelled';
    }))->toThrow(RuntimeException::class, 'aforo_bookings drifted');
    expect($this->runtime->run(fn (Aforo $aforo): string => $aforo->store->bookings['b-1']->status))->toBe('confirmed')
        ->and(fn () => $this->repo->prepare())->toThrow(RuntimeException::class, 'the mirror drifted');
});
