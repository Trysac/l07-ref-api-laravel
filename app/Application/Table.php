<?php

declare(strict_types=1);

namespace App\Application;

use ArrayAccess;
use ArrayIterator;
use Countable;
use DateTimeImmutable;
use IteratorAggregate;
use OutOfBoundsException;
use Traversable;

/**
 * One keyed collection of the {@see Store} (ADR 0009). This base class keeps the rows in memory
 * (SQLite snapshot, tests); the MySQL store subclasses it to read and write one row per entry.
 *
 * Use cases read by key (`$table[$id]`) or through {@see self::where()} on a property; walking the
 * whole collection is left to maintenance and test-mode paths.
 *
 * @template TValue
 *
 * @implements ArrayAccess<string, TValue>
 * @implements IteratorAggregate<string, TValue>
 */
class Table implements ArrayAccess, Countable, IteratorAggregate
{
    /**
     * Properties that never change once an entry is stored: `where()` on them uses an index
     * built on first use in this process (never serialized).
     */
    public const STABLE = ['orgId', 'eventId', 'userId', 'webhookId', 'email', 'familyId', 'slug'];

    /** @var array<string, TValue> */
    protected array $rows = [];

    /** @var array<string, array<string, array<string, true>>> property => value => keys */
    private array $index = [];

    /** @param  array<string, TValue>  $rows */
    public function __construct(array $rows = [])
    {
        $this->rows = $rows;
    }

    /** @return TValue|null */
    public function get(string $key): mixed
    {
        return $this->rows[$key] ?? null;
    }

    /** @param  TValue  $value */
    public function put(string $key, mixed $value): void
    {
        $this->unindex($key);
        $this->rows[$key] = $value;
        $this->reindex($key);
    }

    public function remove(string $key): void
    {
        $this->unindex($key);
        unset($this->rows[$key]);
    }

    /**
     * Entries whose property equals the value, in insertion order.
     *
     * @return list<TValue>
     */
    public function where(string $property, string|int|bool $value): array
    {
        if (in_array($property, self::STABLE, true) && is_string($value)) {
            $this->index[$property] ??= $this->build($property);
            $keys = array_keys($this->index[$property][$value] ?? []);
            $out = [];
            foreach ($keys as $key) {
                $row = $this->rows[$key] ?? null;
                if ($row !== null && self::matches($row, $property, $value)) {
                    $out[] = $row;
                }
            }

            return $out;
        }

        return array_values(array_filter($this->all(), static fn (mixed $row): bool => self::matches($row, $property, $value)));
    }

    /**
     * Takes the entry's lock until the unit ends (MySQL; a no-op in memory, where the whole unit
     * already runs under one write lock). Use it before a check that spans several entries.
     */
    public function lock(string $key): void {}

    /**
     * Columns a database keeps for the entry outside the entry itself (ADR 0010: an event's seat
     * counts), as read in this unit. In memory there are none: callers compute the value.
     *
     * @return array<string, int>|null
     */
    public function derived(string $key): ?array
    {
        return null;
    }

    /** Whether this unit may have changed entries whose property has the value (memory: always). */
    public function holds(string $property, string|int|bool $value): bool
    {
        return true;
    }

    /** @return array<string, TValue> */
    public function all(): array
    {
        return $this->rows;
    }

    public function clear(): void
    {
        $this->rows = [];
        $this->index = [];
    }

    /**
     * Drops entries whose date property is before the limit (or at it, when inclusive) and
     * returns how many went (bounded state, docker phase D7).
     */
    public function deleteBefore(string $property, DateTimeImmutable $limit, bool $inclusive): int
    {
        $gone = 0;
        foreach ($this->all() as $key => $row) {
            $at = is_object($row) ? ($row->{$property} ?? null) : null;
            if ($at instanceof DateTimeImmutable && ($at < $limit || ($inclusive && $at == $limit))) {
                $this->remove((string) $key);
                $gone++;
            }
        }

        return $gone;
    }

    /**
     * Drops rate-limit windows (`[start, used]`) that started before the limit; returns how many.
     */
    public function deleteStale(float $before): int
    {
        $gone = 0;
        foreach ($this->all() as $key => $row) {
            if (is_array($row) && is_numeric($row[0] ?? null) && (float) $row[0] < $before) {
                $this->remove((string) $key);
                $gone++;
            }
        }

        return $gone;
    }

    /**
     * Drops entries whose key no entry of the other table refers to through the property.
     *
     * @param  Table<mixed>  $other
     */
    public function deleteUnreferenced(Table $other, string $property): int
    {
        $live = [];
        foreach ($other->all() as $row) {
            if (is_object($row) && is_string($row->{$property} ?? null)) {
                $live[$row->{$property}] = true;
            }
        }
        $gone = 0;
        foreach (array_keys($this->all()) as $key) {
            if (! isset($live[(string) $key])) {
                $this->remove((string) $key);
                $gone++;
            }
        }

        return $gone;
    }

    public function offsetExists(mixed $offset): bool
    {
        return $this->get((string) $offset) !== null;
    }

    /**
     * Strict like an array read: a missing entry is an error (`??` and `isset` call
     * {@see self::offsetExists()} first, so they never get here for a missing key).
     *
     * @return TValue
     */
    public function offsetGet(mixed $offset): mixed
    {
        $value = $this->get((string) $offset);
        if ($value === null) {
            throw new OutOfBoundsException("No entry '{$offset}' in the table.");
        }

        return $value;
    }

    /** @param  TValue  $value */
    public function offsetSet(mixed $offset, mixed $value): void
    {
        if ($offset === null) {
            $id = is_object($value) ? (get_object_vars($value)['id'] ?? null) : null;
            $offset = is_string($id) ? $id : (string) count($this->all());
        }
        $this->put((string) $offset, $value);
    }

    public function offsetUnset(mixed $offset): void
    {
        $this->remove((string) $offset);
    }

    public function count(): int
    {
        return count($this->all());
    }

    /** @return Traversable<string, TValue> */
    public function getIterator(): Traversable
    {
        return new ArrayIterator($this->all());
    }

    /** @return array{rows: array<string, TValue>} */
    public function __serialize(): array
    {
        return ['rows' => $this->all()];
    }

    /** @param  array{rows?: array<string, TValue>}  $data */
    public function __unserialize(array $data): void
    {
        $this->rows = $data['rows'] ?? [];
        $this->index = [];
    }

    protected static function matches(mixed $row, string $property, string|int|bool $value): bool
    {
        if (! is_object($row) || ! property_exists($row, $property)) {
            return false;
        }

        return $row->{$property} === $value;
    }

    /** @return array<string, array<string, true>> */
    private function build(string $property): array
    {
        $index = [];
        foreach ($this->rows as $key => $row) {
            if (is_object($row) && is_string($row->{$property} ?? null)) {
                $index[$row->{$property}][(string) $key] = true;
            }
        }

        return $index;
    }

    private function unindex(string $key): void
    {
        $row = $this->rows[$key] ?? null;
        if ($row === null || ! is_object($row)) {
            return;
        }
        foreach ($this->index as $property => $values) {
            $value = $row->{$property} ?? null;
            if (is_string($value)) {
                unset($this->index[$property][$value][$key]);
            }
        }
    }

    private function reindex(string $key): void
    {
        $row = $this->rows[$key];
        if (! is_object($row)) {
            return;
        }
        foreach (array_keys($this->index) as $property) {
            $value = $row->{$property} ?? null;
            if (is_string($value)) {
                $this->index[$property][$value][$key] = true;
            }
        }
    }
}
