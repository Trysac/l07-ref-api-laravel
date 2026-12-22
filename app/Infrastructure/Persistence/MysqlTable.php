<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use App\Application\Table;
use Closure;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;

/**
 * One {@see Table} of the store as MySQL rows (ADR 0009): `id`, `ver`, `body` (the serialized
 * entry) and a few columns copied from the entry so `where()`, TTL deletes and unique indexes work.
 *
 * Within one unit of work every row read is kept in an identity map. Reads are plain consistent
 * reads at READ COMMITTED, except on tables built with `$lockReads` (the event row, ADR 0001, and
 * rate-limit windows), which use `SELECT ... FOR UPDATE`. {@see self::flush()} writes only entries
 * that changed, each guarded by its row version: an update or delete that finds another version
 * throws {@see ConcurrencyConflict}, and the repository reruns the unit from fresh reads.
 *
 * @template TValue
 *
 * @extends Table<TValue>
 */
final class MysqlTable extends Table
{
    /** @var array<string, array{value: mixed, ver: ?int, raw: ?string, locked: bool, gone: bool}> ver null = new row, -1 = removed unread */
    private array $entries = [];

    /** @var array<string, true> keys known to be absent */
    private array $missing = [];

    /** @var array<string, true> "property=value" queries already answered from the database */
    private array $complete = [];

    /** @var array<string, true> keys put without this unit knowing whether the row exists */
    private array $blind = [];

    /** @var array<string, array<string, int>> key => columns kept by the database, not by the entry (ADR 0010) */
    private array $derivedValues = [];

    /** @var list<mixed> entries this unit inserted, updated or deleted, as last held */
    private array $written = [];

    private bool $loadedAll = false;

    private bool $cleared = false;

    /**
     * @param  array<string, string|Closure(mixed): (string|int|float|null)>  $columns  column => entry property or extractor
     * @param  list<string>  $derived  integer columns the repository maintains (read with every row, never written here)
     */
    public function __construct(
        private readonly Connection $db,
        public readonly string $table,
        private readonly array $columns = [],
        private readonly bool $lockReads = false,
        private readonly array $derived = [],
    ) {
        parent::__construct();
    }

    public function get(string $key): mixed
    {
        $entry = $this->entries[$key] ?? null;
        if ($entry !== null) {
            if ($entry['gone']) {
                return null;
            }
            if ($this->lockReads && ! $entry['locked'] && $entry['ver'] !== null) {
                $this->relock($key);
            }

            return $entry['value'];
        }
        if (isset($this->missing[$key]) || $this->loadedAll || $this->cleared) {
            return null;
        }

        return $this->fetch($key, $this->lockReads);
    }

    public function put(string $key, mixed $value): void
    {
        unset($this->missing[$key]);
        if (isset($this->entries[$key])) {
            $this->entries[$key]['value'] = $value;
            $this->entries[$key]['gone'] = false;
            if ($this->entries[$key]['ver'] === -1) {
                $this->entries[$key]['ver'] = null;
                $this->blind[$key] = true;
            }

            return;
        }
        $this->entries[$key] = ['value' => $value, 'ver' => null, 'raw' => null, 'locked' => false, 'gone' => false];
        if (! $this->cleared && ! $this->loadedAll) {
            $this->blind[$key] = true; // written without reading: it may already exist
        }
    }

    public function remove(string $key): void
    {
        if (isset($this->entries[$key])) {
            if ($this->entries[$key]['ver'] === null) {
                unset($this->entries[$key]);
                $this->missing[$key] = true;
            } else {
                $this->entries[$key]['gone'] = true;
            }

            return;
        }
        if (! isset($this->missing[$key]) && ! $this->cleared) {
            $this->entries[$key] = ['value' => null, 'ver' => -1, 'raw' => null, 'locked' => false, 'gone' => true];
        }
    }

    public function lock(string $key): void
    {
        $entry = $this->entries[$key] ?? null;
        if ($entry === null) {
            if (! isset($this->missing[$key]) && ! $this->cleared) {
                $this->fetch($key, true);
            }
        } elseif (! $entry['locked'] && $entry['ver'] !== null && $entry['ver'] >= 0) {
            $this->relock($key);
        }
    }

    public function where(string $property, string|int|bool $value): array
    {
        $column = $this->columnOf($property);
        if ($column === null) {
            return array_values(array_filter($this->all(), static fn (mixed $row): bool => self::matches($row, $property, $value)));
        }
        $query = $property.'='.json_encode($value);
        if (! $this->loadedAll && ! $this->cleared && ! isset($this->complete[$query])) {
            $this->absorb($this->db->table($this->table)->where($column, is_bool($value) ? (int) $value : $value)->get($this->selected(true)));
            $this->complete[$query] = true;
        }
        $out = [];
        foreach ($this->entries as $entry) {
            if (! $entry['gone'] && self::matches($entry['value'], $property, $value)) {
                $out[] = $entry['value'];
            }
        }

        return $out;
    }

