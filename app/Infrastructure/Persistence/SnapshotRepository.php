<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use App\Application\Metrics;
use App\Application\Model;
use App\Application\Store;
use App\Application\Table;
use Closure;
use DateTimeImmutable;
use PDO;
use RuntimeException;
use stdClass;
use Throwable;

/**
 * One SQLite row holding the serialized {@see AppState} (ADR 0006).
 *
 * Every request and every worker step runs inside `BEGIN IMMEDIATE`, so the web process and
 * the outbox worker never interleave writes. `:memory:` keeps the snapshot in this process.
 */
final class SnapshotRepository implements StateRepository
{
    /** Every class a snapshot may hold; anything else decodes inert (no gadget chains). */
    public const ALLOWED = [
        AppState::class,
        Store::class,
        Table::class,
        Metrics::class,
        Model\AuditEntry::class,
        Model\Booking::class,
        Model\CalendarToken::class,
        Model\Delivery::class,
        Model\Event::class,
        Model\IdempotencyRecord::class,
        Model\Invitation::class,
        Model\Membership::class,
        Model\Organization::class,
        Model\RefreshToken::class,
        Model\User::class,
        Model\Venue::class,
        Model\WebhookSubscription::class,
        DateTimeImmutable::class,
        stdClass::class,
    ];

    private static ?string $memory = null;

    private const CHECKPOINT_EVERY = 100;

    private ?PDO $pdo = null;

    /** Commits in this process (one repository is built per request). */
    private static int $commits = 0;

    public function __construct(private readonly string $path) {}

    /** Forgets the in-process snapshot (tests only). */
    public static function forgetMemory(): void
    {
        self::$memory = null;
    }

    /** Creates the schema when missing. Forward-only: never alters an existing table. */
    public function prepare(): void
    {
        if ($this->inMemory()) {
            return;
        }
        $this->connection()->exec('CREATE TABLE IF NOT EXISTS aforo_snapshot (id INTEGER PRIMARY KEY CHECK (id = 1), body BLOB NOT NULL)');
    }

    /**
     * @template T
     *
     * @param  Closure(?AppState): array{0: AppState, 1: T}  $work
     * @return T
     */
    public function transaction(Closure $work, bool $readOnly = false): mixed
    {
        if ($this->inMemory()) {
            [$state, $result] = $work(self::decode(self::$memory));
            self::$memory = serialize($state);

            return $result;
        }
        $pdo = $this->connection();
        $pdo->exec('BEGIN IMMEDIATE');
        try {
            $statement = $pdo->query('SELECT body FROM aforo_snapshot WHERE id = 1');
            $raw = $statement === false ? false : $statement->fetchColumn();
            if ($statement !== false) {
                $statement->closeCursor();
            }
            [$state, $result] = $work(self::decode(is_string($raw) ? $raw : null));
            $save = $pdo->prepare('INSERT INTO aforo_snapshot (id, body) VALUES (1, :body) ON CONFLICT (id) DO UPDATE SET body = excluded.body');
            $save->bindValue(':body', serialize($state), PDO::PARAM_LOB);
            $save->execute();
            $pdo->exec('COMMIT');
            // Every unit rewrites the whole snapshot: truncate the WAL now and then so it stays
            // bounded (E005: 760 MB after one conformance run). Best effort; busy is fine.
            if (++self::$commits % self::CHECKPOINT_EVERY === 0) {
                $pdo->exec('PRAGMA wal_checkpoint(TRUNCATE)');
            }

            return $result;
        } catch (Throwable $error) {
            $pdo->exec('ROLLBACK');
            throw $error;
        }
    }

    private function inMemory(): bool
    {
        return $this->path === '' || $this->path === ':memory:';
    }

    private function connection(): PDO
    {
        if ($this->pdo instanceof PDO) {
            return $this->pdo;
        }
        $directory = dirname($this->path);
        if (! is_dir($directory) && ! mkdir($directory, 0o775, true) && ! is_dir($directory)) {
            throw new RuntimeException('Cannot create the database directory.');
        }
        $pdo = new PDO('sqlite:'.$this->path, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $pdo->exec('PRAGMA busy_timeout = 30000');
        $pdo->exec('PRAGMA journal_mode = WAL');
        $this->pdo = $pdo;
        $this->prepare();

        return $pdo;
    }

    /** One stored entry of a MySQL table (ADR 0009), with the same class allow-list. */
    public static function decodeValue(string $raw): mixed
    {
        return unserialize($raw, ['allowed_classes' => self::ALLOWED]);
    }

    public static function decode(?string $raw): ?AppState
    {
        if ($raw === null || $raw === '') {
            return null;
        }
        $state = unserialize($raw, ['allowed_classes' => self::ALLOWED]);

        return $state instanceof AppState ? $state : throw new RuntimeException('The stored snapshot is not an Aforo state.');
    }
}
