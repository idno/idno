<?php

declare(strict_types=1);

namespace Idno\Upgrade\References;

use Doctrine\DBAL\Connection;
use Idno\Identity\SiteAddresses;
use Idno\Storage\RecordStore;

/**
 * The record a stored reference names: public id (`uuid`) to record id (`_id`), for a batch of values, answered by the database that holds the records.
 *
 * The database does the matching (`idno_entities.uuid` is compared as the table compares it, so a lookup never disagrees with a unique key), and PHP then
 * accepts a match only when it is exact: the stored `uuid` has the same bytes as the value. The table's collation ignores capitals and accents and pads with
 * spaces, so a value that differs from a record's public id in its case, its scheme or a trailing space is answered by that record from the database: it is not
 * the record the reference names, and is left as it is and listed. A value that is already a record id (exact bytes) names that record. A value that matches
 * no record, or does not match exactly, is not in the map.
 *
 * Built by lookUp() for a batch (a bounded number of values, a statement for each hundred), or by of() for a test. A plain helper of the upgrade, not a service.
 */
final class ReferenceMap
{
    /** The values looked up in one statement. */
    private const CHUNK = 100;

    /** The longest value a public id or record id column holds. */
    private const MAX_LENGTH = 255;

    /**
     * Holds the answers found.
     *
     * @param array<string, array{id: string, type: string}> $found by the exact value
     * @param MemberDirectory|null $members the members by handle, for memberIdForProfileUrl(); null when profile addresses are not resolved
     */
    private function __construct(private readonly array $found, private readonly ?MemberDirectory $members = null)
    {
    }

    /**
     * A map of known answers, for a test: value => ['id' => record id, 'type' => `type` column of the record].
     *
     * @param array<string, array{id: string, type: string}> $found the answers, by the exact value that names each record
     */
    public static function of(array $found, ?MemberDirectory $members = null): self
    {
        return new self($found, $members);
    }

    /**
     * Looks the values up in `idno_entities`.
     *
     * @param list<string> $values the references to look up; a value that is too long, not UTF-8 or an access word is skipped
     * @param ?MemberDirectory $members the members by handle, for memberIdForProfileUrl()
     */
    public static function lookUp(Connection $db, array $values, ?MemberDirectory $members = null): self
    {
        $wanted = [];
        foreach ($values as $value) {
            if (is_string($value) && $value !== '' && strlen($value) <= self::MAX_LENGTH && mb_check_encoding($value, 'UTF-8') && !in_array($value, ReferenceFields::ACCESS_WORDS, true)) {
                $wanted[$value] = true;
            }
        }
        $found = [];
        foreach (array_chunk(array_keys($wanted), self::CHUNK) as $chunk) {
            $chunk = array_map('strval', $chunk);
            $rows = $db->fetchAllAssociative(
                'select `ref`.`value` as `value`, `e`.`id` as `id`, `e`.`uuid` as `uuid`, `e`.`type` as `type` from ('
                . implode(' union all ', array_fill(0, count($chunk), 'select convert(? using utf8mb4) collate utf8mb4_unicode_520_ci as `value`'))
                . ') `ref` join `idno_entities` `e` on `e`.`uuid` = `ref`.`value`',
                $chunk,
            );
            $byValue = [];
            foreach ($rows as $row) {
                // Exact bytes only: the collation also answers the record whose address differs in case or accents
                if ((string) $row['uuid'] === (string) $row['value']) {
                    $byValue[(string) $row['value']][] = ['id' => (string) $row['id'], 'type' => (string) $row['type']];
                }
            }
            foreach ($byValue as $value => $matches) {
                if (count($matches) === 1) {
                    $found[(string) $value] = $matches[0];
                }
            }
            $rest = array_values(array_filter($chunk, static fn (string $value): bool => !isset($found[$value])));
            if ($rest === []) {
                continue;
            }
            $ids = $db->fetchAllAssociative('select `id`, `type` from `idno_entities` where `id` in (' . implode(', ', array_fill(0, count($rest), '?')) . ')', $rest);
            foreach ($ids as $row) {
                $id = (string) $row['id'];
                // Exact bytes only, and a value that is the public id of one record is never taken for the id of another
                if (in_array($id, $rest, true) && !isset($found[$id])) {
                    $found[$id] = ['id' => $id, 'type' => (string) $row['type']];
                }
            }
        }

        return new self($found, $members);
    }

    /**
     * Looks the values up through a RecordStore (`findByUuid()`, then `findById()`), for a database the upgrade's own SQL does not speak (the MongoDB import,
     * which runs on SQLite too). The same rule as lookUp(): only an exact match, of the right kind, names a record. Pass the run's StoreLookups so that a value
     * asked before is not asked again; without one, each value is asked for in this call only.
     *
     * @param list<string> $values the references to look up
     * @param ?MemberDirectory $members the members by handle, for memberIdForProfileUrl()
     */
    public static function lookUpInStore(RecordStore $store, array $values, ?StoreLookups $lookups = null, ?MemberDirectory $members = null): self
    {
        $lookups ??= new StoreLookups($store);
        $found = [];
        foreach ($values as $value) {
            if (is_string($value) && !isset($found[$value]) && ($answer = $lookups->find($value)) !== null) {
                $found[$value] = $answer;
            }
        }

        return new self($found, $members);
    }

    /**
     * The member whose profile address this is: `/profile/<handle>` under one of the site's addresses, in either scheme, exactly (the handle is the whole of the
     * rest of the address: no capital, query or slash is dropped). Null when the address is no profile address of the site, or its handle names no member, two
     * (capitals folded), or a closed account. Nothing is guessed.
     */
    public function memberIdForProfileUrl(string $url, SiteAddresses $addresses): ?string
    {
        if ($this->members === null) {
            return null;
        }
        foreach ($addresses->all() as $address) {
            foreach (['http://', 'https://'] as $scheme) {
                $prefix = $scheme . preg_replace('#^https?://#i', '', $address) . 'profile/';
                if (str_starts_with($url, $prefix)) {
                    $handle = substr($url, strlen($prefix));
                    if ($handle !== '' && strpbrk($handle, '/?#') === false) {
                        return $this->members->idOfHandle($handle);
                    }
                }
            }
        }

        return null;
    }

    /**
     * The member whose public id the sha1 is of: 1.9's moderation told the reporters of a case it had mailed apart by it. Null when it is no member's.
     */
    public function memberIdForPublicIdHash(string $hash): ?string
    {
        return $this->members?->idOfPublicIdHash($hash);
    }

    /**
     * When the member's account was made (a unix time), 0 when it is not known.
     */
    public function memberCreated(string $id): int
    {
        return $this->members?->createdOf($id) ?? 0;
    }

    /**
     * The record id the value names, when it names a record of the kind (ReferenceFields::USER, USER_OR_GROUP, POST or ANY); null when it names none.
     */
    public function idOf(string $value, string $kind = ReferenceFields::ANY): ?string
    {
        $hit = $this->found[$value] ?? null;
        if ($hit === null) {
            return null;
        }
        $user = in_array($hit['type'], ReferenceFields::USER_TYPES, true);
        $group = in_array($hit['type'], ReferenceFields::GROUP_TYPES, true);
        $fits = match ($kind) {
            ReferenceFields::USER => $user,
            ReferenceFields::USER_OR_GROUP => $user || $group,
            ReferenceFields::POST => !$user && !$group,
            default => true,
        };

        return $fits ? $hit['id'] : null;
    }
}
