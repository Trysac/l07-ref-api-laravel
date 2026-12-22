<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use App\Application\Errors\ProblemError;
use App\Application\Metrics;
use App\Application\Store;
use App\Application\Table;
use App\Domain\Rules;
use Closure;
use Illuminate\Database\Connection;
use Illuminate\Database\DetectsConcurrencyErrors;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;

/**
 * The Aforo state on MySQL 8.4 as one table per collection (ADR 0009, amending ADR 0008).
 *
 * Each unit of work is one transaction at READ COMMITTED. It reads only the rows it touches:
 * the event row with `lockForUpdate()` (ADR 0001), so bookings of one event queue on that row and
 * bookings of other events run in parallel; bookings are real reads of `aforo_bookings`, whose
 * `active_key` UNIQUE index (ADR 0002) guards RN-02. Every other row is written with a version
 * check, and unique keys (e-mail, slug, membership, Idempotency-Key) settle races between units.
 * A deadlock, lock-wait timeout, version conflict or duplicate key reruns the whole unit from fresh
 * reads, at most {@see self::ATTEMPTS} times; reruns are counted in `aforo_db_retries_total`.
 * Counters are added after the commit, outside the row locks.
 */
final class MysqlStateRepository implements StateRepository
{
    use DetectsConcurrencyErrors;

    public const ATTEMPTS = 5;

    public const MIGRATIONS = 'database/migrations/mysql';

    /** Store table => [MySQL table, column => entry property or extractor]. */
    private const SPEC = [
        'users' => ['aforo_users', []],
        'usersByEmail' => ['aforo_users_by_email', []],
        'orgs' => ['aforo_orgs', ['slug' => 'slug']],
        'memberships' => ['aforo_memberships', ['org_id' => 'orgId', 'user_id' => 'userId']],
        'invitations' => ['aforo_invitations', ['org_id' => 'orgId', 'email' => 'email']],
        'invitationsByEmail' => ['aforo_invitations_by_email', []],
        'venues' => ['aforo_venues', ['org_id' => 'orgId']],
        'events' => ['aforo_events', ['org_id' => 'orgId']],
        'bookings' => ['aforo_bookings', ['org_id' => 'orgId', 'event_id' => 'eventId', 'user_id' => 'userId', 'status' => 'status', 'seats' => 'seats', 'seq' => 'seq']],
        'webhooks' => ['aforo_webhooks', ['org_id' => 'orgId']],
        'deliveries' => ['aforo_deliveries', ['webhook_id' => 'webhookId', 'status' => 'status']],
        'audit' => ['aforo_audit', ['org_id' => 'orgId', 'seq' => 'seq', 'at' => 'at']],
        'calendarTokens' => ['aforo_calendar_tokens', []],
        'refreshTokens' => ['aforo_refresh_tokens', ['family_id' => 'familyId', 'expires_at' => 'expiresAt']],
        'revokedFamilies' => ['aforo_revoked_families', []],
        'idempotency' => ['aforo_idempotency', ['expires_at' => 'expiresAt']],
    ];

    /** Every table a reset empties (metrics and metadata stay, as with the snapshot). */
    public const TABLES = [
        'aforo_users', 'aforo_users_by_email', 'aforo_orgs', 'aforo_memberships', 'aforo_invitations',
        'aforo_invitations_by_email', 'aforo_venues', 'aforo_events', 'aforo_bookings', 'aforo_webhooks',
        'aforo_deliveries', 'aforo_audit', 'aforo_calendar_tokens', 'aforo_refresh_tokens',
        'aforo_revoked_families', 'aforo_idempotency', 'aforo_limits',
    ];

    /** The last UUIDv7 sequence value this process handed out (ids stay increasing per process). */
    private static int $idLast = 0;

    /** @param  Closure(int): void|null  $pause  sleeps between attempts (tests pass a no-op) */
    public function __construct(private readonly Connection $db, private readonly ?Closure $pause = null) {}

    /** Schema (forward-only migrations) and, once, the import of an ADR 0008 snapshot row. */
    public function prepare(): void
    {
        Artisan::call('migrate', ['--database' => $this->db->getName(), '--path' => self::MIGRATIONS, '--force' => true]);
        $this->importSnapshot();
    }

