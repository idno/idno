<?php

declare(strict_types=1);

namespace IdnoPlugins\Atmosphere\Service;

use Idno\Common\Entity;
use IdnoPlugins\Atmosphere\ATProtoClient;
use IdnoPlugins\Atmosphere\Record\FeedRecord;
use IdnoPlugins\Atmosphere\Record\PostRecord;
use IdnoPlugins\Atmosphere\Record\Tid;

/**
 * Writes a status update, a video, an audio post or a photo to the member's PDS as a record of Idno's own lexicons (see `FeedRecord`), and removes it again.
 *
 * What is remembered on the entity: standardsitesync_record_uri, _cid, _hash and _gone, as `PostSync` does for a Bluesky post. The key of the record
 * comes from the entity (`Tid::forEntity`), so writing a post twice writes one record. The entity is not saved here: the caller saves it when the answer
 * says it changed.
 */
final class FeedSync
{
    /** Part of every fingerprint: raise it when FeedRecord builds a different record from the same post */
    public const VERSION = 1;

    /** The fields this class keeps on an entity */
    public const FIELDS = [
        'standardsitesync_record_uri',
        'standardsitesync_record_cid',
        'standardsitesync_record_hash',
        'standardsitesync_record_gone',
    ];

    /**
     * Keeps the source that works out what a post is written as.
     */
    public function __construct(private readonly PostSource $source)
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
            && is_string($entity->standardsitesync_record_uri)
            && preg_match(PostRecord::AT_URI_PATTERN, $entity->standardsitesync_record_uri) === 1;
    }

    /**
     * Write the record of an entity: create it, or replace it when the post has changed.
     *
     * @param Entity $entity A public, published status update, video, audio or photo post
     * @param PendingRemovals $removals Takes away the record the post had in another collection; the caller has begun it and settles it
     * @param \Closure|null $stillWanted Asked before anything is written after a slow step: false when the post is no longer to be on the PDS
     *
     * @return string PostSync::CREATED, UPDATED or GONE (the entity was changed), UNCHANGED or SKIPPED
     */
    public function sync(ATProtoClient $client, Entity $entity, PendingRemovals $removals, ?\Closure $stillWanted = null): string
    {
        $source = $this->source->fromEntity($entity);
        $did = $client->getDid();
        $collection = $source !== null ? FeedRecord::collection($source) : null;
        if ($source === null || $collection === null || $did === '') {
            return PostSync::SKIPPED;
        }

        // A record in another collection (the post was audio and is now a video, say) is not this one
        $rkey = $this->storedKey($client, $entity, $collection);
        if ($rkey === null && self::hasRecord($entity)) {
            $this->remove($client, $entity, $removals);
        }
        if ($rkey === null && !empty($entity->standardsitesync_record_gone)) {
            return PostSync::SKIPPED;
        }

        $post = ['uri' => $entity->standardsitesync_post_uri, 'cid' => $entity->standardsitesync_post_cid];
        if (PostRecord::isStrongRef($post)) {
            $source['post'] = $post;
        }
        // When the post was last saved is not a change to it
        $fingerprint = hash('sha256', (string) json_encode([self::VERSION, $did, $source], JSON_INVALID_UTF8_SUBSTITUTE));
        if ($rkey !== null && $entity->standardsitesync_record_hash === $fingerprint) {
            return PostSync::UNCHANGED;
        }
        $source['updated'] = (int) $entity->updated;

        $created = $rkey === null;
        $known = !$created && is_string($entity->standardsitesync_record_cid) ? $entity->standardsitesync_record_cid : null;
        $rkey ??= Tid::forEntity((int) $entity->created, (string) $entity->getID());

        if ($stillWanted !== null && !$stillWanted()) {
            return PostSync::SKIPPED;
        }

        $cid = RecordWriter::put($client, $collection, $rkey, (array) FeedRecord::build($source), $known);
        if ($cid === null) {
            // The member deleted the record on their PDS: it is not put back
            $this->forget($entity);
            $entity->standardsitesync_record_gone = true;

            return PostSync::GONE;
        }

        $entity->standardsitesync_record_uri = 'at://' . $did . '/' . $collection . '/' . $rkey;
        $entity->standardsitesync_record_cid = $cid;
        $entity->standardsitesync_record_hash = $fingerprint;

        return $created ? PostSync::CREATED : PostSync::UPDATED;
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
        $uri = $entity->standardsitesync_record_uri;
        if (str_starts_with($uri, $prefix)) {
            [$collection, $rkey] = explode('/', substr($uri, strlen($prefix)), 2) + [1 => ''];
            if (in_array($collection, [FeedRecord::STATUS, FeedRecord::VIDEO, FeedRecord::AUDIO, FeedRecord::PHOTO], true) && Tid::isValid($rkey)) {
                $removals->delete($client, $collection, $rkey);
            }
        }
        $this->forget($entity);

        return true;
    }

    /**
     * The key of the record written for an entity, if it is in this collection of the repository of the account that is connected now.
     */
    private function storedKey(ATProtoClient $client, Entity $entity, string $collection): ?string
    {
        $prefix = 'at://' . $client->getDid() . '/' . $collection . '/';
        $uri = $entity->standardsitesync_record_uri;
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
