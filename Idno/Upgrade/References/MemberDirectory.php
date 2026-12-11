<?php

declare(strict_types=1);

namespace Idno\Upgrade\References;

use Doctrine\DBAL\Connection;
use Idno\Storage\Criteria;
use Idno\Storage\RecordStore;

/**
 * The members of the site by handle, for the one reference that names a member by a profile address and not by a public id: the author of a comment this site made
 * (`/profile/<handle>`). Only local members are here (a remote member has no handle of the site's), each with the record id, the handle as stored and the time the
 * account was made.
 *
 * A handle names a member only when exactly one local member has it (capitals folded: two accounts whose handles differ only in case are two accounts a profile
 * address cannot tell apart), and that member's account is not closed. Nothing is guessed: a handle that names none, two, or a closed account names nobody.
 *
 * Built once for a run (fromDatabase() for the 1.x copy, fromStore() for the MongoDB import, of() for a test): the members of a site are few, and none changes
 * while the references are converted.
 */
final class MemberDirectory
{
    /** The records a member's type column and class hold. */
    private const LOCAL_TYPES = ['user', 'Idno\Entities\User'];

    private const COLLECTION = 'entities';

    private const PAGE = 500;

    /** @var array<string, list<array{id: string, handle: string, created: int}>> by the handle in lower case */
    private readonly array $byHandle;

    /** @var array<string, int> */
    private readonly array $createdOf;

    /**
     * @param list<array{id: string, handle: string, created?: int}> $members
     * @param list<string>                                            $closed  the record ids of the accounts that are closed
     */
    private function __construct(array $members, private readonly array $closed)
    {
        $byHandle = [];
        $created = [];
        foreach ($members as $member) {
            if ($member['handle'] === '') {
                continue;
            }
            $member['created'] = (int) ($member['created'] ?? 0);
            $byHandle[mb_strtolower($member['handle'])][] = $member;
            $created[$member['id']] = $member['created'];
        }
        $this->byHandle = $byHandle;
        $this->createdOf = $created;
    }

    /**
     * @param list<array{id: string, handle: string, created?: int}> $members
     * @param list<string>                                            $closed
     */
    public static function of(array $members, array $closed = []): self
    {
        return new self($members, $closed);
    }

    /**
     * The members of `idno_entities`.
     *
     * @param list<string> $closed
     */
    public static function fromDatabase(Connection $db, array $closed): self
    {
        $rows = $db->fetchAllAssociative(
            'select `id`, json_unquote(json_extract(`data`, \'$.handle\')) as `handle`, json_unquote(json_extract(`data`, \'$.created\')) as `created` from `idno_entities` where `type` in ('
            . implode(', ', array_fill(0, count(self::LOCAL_TYPES), '?')) . ')',
            self::LOCAL_TYPES,
        );
        $members = [];
        foreach ($rows as $row) {
            if (is_string($row['handle'] ?? null)) {
                $members[] = ['id' => (string) $row['id'], 'handle' => $row['handle'], 'created' => (int) ($row['created'] ?? 0)];
            }
        }

        return new self($members, $closed);
    }

    /**
     * The members of a RecordStore (the MongoDB import's database, which may be SQLite).
     *
     * @param list<string> $closed
     */
    public static function fromStore(RecordStore $store, array $closed): self
    {
        $members = [];
        $criteria = Criteria::fromLegacyArray(['entity_subtype' => 'Idno\Entities\User']);
        for ($offset = 0;; $offset += self::PAGE) {
            $page = $store->find(self::COLLECTION, $criteria, self::PAGE, $offset);
            foreach ($page as $record) {
                if (is_string($record['handle'] ?? null) && is_scalar($record['_id'] ?? null)) {
                    $members[] = ['id' => (string) $record['_id'], 'handle' => $record['handle'], 'created' => (int) ($record['created'] ?? 0)];
                }
            }
            if (count($page) < self::PAGE) {
                break;
            }
        }

        return new self($members, $closed);
    }

    /**
     * The member who has this handle (as written, capital for capital), when no other member has it in any case and the account is not closed.
     */
    public function idOfHandle(string $handle): ?string
    {
        $candidates = $this->byHandle[mb_strtolower($handle)] ?? [];
        if (count($candidates) !== 1 || $candidates[0]['handle'] !== $handle || in_array($candidates[0]['id'], $this->closed, true)) {
            return null;
        }

        return $candidates[0]['id'];
    }

    /**
     * When the member's account was made (a unix time), or 0 when it is not known.
     */
    public function createdOf(string $id): int
    {
        return $this->createdOf[$id] ?? 0;
    }
}
