<?php

declare(strict_types=1);

namespace Idno\Upgrade\References;

use Doctrine\DBAL\Connection;
use Idno\Storage\Criteria;
use Idno\Storage\RecordStore;

/**
 * The accounts that were closed (being deleted) when a 1.x site was last used, and how they come to be in the stored set this code reads (`closed_account_ids`,
 * with the public ids beside them in `closed_accounts`): a closed account's posts are hidden from everyone but an administrator because their owner is in that
 * set, so the set must be complete before any post names its owner by id.
 *
 * Release 1.9 marks a closed account two ways, and both are read:
 *  - a record of the class `Idno\Entities\ClosedAccount` (the mark, `account_uuid` the account's public id), made before the account is closed and removed
 *    after its record is deleted. Nothing here reads these records, and nothing deletes them: they are left exactly as they were;
 *  - the member's own `account_closed` (the time it was closed), which 1.9 sets in the same step.
 * A site that stores the settings `closed_accounts` (this code does) names them too. Every claim is an account's public id (a member's own `uuid` when it is
 * the member that says so); one that names no member is left and listed, as every reference that names nothing is.
 *
 * Pure but for the two readers: one over a database (the 1.x copy) and one over a RecordStore (the MongoDB import).
 */
final class ClosedAccounts
{
    /** The class of 1.9's mark of a closed account. */
    public const MARK_CLASS = 'Idno\Entities\ClosedAccount';

    private const COLLECTION = 'entities';

    private const PAGE = 500;

    /**
     * The claims of a stored `closed_accounts` list (anything that is not text is no claim).
     *
     * @param mixed $stored The stored value of the setting; anything but a list is read as empty
     *
     * @return list<array{collection: string, record: string, field: string, value: string, id: ?string}> One claim for each non-empty text in the list, with no record id yet
     */
    public static function named(mixed $stored): array
    {
        $claims = [];
        foreach (is_array($stored) ? $stored : [] as $value) {
            if (is_string($value) && $value !== '') {
                $claims[] = ['collection' => 'config', 'record' => 'closed_accounts', 'field' => 'closed_accounts', 'value' => $value, 'id' => null];
            }
        }

        return $claims;
    }

    /**
     * The claims of the marks and of the closed members of `idno_entities`, in the order of their public ids.
     *
     * @param Connection $db The database of the 1.x copy
     *
     * @return list<array{collection: string, record: string, field: string, value: string, id: ?string}> The claims from the marks first, then those from the members
     */
    public static function fromDatabase(Connection $db): array
    {
        $claims = [];
        $marks = $db->fetchAllAssociative(
            'select `id`, `data` from `idno_entities` where `type` = ? order by `uuid`, `id`',
            [self::MARK_CLASS],
        );
        foreach ($marks as $row) {
            $claims = [...$claims, ...self::markClaims((string) $row['id'], json_decode((string) $row['data'], true))];
        }
        // (a member record whose stored JSON is invalid is skipped here, not an error of the whole step: json_extract() fails on it on MySQL)
        $members = $db->fetchAllAssociative(
            'select `id`, `uuid`, `data` from `idno_entities` where `type` in (' . implode(', ', array_fill(0, count(ReferenceFields::USER_TYPES), '?')) . ') and (case when json_valid(`data`) then json_extract(`data`, \'$.account_closed\') end) is not null order by `uuid`, `id`',
            ReferenceFields::USER_TYPES,
        );
        foreach ($members as $row) {
            $claims = [...$claims, ...self::memberClaims((string) $row['id'], (string) $row['uuid'], json_decode((string) $row['data'], true))];
        }

        return $claims;
    }

    /**
     * The same, from a RecordStore (the MongoDB import's database).
     *
     * @param RecordStore $store The store to read the marks and members from
     *
     * @return list<array{collection: string, record: string, field: string, value: string, id: ?string}> The claims from the marks first, then those from the members
     */
    public static function fromStore(RecordStore $store): array
    {
        $claims = [];
        foreach (self::records($store, self::MARK_CLASS) as $record) {
            $claims = [...$claims, ...self::markClaims(self::idOf($record), $record)];
        }
        foreach (self::records($store, 'Idno\Entities\User') as $record) {
            $claims = [...$claims, ...self::memberClaims(self::idOf($record), is_string($record['uuid'] ?? null) ? $record['uuid'] : '', $record)];
        }

        return $claims;
    }

