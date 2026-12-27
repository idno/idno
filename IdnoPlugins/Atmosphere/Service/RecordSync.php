<?php

declare(strict_types=1);

namespace IdnoPlugins\Atmosphere\Service;

use Idno\Common\Entity;
use IdnoPlugins\Atmosphere\ATProtoClient;
use IdnoPlugins\Atmosphere\Record\PostRecord;
use IdnoPlugins\Atmosphere\Record\Tid;

/**
 * Writes a post to the member's PDS as a record of whatever lexicon its content type names (the kind "record" of `PostSource`), and removes it again.
 * This is how a plugin writes its own kind of record, in its own lexicon or a shared one: an event and an RSVP (`community.lexicon.calendar.*`), a
 * bookmark (`community.lexicon.bookmarks.bookmark`) and a check-in (`co.idno.feed.checkin`) are written this way.
 *
 * The content type gives the collection and the fields, all of them (a lexicon may refuse a field it does not name). This class adds `$type`; turns each of `refs` into
 * a strong reference (the record of the post of this site an address names, or the reference given); uploads each of `blobs` (a picture the post
 * itself holds); and writes the record under a key made from the post, against the version this site wrote last (`RecordWriter`). A reference that
 * cannot be made yet (the post it names has no record) means nothing is written this time; `EntitySync` writes that post first where it may
 * (`unwrittenTargets()`).
 *
 * What is remembered on the entity: atmosphere_record_uri, _cid, _hash and _gone, as `FeedSync` does. The entity is not saved here.
 */
final class RecordSync
{
    /** Part of every fingerprint: raise it when the same source is written as a different record */
    public const VERSION = 1;

    /** The fields this class keeps on an entity */
    public const FIELDS = [
        'atmosphere_record_uri',
        'atmosphere_record_cid',
        'atmosphere_record_hash',
        'atmosphere_record_gone',
    ];

    /**
     * Keeps the source that works out what a post is written as and the service that writes posts.
     */
    public function __construct(private readonly PostSource $source, private readonly PostSync $posts)
    {
    }

    /**
     * Whether the entity holds the address of a record written for it.
     *
     * @return bool Whether a record has been written for this entity
     */
    public static function hasRecord(mixed $entity): bool
    {
        return $entity instanceof Entity
            && is_string($entity->atmosphere_record_uri)
            && preg_match(PostRecord::AT_URI_PATTERN, $entity->atmosphere_record_uri) === 1;
    }

    /**
     * Whether the entity's content type says it is written as a record of a lexicon it names.
     */
    public function handles(mixed $entity): bool
    {
        return $this->source->sourceKind($entity) === 'record';
    }

    /**
     * Write the record of an entity: create it, or replace it when the post has changed.
     *
     * @param Entity        $entity      A public, published post whose content type names its own collection
     * @param \Closure|null $stillWanted Asked before anything is written after a slow step: false when the post is no longer to be on the PDS
     *
     * @return string PostSync::CREATED, UPDATED or GONE (the entity was changed), UNCHANGED or SKIPPED
     */
    public function sync(ATProtoClient $client, Entity $entity, PendingRemovals $removals, ?\Closure $stillWanted = null): string
    {
        $source = $this->source->source($entity);
        $did = $client->getDid();
        if ($source === null || $source['kind'] !== 'record' || $did === '') {
            return PostSync::SKIPPED;
        }
        $collection = $source['collection'];

        // A record in another collection (the type writes a different one now) is not this one
        $rkey = $this->storedKey($client, $entity, $collection);
        $moved = $rkey === null && self::hasRecord($entity) && $this->remove($client, $entity, $removals);
        if ($rkey === null && !empty($entity->atmosphere_record_gone)) {
            return $moved ? PostSync::GONE : PostSync::SKIPPED;
        }

        $record = ['$type' => $collection] + $source['record'];
        foreach ($source['refs'] as $field => $ref) {
            $ref = $this->strongRef($ref, $entity);
            if ($ref === null) {
                // What it answers has no record yet: there is nothing to point at
                return $moved ? PostSync::GONE : PostSync::SKIPPED;
            }
            $record[$field] = $ref;
        }

        $fingerprint = hash('sha256', (string) json_encode([self::VERSION, $did, $record, $source['blobs']], JSON_INVALID_UTF8_SUBSTITUTE));
        if ($rkey !== null && $entity->atmosphere_record_hash === $fingerprint) {
            return PostSync::UNCHANGED;
        }
        if ($stillWanted !== null && !$stillWanted()) {
            return $moved ? PostSync::GONE : PostSync::SKIPPED;
        }

        // Only a picture the post itself holds is read; one that cannot be read or that the PDS does not take is left out
        $own = array_flip($entity->getAttachedFileIDs());
        foreach ($source['blobs'] as $field => $id) {
            unset($record[$field]);
            $image = isset($own[$id]) ? $this->posts->storedImage($id) : null;
            try {
                $blob = $image !== null ? $client->uploadBlob($image['bytes'], $image['type'], PostRecord::MAX_IMAGE) : null;
            } catch (\Exception) {
                $blob = null;
            }
            if (PostRecord::isImageBlob($blob, PostRecord::MAX_IMAGE)) {
                $record[$field] = $blob;
            }
        }
        if ($source['blobs'] !== [] && $stillWanted !== null && !$stillWanted()) {
            return $moved ? PostSync::GONE : PostSync::SKIPPED;
        }

        $created = $rkey === null;
        $known = !$created && is_string($entity->atmosphere_record_cid) ? $entity->atmosphere_record_cid : null;
        $rkey ??= Tid::forEntity((int) $entity->created, (string) $entity->getID());

        $cid = RecordWriter::put($client, $collection, $rkey, $record, $known);
        if ($cid === null) {
            // The member deleted the record on their PDS: it is not put back
            $this->forget($entity);
            $entity->atmosphere_record_gone = true;

            return PostSync::GONE;
        }

        $entity->atmosphere_record_uri = 'at://' . $did . '/' . $collection . '/' . $rkey;
        $entity->atmosphere_record_cid = $cid;
        $entity->atmosphere_record_hash = $fingerprint;

        return $created ? PostSync::CREATED : PostSync::UPDATED;
    }

