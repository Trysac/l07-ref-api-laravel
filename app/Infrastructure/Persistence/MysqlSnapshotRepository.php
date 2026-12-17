<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use App\Application\Errors\ProblemError;
use App\Application\Store;
use Closure;
use Illuminate\Database\Connection;
use Illuminate\Database\DetectsConcurrencyErrors;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use RuntimeException;

/**
 * The {@see AppState} snapshot on MySQL 8.4 (ADR 0008, docker phase D2).
 *
 * Each unit of work runs at READ COMMITTED inside one transaction: the snapshot row is read with
 * `lockForUpdate()` (ADR 0001), so writers queue on that row lock. In the same transaction the
 * bookings are mirrored into `aforo_bookings`, whose generated column `active_key` carries a
 * UNIQUE index (ADR 0002): a second active booking of one user for one event cannot be stored
 * even if a code path forgot the RN-02 check. Deadlocks and lock-wait timeouts retry the whole
 * unit up to {@see self::ATTEMPTS} times from a fresh read; retries are counted in `/metrics`.
 */
final class MysqlSnapshotRepository implements StateRepository
{
    use DetectsConcurrencyErrors;

    public const ATTEMPTS = 3;

    public const MIGRATIONS = 'database/migrations/mysql';

    private const ACTIVE = ['confirmed', 'waitlisted'];

    /** Retries seen by this process and not yet added to the stored metrics. */
    private static int $pendingRetries = 0;

    /** @param  Closure(int): void|null  $pause  sleeps between attempts (tests pass a no-op) */
    public function __construct(private readonly Connection $db, private readonly ?Closure $pause = null) {}

    public function prepare(): void
    {
        Artisan::call('migrate', ['--database' => $this->db->getName(), '--path' => self::MIGRATIONS, '--force' => true]);
        $this->db->table('aforo_snapshot')->insertOrIgnore(['id' => 1, 'body' => '']);
        $this->assertMirrorMatches();
    }

    /**
     * The mirror can drift from the snapshot (it is written, never read): refuse to start when the
     * row counts differ (ADR 0008 review, finding 6).
     */
    public function assertMirrorMatches(): void
    {
        $raw = $this->db->table('aforo_snapshot')->where('id', 1)->value('body');
        $state = SnapshotRepository::decode(is_string($raw) ? $raw : null);
        $expected = $state === null ? 0 : count($state->store->bookings);
        $actual = $this->db->table('aforo_bookings')->count();
        if ($expected !== $actual) {
            throw new RuntimeException("aforo_bookings has {$actual} rows but the snapshot holds {$expected} bookings: the mirror drifted.");
        }
    }

    /**
     * @template T
     *
     * @param  Closure(?AppState): array{0: AppState, 1: T}  $work
     * @return T
     */
    public function transaction(Closure $work): mixed
    {
        $this->readCommitted();
        for ($attempt = 1; ; $attempt++) {
            try {
                $retries = self::$pendingRetries;
                $result = $this->db->transaction(fn (): mixed => $this->unit($work, $retries), 1);
                self::$pendingRetries -= $retries;

                return $result;
            } catch (QueryException $error) {
                if ($attempt >= self::ATTEMPTS || ! $this->causedByConcurrencyError($error)) {
                    throw $error;
                }
                self::$pendingRetries++;
                ($this->pause ?? static fn (int $n) => usleep(random_int(2_000, 20_000) * $n))($attempt);
            }
        }
    }

    /** The session isolation level this repository runs at (tests). */
    public function isolation(): string
    {
        $this->readCommitted();

        return (string) $this->db->scalar('SELECT @@transaction_isolation');
    }