    /**
     * @template T
     *
     * @param  Closure(?AppState): array{0: AppState, 1: T}  $work
     * @return T
     */
    public function transaction(Closure $work, bool $readOnly = false): mixed
    {
        $this->readCommitted();
        $retries = [];
        try {
            for ($attempt = 1; ; $attempt++) {
                try {
                    $deltas = [];
                    $result = $this->db->transaction(function () use ($work, $readOnly, &$deltas): mixed {
                        [$result, $deltas] = $this->unit($work, $readOnly);

                        return $result;
                    }, 1);
                    $this->addCounters($deltas);

                    return $result;
                } catch (QueryException|ConcurrencyConflict $error) {
                    $reason = $error instanceof ConcurrencyConflict ? 'conflict' : ($this->causedByConcurrencyError($error) ? 'deadlock_or_lock_timeout' : null);
                    if ($reason === null || $attempt >= self::ATTEMPTS) {
                        if ($error instanceof ConcurrencyConflict && $error->isActiveKey()) {
                            throw new ProblemError('booking-exists');
                        }
                        throw $error;
                    }
                    $retries[$reason] = ($retries[$reason] ?? 0) + 1;
                    ($this->pause ?? static fn (int $n) => usleep(random_int(1_000, 10_000) * $n))($attempt);
                }
            }
        } finally {
            if ($retries !== []) {
                $metrics = new Metrics;
                foreach ($retries as $reason => $count) {
                    $metrics->inc('aforo_db_retries_total', ['reason' => $reason], $count);
                }
                $this->addCounters($metrics->deltas());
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
     * @return array{0: T, 1: array<string, array{name: string, labels: array<string, string>, value: int}>}
     */
    private function unit(Closure $work, bool $readOnly): array
    {
        $raw = $this->db->table('aforo_meta')->where('id', 1)->value('body');
        $meta = is_string($raw) && $raw !== '' ? SnapshotRepository::decodeValue($raw) : null;
        $current = is_array($meta) ? $this->stateFrom($meta, $readOnly) : null;
        $tables = $current?->store;
        [$state, $result] = $work($current);
        self::$idLast = max(self::$idLast, $state->idLast);
        if ($tables !== null && $state->store === $tables) {
            foreach (Store::TABLES as $name) {
                $table = $state->store->{$name};
                assert($table instanceof MysqlTable);
                $table->flush();
            }
            $bookings = $state->store->bookings;
            assert($bookings instanceof MysqlTable);
            $this->recountSeats($bookings->writtenValues('eventId'));
        } else {
            $this->replaceStore($state->store); // first start or test-mode reset
        }
        $limits = $state->limiters;
        if (! $limits instanceof MysqlTable) {
            $limits = $this->replaceTable($this->limitsTable(true), $state->limiters);
        }
        $limits->flush();
        $body = serialize(self::metaOf($state));
        if ($raw === null) {
            $this->db->table('aforo_meta')->insert(['id' => 1, 'body' => $body]);
        } elseif ($body !== $raw) {
            $this->db->table('aforo_meta')->where('id', 1)->update(['body' => $body]);
        }

        return [$result, $state->metrics->deltas()];
    }

    /** @param  array<string, mixed>  $meta */
    private function stateFrom(array $meta, bool $readOnly): AppState
    {
        $store = new Store(fn (string $name): MysqlTable => $this->table($name, ! $readOnly && $name === 'events'));
        $store->seedVersion = (string) ($meta['seedVersion'] ?? '');
        $store->allocateSeqWith($this->allocateSeq(...));

        return new AppState(
            $store,
            new Metrics($this->loadCounters(...)),
            (string) ($meta['jwtPem'] ?? ''),
            (string) ($meta['kid'] ?? ''),
            (string) ($meta['hmacKey'] ?? ''),
            (string) ($meta['boxKey'] ?? ''),
            (string) ($meta['seedPasswordHash'] ?? ''),
            self::$idLast,
            $this->limitsTable(true),
        );
    }

    /** @return array<string, string> */
    private static function metaOf(AppState $state): array
    {
        return [
            'jwtPem' => $state->jwtPem, 'kid' => $state->kid, 'hmacKey' => $state->hmacKey, 'boxKey' => $state->boxKey,
            'seedPasswordHash' => $state->seedPasswordHash, 'seedVersion' => $state->store->seedVersion,
        ];
    }

    /** @return MysqlTable<mixed> */
    private function table(string $name, bool $lockReads): MysqlTable
    {
        [$table, $columns] = self::SPEC[$name];

        return new MysqlTable($this->db, $table, $columns, $lockReads, $name === 'events' ? ['seats_taken', 'waitlist_taken'] : []);
    }

    /** @return MysqlTable<mixed> */
    private function limitsTable(bool $lockReads): MysqlTable
    {
        return new MysqlTable($this->db, 'aforo_limits', ['started' => static fn (mixed $w): ?float => is_array($w) && is_numeric($w[0] ?? null) ? (float) $w[0] : null], $lockReads);
    }

    /** Empties every store table and writes the given (in-memory) store instead. */
    private function replaceStore(Store $store): void
    {
        foreach (Store::TABLES as $name) {
            $this->replaceTable($this->table($name, false), $store->{$name})->flush();
        }
        $this->recountSeats(null);
    }

    /**
     * Keeps `aforo_events.seats_taken` / `waitlist_taken` in step with `aforo_bookings` (ADR 0010),
     * in the unit that wrote the bookings. The event rows are locked first (in id order), so every
     * unit that changed bookings of an event has committed before the count is taken, and a reader
     * that locks the event row sees bookings and counts of the same commit.
     *
     * @param  list<string>|null  $eventIds  null = every event (reset, import)
     */
    private function recountSeats(?array $eventIds): void
    {
        if ($eventIds === []) {
            return;
        }
        if ($eventIds !== null) {
            sort($eventIds, SORT_STRING);
            $this->db->table('aforo_events')->whereIn('id', $eventIds)->orderBy('id')->lockForUpdate()->pluck('id');
        }
        $seated = "'".implode("', '", Rules::SEATED)."'";
        $where = $eventIds === null ? '' : ' WHERE e.id IN ('.implode(', ', array_fill(0, count($eventIds), '?')).')';
        $this->db->update(
            'UPDATE aforo_events e SET'
            ." seats_taken = (SELECT COALESCE(SUM(b.seats), 0) FROM aforo_bookings b WHERE b.event_id = e.id AND b.status IN ({$seated})),"
            ." waitlist_taken = (SELECT COALESCE(SUM(b.seats), 0) FROM aforo_bookings b WHERE b.event_id = e.id AND b.status = 'waitlisted')"
            .$where,
            $eventIds ?? [],
        );
    }

    /**
     * @param  MysqlTable<mixed>  $target
     * @param  Table<mixed>  $source
     * @return MysqlTable<mixed>
     */
    private function replaceTable(MysqlTable $target, Table $source): MysqlTable
    {
        $target->clear();
        foreach ($source->all() as $key => $value) {
            $target->put((string) $key, $value);
        }

        return $target;
    }

    /** First value of a fresh block of {@see Store::SEQ_BLOCK} sequence numbers. */
    private function allocateSeq(): int
    {
        $this->db->table('aforo_seq')->insert(['taken_at' => now()->format('Y-m-d H:i:s')]);
        $id = (int) $this->db->getPdo()->lastInsertId();
        $this->db->table('aforo_seq')->where('id', $id)->delete();

        return $id * Store::SEQ_BLOCK;
    }

    /** @return array<string, array{name: string, labels: array<string, string>, value: int}> */
    private function loadCounters(): array
    {
        $out = [];
        foreach ($this->db->table('aforo_metrics')->orderBy('id')->get(['id', 'name', 'labels', 'value']) as $row) {
            $labels = json_decode((string) $row->labels, true);
            /** @var array<string, string> $labels */
            $labels = is_array($labels) ? $labels : [];
            $out[(string) $row->id] = ['name' => (string) $row->name, 'labels' => $labels, 'value' => (int) $row->value];
        }

        return $out;
    }

    /**
     * Adds a unit's counter increments in one autocommit statement after its commit, so hot
     * counters never hold a row lock across a unit. Best effort, as counters are.
     *
     * @param  array<string, array{name: string, labels: array<string, string>, value: int}>  $deltas
     */
    private function addCounters(array $deltas): void
    {
        if ($deltas === []) {
            return;
        }
        ksort($deltas, SORT_STRING); // same order in every process: no deadlock between two adds
        $rows = [];
        $bindings = [];
        foreach ($deltas as $key => $delta) {
            $rows[] = '(?, ?, ?, ?)';
            array_push($bindings, $key, $delta['name'], (string) json_encode($delta['labels']), $delta['value']);
        }
        $sql = 'INSERT INTO aforo_metrics (id, name, labels, value) VALUES '.implode(', ', $rows)
            .' AS new ON DUPLICATE KEY UPDATE value = aforo_metrics.value + new.value';
        for ($attempt = 1; ; $attempt++) {
            try {
                $this->db->statement($sql, $bindings);

                return;
            } catch (QueryException $error) {
                if ($attempt >= 3 || ! $this->causedByConcurrencyError($error)) {
                    report($error);

                    return;
                }
            }
        }
    }

    /**
     * Moves an ADR 0008 deployment over once: when no metadata row exists yet and the old
     * `aforo_snapshot` row holds a state, its store, windows and counters are written as rows.
     * The old row is kept (rollback = run the previous image against it).
     */
    private function importSnapshot(): void
    {
        if ($this->db->table('aforo_meta')->exists() || ! $this->db->getSchemaBuilder()->hasTable('aforo_snapshot')) {
            return;
        }
        $raw = $this->db->table('aforo_snapshot')->where('id', 1)->value('body');
        $state = SnapshotRepository::decode(is_string($raw) ? $raw : null);
        if ($state === null) {
            return;
        }
        $this->db->transaction(function () use ($state): void {
            $this->replaceStore($state->store);
            $this->replaceTable($this->limitsTable(false), $state->limiters)->flush();
            $this->db->table('aforo_metrics')->delete();
            $this->addCounters($state->metrics->all());
            $this->db->table('aforo_meta')->insert(['id' => 1, 'body' => serialize(self::metaOf($state))]);
        });
    }

    private function readCommitted(): void
    {
        // The `mysql` connection sets it on every connect, so Octane reconnects keep it
        // (config/database.php isolation_level). Any other connection gets it per unit.
        if ($this->db->getConfig('isolation_level') !== 'READ COMMITTED') {
            $this->db->statement('SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED');
        }
    }
}