    /**
     * The posts of this site that an entity's record would point at and that have no record yet: until they have one the entity's record cannot be
     * written. (A reference given whole, or an address that names no post here, is not one of them.)
     *
     * @return list<Entity> The target posts that have no record yet; empty when the entity is not written as a record or all its targets have one
     */
    public function unwrittenTargets(Entity $entity): array
    {
        $source = $this->source->source($entity);
        if ($source === null || $source['kind'] !== 'record') {
            return [];
        }
        $targets = [];
        foreach ($source['refs'] as $ref) {
            if (PostRecord::isStrongRef($ref) || $this->strongRef($ref, $entity) !== null) {
                continue;
            }
            $target = is_string($ref) ? Entity::getByURL($ref, false) : null;
            if ($target instanceof Entity && (string) $target->getID() !== (string) $entity->getID()) {
                $targets[] = $target;
            }
        }

        return $targets;
    }

    /**
     * Delete the record of an entity from the PDS and forget it.
     *
     * @return bool Whether the entity was changed (it had a record)
     */
    public function remove(ATProtoClient $client, Entity $entity, PendingRemovals $removals): bool
    {
        if (!self::hasRecord($entity)) {
            return false;
        }
        $prefix = 'at://' . $client->getDid() . '/';
        $uri = $entity->atmosphere_record_uri;
        if (str_starts_with($uri, $prefix)) {
            [$collection, $rkey] = explode('/', substr($uri, strlen($prefix)), 2) + [1 => ''];
            if (PostSource::isOpenCollection($collection) && Tid::isValid($rkey)) {
                $removals->delete($client, $collection, $rkey);
            }
        }
        $this->forget($entity);

        return true;
    }

    /**
     * The strong reference a field is written as: the one given, or the record of the post of this site that an address names (as a visitor may
     * read it: a post that is not public has no record).
     *
     * @return array{uri: string, cid: string}|null null when there is no record to point at
     */
    private function strongRef(mixed $ref, Entity $entity): ?array
    {
        if (PostRecord::isStrongRef($ref)) {
            return ['uri' => $ref['uri'], 'cid' => $ref['cid']];
        }
        // (read now, not as it was remembered: its record may have been written a moment ago)
        $target = is_string($ref) ? Entity::getByURL($ref, false) : null;
        if (!$target instanceof Entity || (string) $target->getID() === (string) $entity->getID()) {
            return null;
        }
        foreach (['atmosphere_record', 'standardsitesync_record'] as $prefix) {
            $found = ['uri' => $target->{$prefix . '_uri'}, 'cid' => $target->{$prefix . '_cid'}];
            if (PostRecord::isStrongRef($found)) {
                return $found;
            }
        }

        return null;
    }

    /**
     * The key of the record written for an entity, if it is in this collection of the repository of the account that is connected now.
     */
    private function storedKey(ATProtoClient $client, Entity $entity, string $collection): ?string
    {
        $prefix = 'at://' . $client->getDid() . '/' . $collection . '/';
        $uri = $entity->atmosphere_record_uri;
        if (!is_string($uri) || !str_starts_with($uri, $prefix)) {
            return null;
        }
        $rkey = substr($uri, strlen($prefix));

        return Tid::isValid($rkey) ? $rkey : null;
    }

    /**
     * Clears the fields that tie the entity to its record.
     */
    private function forget(Entity $entity): void
    {
        foreach (self::FIELDS as $field) {
            $entity->$field = null;
        }
    }
}
