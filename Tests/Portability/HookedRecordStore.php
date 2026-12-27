<?php

declare(strict_types=1);

namespace Tests\Portability;

use Idno\Storage\Criteria;
use Idno\Storage\RecordStore;

/**
 * A RecordStore that forwards to another and tells a callback after each find() of a collection, so that a test
 * can change the data between two pages of an export.
 */
final class HookedRecordStore implements RecordStore
{
    public int $finds = 0;

    /**
     * Wraps a store and hooks the finds of one collection.
     *
     * @param \Closure(int, list<array<string, mixed>>): void $afterFind Called after each find of the collection, with how many finds there have been and the records found.
     */
    public function __construct(private readonly RecordStore $inner, private readonly string $collection, private readonly \Closure $afterFind)
    {
    }

    /** Forwards to the wrapped store. */
    public function save(string $collection, array $record): string|false
    {
        return $this->inner->save($collection, $record);
    }

    /** Forwards to the wrapped store. */
    public function findById(string $collection, string $id): ?array
    {
        return $this->inner->findById($collection, $id);
    }

    /** Forwards to the wrapped store. */
    public function findByUuid(string $collection, string $uuid): ?array
    {
        return $this->inner->findByUuid($collection, $uuid);
    }

    /** Forwards to the wrapped store. */
    public function findLatest(string $collection): ?array
    {
        return $this->inner->findLatest($collection);
    }

    /** Forwards to the wrapped store, then, for the hooked collection, counts the find and tells the callback what it found. */
    public function find(string $collection, Criteria $criteria, int $limit, int $offset): array
    {
        $found = $this->inner->find($collection, $criteria, $limit, $offset);
        if ($collection === $this->collection) {
            $this->finds++;
            ($this->afterFind)($this->finds, array_values($found));
        }

        return $found;
    }

    /** Forwards to the wrapped store. */
    public function count(string $collection, Criteria $criteria): int
    {
        return $this->inner->count($collection, $criteria);
    }

    /** Forwards to the wrapped store. */
    public function delete(string $collection, string $id): bool
    {
        return $this->inner->delete($collection, $id);
    }

    /** Forwards to the wrapped store. */
    public function claim(string $collection, string $id): bool
    {
        return $this->inner->claim($collection, $id);
    }

    /** Forwards to the wrapped store. */
    public function deleteAll(string $collection): bool
    {
        return $this->inner->deleteAll($collection);
    }
}