    public function all(): array
    {
        if (! $this->loadedAll && ! $this->cleared) {
            $this->absorb($this->db->table($this->table)->get($this->selected(true)));
            $this->loadedAll = true;
        }
        $out = [];
        foreach ($this->entries as $key => $entry) {
            if (! $entry['gone']) {
                $out[(string) $key] = $entry['value'];
            }
        }

        return $out;
    }

    public function clear(): void
    {
        $this->cleared = true;
        $this->entries = [];
        $this->missing = [];
        $this->complete = [];
        $this->blind = [];
        $this->derivedValues = [];
    }

    /** TTL delete on the indexed column (docker phase D7). */
    public function deleteBefore(string $property, DateTimeImmutable $limit, bool $inclusive): int
    {
        $column = $this->columnOf($property);
        if ($column === null || $this->cleared) {
            return parent::deleteBefore($property, $limit, $inclusive);
        }
        foreach ($this->entries as $key => $entry) {
            $at = is_object($entry['value']) ? ($entry['value']->{$property} ?? null) : null;
            if ($at instanceof DateTimeImmutable && ($at < $limit || ($inclusive && $at == $limit))) {
                unset($this->entries[$key]);
            }
        }

        return $this->db->table($this->table)->where($column, $inclusive ? '<=' : '<', self::time($limit))->delete();
    }

    public function deleteUnreferenced(Table $other, string $property): int
    {
        if (! $other instanceof self || $this->cleared || ($column = $other->columnOf($property)) === null) {
            return parent::deleteUnreferenced($other, $property);
        }
        $this->entries = [];

        return $this->db->affectingStatement(
            "DELETE FROM {$this->table} WHERE NOT EXISTS (SELECT 1 FROM {$other->table} o WHERE o.{$column} = {$this->table}.id)",
        );
    }

    public function deleteStale(float $before): int
    {
        if (! isset($this->columns['started']) || $this->cleared) {
            return parent::deleteStale($before);
        }
        $this->entries = [];

        return $this->db->table($this->table)->where('started', '<', $before)->delete();
    }

    /**
     * Writes what changed: deletes, then updates (version-checked), then inserts in batches.
     * Rows leave unique indexes before new rows enter them (a cancel and a rebook in one unit).
     */
    public function flush(): void
    {
        $this->written = [];
        if ($this->cleared) {
            $this->db->table($this->table)->delete();
        }
        try {
            foreach ($this->entries as $key => $entry) {
                $key = (string) $key;
                if ($entry['gone'] && $entry['ver'] !== null) {
                    $query = $this->db->table($this->table)->where('id', $key);
                    if ($entry['ver'] >= 0) {
                        $query->where('ver', $entry['ver']);
                    }
                    if ($query->delete() !== 1 && $entry['ver'] >= 0) {
                        throw new ConcurrencyConflict("{$this->table} {$key} changed before it was deleted");
                    }
                    $this->written[] = $entry['value'];
                    $this->entries[$key] = ['ver' => null] + $entry;
                }
            }
            try {
                $this->writeChanges();
            } catch (QueryException $error) {
                if (($error->errorInfo[1] ?? null) !== 1062 || $this->blind === []) {
                    throw $error;
                }
                // A key put without being read already had a row: update it instead (one query).
                $this->resolveBlind();
                $this->writeChanges();
            }
        } catch (QueryException $error) {
            if (($error->errorInfo[1] ?? null) === 1062) {
                throw new ConcurrencyConflict("{$this->table}: ".$error->getMessage(), $error);
            }
            throw $error;
        }
    }

    /** Version-checked updates, then inserts in batches; entries written are marked clean. */
    private function writeChanges(): void
    {
        foreach ($this->entries as $key => $entry) {
            $key = (string) $key;
            if ($entry['gone'] || $entry['ver'] === null) {
                continue;
            }
            $raw = serialize($entry['value']);
            if ($raw === $entry['raw']) {
                continue;
            }
            $updated = $this->db->table($this->table)->where('id', $key)->where('ver', $entry['ver'])
                ->update(['ver' => $entry['ver'] + 1, 'body' => $raw] + $this->columnValues($entry['value']));
            if ($updated !== 1) {
                throw new ConcurrencyConflict("{$this->table} {$key} changed since it was read");
            }
            $this->written[] = $entry['value'];
            $this->entries[$key] = ['ver' => $entry['ver'] + 1, 'raw' => $raw] + $entry;
        }
        $inserts = [];
        foreach ($this->entries as $key => $entry) {
            if (! $entry['gone'] && $entry['ver'] === null) {
                $inserts[(string) $key] = ['id' => (string) $key, 'ver' => 1, 'body' => serialize($entry['value'])] + $this->columnValues($entry['value']);
            }
        }
        foreach (array_chunk($inserts, 200, true) as $rows) {
            $this->db->table($this->table)->insert(array_values($rows));
            foreach ($rows as $key => $row) {
                $entry = $this->entries[(string) $key];
                $this->entries[(string) $key] = ['ver' => 1, 'raw' => $row['body']] + $entry;
                $this->written[] = $entry['value'];
                unset($this->blind[(string) $key]);
            }
        }
    }

