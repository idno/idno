<?php

declare(strict_types=1);

namespace Tests\Unit\Upgrade;

use Idno\Storage\Criteria;
use Idno\Storage\RecordStore;
use Idno\Upgrade\References\ReferenceFields;
use Idno\Upgrade\References\ReferenceMap;
use Idno\Upgrade\References\StoreLookups;
use PHPUnit\Framework\TestCase;
use Tests\Storage\PrivateDatabase;

/**
 * The map of public ids to record ids when the records are read through a RecordStore (the MongoDB import), on SQLite, whose column compares an address without
 * regard to capitals.
 */
final class ReferenceMapStoreTest extends TestCase
{
    private const URL = 'https://example.test/view/';

    /**
     * Makes an in-memory SQLite record store holding a user, a status and an access group.
     */
    private function store(): RecordStore
    {
        $connection = PrivateDatabase::sqliteMemory();
        $store = PrivateDatabase::recordStore($connection);
        foreach ([['aaaaaaaaaaaaaaaaaaaaaaaa', 'Idno\\Entities\\User'], ['bbbbbbbbbbbbbbbbbbbbbbbb', 'IdnoPlugins\\Status\\Status'], ['cccccccccccccccccccccccc', 'Idno\\Entities\\AccessGroup']] as [$id, $class]) {
            $store->save('entities', ['_id' => $id, 'uuid' => self::URL . $id, 'entity_subtype' => $class, 'created' => 1700000000]);
        }

        return $store;
    }

    // Catches: an owner, an audience or a follow named by an address that is not exactly a record's (the other capitals, the other slash) being taken for that record.
    public function testOnlyAnExactAddressNamesARecordAndOnlyOfTheRightKind(): void
    {
        $member = self::URL . 'aaaaaaaaaaaaaaaaaaaaaaaa';
        $map = ReferenceMap::lookUpInStore($this->store(), [$member, strtoupper($member), $member . '/', self::URL . 'bbbbbbbbbbbbbbbbbbbbbbbb', self::URL . 'cccccccccccccccccccccccc', 'cccccccccccccccccccccccc', 'nobody']);

        self::assertSame('aaaaaaaaaaaaaaaaaaaaaaaa', $map->idOf($member, ReferenceFields::USER));
        self::assertNull($map->idOf(strtoupper($member), ReferenceFields::USER), 'the capitals of another spelling');
        self::assertNull($map->idOf($member . '/', ReferenceFields::USER));
        self::assertNull($map->idOf(self::URL . 'bbbbbbbbbbbbbbbbbbbbbbbb', ReferenceFields::USER), 'a post is no member');
        self::assertSame('bbbbbbbbbbbbbbbbbbbbbbbb', $map->idOf(self::URL . 'bbbbbbbbbbbbbbbbbbbbbbbb', ReferenceFields::POST));
        self::assertNull($map->idOf(self::URL . 'cccccccccccccccccccccccc', ReferenceFields::USER), 'a group is no member');
        self::assertSame('cccccccccccccccccccccccc', $map->idOf(self::URL . 'cccccccccccccccccccccccc', ReferenceFields::USER_OR_GROUP));
        self::assertSame('cccccccccccccccccccccccc', $map->idOf('cccccccccccccccccccccccc', ReferenceFields::USER_OR_GROUP), 'an id already names its record');
        self::assertNull($map->idOf('nobody', ReferenceFields::ANY));
    }

    // Catches: the import asking the database once for every post that names the same member: a site of 200,000 posts would take hours, and its memory must not grow with it.
    public function testTheSameMemberIsLookedUpOnceAndWhatIsKeptIsBounded(): void
    {
        $counting = new class ($this->store()) implements RecordStore {
            public int $byUuid = 0;

            public int $byId = 0;

            /**
             * Keeps the store the calls are passed to.
             */
            public function __construct(private readonly RecordStore $inner)
            {
            }

            /**
             * Passes the save on.
             */
            public function save(string $collection, array $record): string|false
            {
                return $this->inner->save($collection, $record);
            }

            /**
             * Counts the lookup by id and passes it on.
             */
            public function findById(string $collection, string $id): ?array
            {
                ++$this->byId;

                return $this->inner->findById($collection, $id);
            }

            /**
             * Counts the lookup by uuid and passes it on.
             */
            public function findByUuid(string $collection, string $uuid): ?array
            {
                ++$this->byUuid;

                return $this->inner->findByUuid($collection, $uuid);
            }

            /**
             * Passes the lookup of the latest record on.
             */
            public function findLatest(string $collection): ?array
            {
                return $this->inner->findLatest($collection);
            }

            /**
             * Passes the search on.
             */
            public function find(string $collection, Criteria $criteria, int $limit, int $offset): array
            {
                return $this->inner->find($collection, $criteria, $limit, $offset);
            }

            /**
             * Passes the count on.
             */
            public function count(string $collection, Criteria $criteria): int
            {
                return $this->inner->count($collection, $criteria);
            }

            /**
             * Passes the delete on.
             */
            public function delete(string $collection, string $id): bool
            {
                return $this->inner->delete($collection, $id);
            }

            /**
             * Passes the claim on.
             */
            public function claim(string $collection, string $id): bool
            {
                return $this->inner->claim($collection, $id);
            }

            /**
             * Passes the delete of the collection on.
             */
            public function deleteAll(string $collection): bool
            {
                return $this->inner->deleteAll($collection);
            }
        };
        $lookups = new StoreLookups($counting, 4);
        $member = self::URL . 'aaaaaaaaaaaaaaaaaaaaaaaa';

        for ($post = 0; $post < 50; ++$post) {
            self::assertSame('aaaaaaaaaaaaaaaaaaaaaaaa', ReferenceMap::lookUpInStore($counting, [$member, 'nobody'], $lookups)->idOf($member, ReferenceFields::USER));
        }
        self::assertSame(2, $counting->byUuid, 'the member, and the value that names nothing, once each');

        for ($n = 0; $n < 40; ++$n) {
            ReferenceMap::lookUpInStore($counting, [self::URL . 'missing-' . $n], $lookups);
        }
        self::assertLessThanOrEqual(4, $lookups->size());
    }

    // Catches: values that are never looked up (too long to be an address) filling the memory the lookups keep.
    public function testAValueThatCannotBeAnAddressIsNotKept(): void
    {
        $lookups = new StoreLookups($this->store(), 10);

        self::assertNull($lookups->find(str_repeat('a', 300)));
        self::assertNull($lookups->find(''));
        self::assertSame(0, $lookups->size());
    }
}
