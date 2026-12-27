<?php

declare(strict_types=1);

namespace Idno\Identity;

use Idno\Storage\RecordStore;

/**
 * The public id of a record: the value the site published for it when it was made, and keeps publishing, whatever address the site is served at now (an
 * ActivityPub object id, a feed guid, the `uuid` of a JSON page). It is stored with the record, in its `uuid`.
 *
 * Not a service: built with the record store.
 */
final class PublicIds
{
    /** The collections whose records have a public id. */
    public const COLLECTIONS = ['entities', 'reader', 'site'];

    /** The longest public id looked up (the column holds 255 characters; an address is at most 2048 bytes anywhere). */
    private const LONGEST = 2048;

    /**
     * The record store is only read from, never written.
     */
    public function __construct(private readonly RecordStore $store)
    {
    }

    /**
     * The id a new record is given: the site's address (with its trailing slash), `view/`, and the record's `_id`. The record stores fill it in when a record is
     * saved without one (`RecordDefaults`), by this rule.
     */
    public static function mint(string $siteUrl, string $id): string
    {
        return $siteUrl . 'view/' . $id;
    }

    /**
     * The record whose stored public id is exactly this value. No access is checked: it is the store's answer. A caller that can use one collection only names it, so no other is asked.
     *
     * @param list<string> $collections the collections to look in
     */
    public function find(string $publicId, array $collections = self::COLLECTIONS): ?RecordRef
    {
        if ($publicId === '' || strlen($publicId) > self::LONGEST) {
            return null;
        }
        foreach ($collections as $collection) {
            $record = $this->store->findByUuid($collection, $publicId);
            // (the database compares ignoring letter case and trailing spaces; a published id is the stored value, byte for byte)
            if ($record === null || ($record['uuid'] ?? null) !== $publicId || !is_string($record['_id'] ?? null)) {
                continue;
            }

            return new RecordRef($collection, $record['_id'], is_string($record['entity_subtype'] ?? null) ? $record['entity_subtype'] : '');
        }

        return null;
    }
}