    /**
     * A key put without being read (e.g. revoking a token family twice) may already have a row:
     * one query per table finds those rows, which are then updated (version-checked) instead of
     * inserted. Keys that do not exist stay inserts, so unique keys still settle real races.
     */
    private function resolveBlind(): void
    {
        $keys = [];
        foreach (array_keys($this->blind) as $key) {
            $entry = $this->entries[$key] ?? null;
            if ($entry !== null && ! $entry['gone'] && $entry['ver'] === null) {
                $keys[] = (string) $key;
            }
        }
        $this->blind = [];
        foreach (array_chunk($keys, 500) as $chunk) {
            foreach ($this->db->table($this->table)->whereIn('id', $chunk)->get(['id', 'ver']) as $row) {
                $row = (array) $row;
                $this->entries[(string) $row['id']]['ver'] = (int) $row['ver'];
            }
        }
    }

    /**
     * Columns the repository keeps for a row this unit read (e.g. an event's seat counts), as of
     * that read; null when the row was not read or the table keeps none.
     *
     * @return array<string, int>|null
     */
    public function derived(string $key): ?array
    {
        return $this->derivedValues[$key] ?? null;
    }

    /** Whether this unit holds (read, created or queried) any entry whose property has the value. */
    public function holds(string $property, string|int|bool $value): bool
    {
        if (isset($this->complete[$property.'='.json_encode($value)])) {
            return true;
        }
        foreach ($this->entries as $entry) {
            if (self::matches($entry['value'], $property, $value)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Distinct values of a property over the entries the last flush wrote.
     *
     * @return list<string>
     */
    public function writtenValues(string $property): array
    {
        $out = [];
        foreach ($this->written as $value) {
            $v = is_object($value) ? ($value->{$property} ?? null) : null;
            if (is_string($v)) {
                $out[$v] = true;
            }
        }

        return array_map('strval', array_keys($out));
    }

    /** @return list<string> */
    private function selected(bool $withId = false): array
    {
        return [...($withId ? ['id'] : []), 'ver', 'body', ...$this->derived];
    }

    /** @param  array<string, mixed>  $row */
    private function keepDerived(string $key, array $row): void
    {
        if ($this->derived === []) {
            return;
        }
        $values = [];
        foreach ($this->derived as $column) {
            $values[$column] = (int) ($row[$column] ?? 0);
        }
        $this->derivedValues[$key] = $values;
    }

    public function columnOf(string $property): ?string
    {
        foreach ($this->columns as $column => $source) {
            if ($source === $property) {
                return $column;
            }
        }

        return null;
    }

    private function fetch(string $key, bool $lock): mixed
    {
        $query = $this->db->table($this->table)->where('id', $key);
        if ($lock) {
            $query->lockForUpdate();
        }
        $row = $query->first($this->selected());
        if ($row === null) {
            $this->missing[$key] = true;

            return null;
        }
        $this->keepDerived($key, (array) $row);
        $raw = (string) $row->body;
        $value = SnapshotRepository::decodeValue($raw);
        $this->entries[$key] = ['value' => $value, 'ver' => (int) $row->ver, 'raw' => $raw, 'locked' => $lock, 'gone' => false];

        return $value;
    }

    /** Takes the lock of a row read without it; another version since the read means a conflict. */
    private function relock(string $key): void
    {
        $row = $this->db->table($this->table)->where('id', $key)->lockForUpdate()->first(['ver', ...$this->derived]);
        if ($row === null || (int) $row->ver !== $this->entries[$key]['ver']) {
            throw new ConcurrencyConflict("{$this->table} {$key} changed before it was locked");
        }
        $this->keepDerived($key, (array) $row); // the locked read is the current count
        $this->entries[$key]['locked'] = true;
    }

    /** @param  iterable<object>  $rows */
    private function absorb(iterable $rows): void
    {
        foreach ($rows as $row) {
            $row = (array) $row;
            $key = (string) $row['id'];
            if (isset($this->entries[$key]) || isset($this->missing[$key])) {
                continue; // the copy this unit already holds (or deleted) wins
            }
            $raw = (string) $row['body'];
            $this->entries[$key] = ['value' => SnapshotRepository::decodeValue($raw), 'ver' => (int) $row['ver'], 'raw' => $raw, 'locked' => false, 'gone' => false];
            $this->keepDerived($key, $row);
        }
    }

    /** @return array<string, string|int|float|null> */
    private function columnValues(mixed $value): array
    {
        $out = [];
        foreach ($this->columns as $column => $source) {
            $raw = is_string($source) ? (is_object($value) ? ($value->{$source} ?? null) : null) : $source($value);
            $out[$column] = match (true) {
                $raw instanceof DateTimeImmutable => self::time($raw),
                is_bool($raw) => (int) $raw,
                is_string($raw), is_int($raw), is_float($raw), $raw === null => $raw,
                default => null,
            };
        }

        return $out;
    }

    private static function time(DateTimeImmutable $at): string
    {
        return $at->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.u');
    }
}