    /**
     * Adds what the claims name to the stored set: the public id to `closed_accounts` and the record id to `closed_account_ids` (both only when not there; nothing
     * is removed). A claim whose account is no member is returned, for the list of references left as they were.
     *
     * @param list<string>                                                                                                          $accounts the stored `closed_accounts`
     * @param list<string>                                                                                                          $ids      the stored `closed_account_ids`
     * @param list<array{collection: string, record: string, field: string, value: string, id: ?string}>                            $claims   The claims to add, from named(), fromDatabase() or fromStore()
     * @param \Closure(string): ?string                                                                                             $idOf     the record id of the member a public id names, or null
     *
     * @return array{accounts: list<string>, ids: list<string>, unresolved: list<array{collection: string, record: string, field: string, value: string, id: ?string}>} The two sets with the claims added, and the claims that name no member
     */
    public static function merge(array $accounts, array $ids, array $claims, \Closure $idOf): array
    {
        $unresolved = [];
        foreach ($claims as $claim) {
            $id = $claim['id'] ?? $idOf($claim['value']);
            if ($id === null || $id === '') {
                $unresolved[] = $claim;
                continue;
            }
            if (!in_array($claim['value'], $accounts, true)) {
                $accounts[] = $claim['value'];
            }
            if (!in_array($id, $ids, true)) {
                $ids[] = $id;
            }
        }

        return ['accounts' => $accounts, 'ids' => $ids, 'unresolved' => $unresolved];
    }

    /**
     * The claim of a `ClosedAccount` mark: the public id of the account it names.
     *
     * @param string $recordId The record id of the mark
     * @param mixed  $document The mark's stored document; anything but an array gives no claim
     *
     * @return list<array{collection: string, record: string, field: string, value: string, id: ?string}> One claim, or none when the mark names no account
     */
    private static function markClaims(string $recordId, mixed $document): array
    {
        $value = is_array($document) ? ($document['account_uuid'] ?? null) : null;

        return is_string($value) && $value !== '' ? [['collection' => self::COLLECTION, 'record' => $recordId, 'field' => 'account_uuid', 'value' => $value, 'id' => null]] : [];
    }

    /**
     * The claim of a member whose own `account_closed` is set: the member's public id, with the member's record id already known.
     *
     * @param string $recordId The record id of the member
     * @param string $uuid     The member's public id
     * @param mixed  $document The member's stored document; anything but an array gives no claim
     *
     * @return list<array{collection: string, record: string, field: string, value: string, id: ?string}> One claim, or none when the member is not closed or has no id
     */
    private static function memberClaims(string $recordId, string $uuid, mixed $document): array
    {
        if ($recordId === '' || $uuid === '' || !is_array($document) || empty($document['account_closed'])) {
            return [];
        }

        return [['collection' => self::COLLECTION, 'record' => $recordId, 'field' => 'account_closed', 'value' => $uuid, 'id' => $recordId]];
    }

    /**
     * Reads every record of a class from the store, a page at a time.
     *
     * @param RecordStore $store The store to read
     * @param string      $class The entity class, as stored in `entity_subtype`
     *
     * @return \Generator<int, array<string, mixed>> The records, one at a time
     */
    private static function records(RecordStore $store, string $class): \Generator
    {
        $criteria = Criteria::fromLegacyArray(['entity_subtype' => $class]);
        for ($offset = 0;; $offset += self::PAGE) {
            $page = $store->find(self::COLLECTION, $criteria, self::PAGE, $offset);
            yield from $page;
            if (count($page) < self::PAGE) {
                break;
            }
        }
    }

    /**
     * The record's `_id` as text, or '' when it has none.
     *
     * @param array<string, mixed> $record A stored record
     */
    private static function idOf(array $record): string
    {
        return is_scalar($record['_id'] ?? null) ? (string) $record['_id'] : '';
    }
}