    /**
     * @template T
     *
     * @param  Closure(?AppState): array{0: AppState, 1: T}  $work
     * @return T
     */
    private function unit(Closure $work, int $retries): mixed
    {
        // Precondition: row 1 exists (aforo:prepare). At READ COMMITTED a locking read of a missing
        // row locks nothing, so two first writers could both "create" it and one update would be lost.
        $row = $this->db->table('aforo_snapshot')->where('id', 1)->lockForUpdate()->first(['body']);
        if ($row === null) {
            throw new RuntimeException('aforo_snapshot row 1 is missing: run php artisan aforo:prepare first.');
        }
        $raw = $row->body ?? null;
        $current = SnapshotRepository::decode(is_string($raw) ? $raw : null);
        $before = $current === null ? [] : self::bookingRows($current->store);
        [$state, $result] = $work($current);
        for ($i = 0; $i < $retries; $i++) {
            $state->metrics->inc('aforo_db_retries_total', ['reason' => 'deadlock_or_lock_timeout']);
        }
        $this->db->table('aforo_snapshot')->where('id', 1)->update(['body' => serialize($state)]);
        $this->mirrorBookings($before, self::bookingRows($state->store));

        return $result;
    }

    private function readCommitted(): void
    {
        // The `mysql` connection sets it on every connect, so Octane reconnects keep it
        // (config/database.php isolation_level). Any other connection gets it per unit; no flag is
        // remembered, since a reconnect would silently drop a session setting.
        if ($this->db->getConfig('isolation_level') !== 'READ COMMITTED') {
            $this->db->statement('SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED');
        }
    }

    /**
     * @param  array<string, array{id: string, event_id: string, user_id: string, status: string, seats: int}>  $before
     * @param  array<string, array{id: string, event_id: string, user_id: string, status: string, seats: int}>  $after
     */
    private function mirrorBookings(array $before, array $after): void
    {
        $gone = array_keys(array_diff_key($before, $after));
        foreach (array_chunk($gone, 500) as $ids) {
            $this->db->table('aforo_bookings')->whereIn('id', $ids)->delete();
        }
        $changed = array_filter($after, static fn (array $row, string $id): bool => ($before[$id] ?? null) !== $row, ARRAY_FILTER_USE_BOTH);
        // Rows leaving the active set first, so a cancel and a rebook in one unit never collide.
        usort($changed, static fn (array $a, array $b): int => in_array($a['status'], self::ACTIVE, true) <=> in_array($b['status'], self::ACTIVE, true));
        // Plain INSERT and UPDATE, never ON DUPLICATE KEY UPDATE: that would turn an `active_key`
        // collision into a silent update of the other row.
        try {
            $new = array_values(array_filter($changed, static fn (array $row): bool => ! isset($before[$row['id']])));
            foreach ($changed as $row) {
                if (isset($before[$row['id']])) {
                    $updated = $this->db->table('aforo_bookings')->where('id', $row['id'])->update(['status' => $row['status'], 'seats' => $row['seats']]);
                    // MySQL counts changed rows: 0 means the row is missing or already held these
                    // values, i.e. the mirror drifted. Roll the unit back instead of losing the guard.
                    if ($updated !== 1) {
                        throw new RuntimeException("aforo_bookings drifted: booking {$row['id']} was not updated.");
                    }
                }
            }
            foreach (array_chunk($new, 500) as $rows) {
                $this->db->table('aforo_bookings')->insert($rows);
            }
        } catch (QueryException $error) {
            if (($error->errorInfo[1] ?? null) === 1062 && str_contains($error->getMessage(), 'active_key')) {
                throw new ProblemError('booking-exists');
            }
            throw $error;
        }
    }

    /** @return array<string, array{id: string, event_id: string, user_id: string, status: string, seats: int}> */
    private static function bookingRows(Store $store): array
    {
        $rows = [];
        foreach ($store->bookings as $booking) {
            $rows[$booking->id] = ['id' => $booking->id, 'event_id' => $booking->eventId, 'user_id' => $booking->userId, 'status' => $booking->status, 'seats' => $booking->seats];
        }

        return $rows;
    }
}
