<?php

declare(strict_types=1);

namespace Tests\Unit\Storage;

use Idno\Storage\Criteria;
use Idno\Storage\RecordStore;

/**
 * A RecordStore that remembers the criteria and collection of the last count() or find().
 */
final class RecordingStore implements RecordStore
{
    public ?Criteria $lastCriteria = null;

    public ?string $lastCollection = null;

    /** Wrap the store whose calls are passed on. */
    public function __construct(private readonly RecordStore $inner)
    {
    }

    /** Save the record in the store behind this one. */
    public function save(string $collection, array $record): string|false
    {
        return $this->inner->save($collection, $record);
    }

    /** The record with the id in the store behind this one. */
    public function findById(string $collection, string $id): ?array
    {
        return $this->inner->findById($collection, $id);
    }

    /** The record with the uuid in the store behind this one. */
    public function findByUuid(string $collection, string $uuid): ?array
    {
        return $this->inner->findByUuid($collection, $uuid);
    }

    /** The newest record of the collection in the store behind this one. */
    public function findLatest(string $collection): ?array
    {
        return $this->inner->findLatest($collection);
    }

    /** Find in the store behind this one, remembering the collection and the criteria. */
    public function find(string $collection, Criteria $criteria, int $limit, int $offset): array
    {
        $this->lastCollection = $collection;
        $this->lastCriteria = $criteria;

        return $this->inner->find($collection, $criteria, $limit, $offset);
    }

    /** Count in the store behind this one, remembering the collection and the criteria. */
    public function count(string $collection, Criteria $criteria): int
    {
        $this->lastCollection = $collection;
        $this->lastCriteria = $criteria;

        return $this->inner->count($collection, $criteria);
    }

    /** Delete the record in the store behind this one. */
    public function delete(string $collection, string $id): bool
    {
        return $this->inner->delete($collection, $id);
    }

    /** Claim the record in the store behind this one. */
    public function claim(string $collection, string $id): bool
    {
        return $this->inner->claim($collection, $id);
    }

    /** Delete every record of the collection in the store behind this one. */
    public function deleteAll(string $collection): bool
    {
        return $this->inner->deleteAll($collection);
    }
}
