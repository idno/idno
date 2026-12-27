<?php

declare(strict_types=1);

namespace IdnoPlugins\Atmosphere\Service;

use Idno\Common\Entity;
use Idno\Core\Config;
use Idno\Core\Language;
use Idno\Entities\User;
use IdnoPlugins\Atmosphere\ATProtoClient;
use IdnoPlugins\Atmosphere\Record\EpisodeRecord;
use IdnoPlugins\Atmosphere\Record\PostRecord;
use IdnoPlugins\Atmosphere\Record\Tid;

/**
 * Writes an audio post to the member's PDS as an episode of their series (see `EpisodeRecord`), and removes it again. When the member has Bluesky posts
 * made, `PostSync` writes that post first, so that the episode can name it.
 *
 * What is remembered: on the entity, standardsitesync_episode_uri, _cid, _hash and _gone (as `PostSync` does for the post); on the member,
 * standardsitesync_series_uri, _cid and _hash for their series record. Neither the entity nor the member is saved here: the caller saves both.
 */
final class EpisodeSync
{
    /** Part of every fingerprint: raise it when EpisodeRecord builds a different record from the same values */
    public const VERSION = 1;

    /** The fields this class keeps on an entity */
    public const FIELDS = [
        'standardsitesync_episode_uri',
        'standardsitesync_episode_cid',
        'standardsitesync_episode_hash',
        'standardsitesync_episode_gone',
    ];

    /** Takes the source of an entity's post values, the site's configuration and the language the records are written in. */
    public function __construct(
        private readonly PostSource $source,
        private readonly Config $config,
        private readonly Language $language,
    )
    {
    }

    /**
     * Tells whether an entity is an audio post, the kind that gets an episode record.
     *
     * @return bool Whether this entity is an audio post
     */
    public function handles(mixed $entity): bool
    {
        return $entity instanceof Entity && $this->source->kind($entity) === 'media' && !empty($this->source->fromEntity($entity)['audio']);
    }

    /**
     * Tells whether an episode record is on record for the entity.
     *
     * @return bool Whether an episode record has been written for this entity
     */
    public static function hasRecord(mixed $entity): bool
    {
        return $entity instanceof Entity
            && is_string($entity->standardsitesync_episode_uri)
            && preg_match(PostRecord::AT_URI_PATTERN, $entity->standardsitesync_episode_uri) === 1;
    }

    /**
     * Write the episode record of an audio post, and the member's series record when it is not there yet or has changed.
     *
     * @param Entity $entity A public, published audio post
     * @param User   $user   Its owner
     * @param \Closure|null $stillWanted Asked before anything is written after a slow step: false when the post is no longer to be on the PDS
     *
     * @return string PostSync::CREATED, UPDATED or GONE (the entity was changed), UNCHANGED or SKIPPED
     */
    public function sync(ATProtoClient $client, Entity $entity, User $user, ?\Closure $stillWanted = null): string
    {
        $source = $this->source->fromEntity($entity);
        $did = $client->getDid();
        if ($source === null || empty($source['audio']) || $did === '') {
            return PostSync::SKIPPED;
        }

        $rkey = $this->storedKey($client, $entity->standardsitesync_episode_uri, EpisodeRecord::EPISODE);
        if ($rkey === null && !empty($entity->standardsitesync_episode_gone)) {
            return PostSync::SKIPPED;
        }

        if ($stillWanted !== null && !$stillWanted()) {
            return PostSync::SKIPPED;
        }

        $source['series'] = $this->series($client, $user);
        $source['updated'] = (int) $entity->updated;
        $post = ['uri' => $entity->standardsitesync_post_uri, 'cid' => $entity->standardsitesync_post_cid];
        if (PostRecord::isStrongRef($post)) {
            $source['post'] = $post;
        }
        // When the post was last saved is not a change to it
        $fingerprint = hash('sha256', (string) json_encode([self::VERSION, $did, array_diff_key($source, ['updated' => 1])], JSON_INVALID_UTF8_SUBSTITUTE));
        if ($rkey !== null && $entity->standardsitesync_episode_hash === $fingerprint) {
            return PostSync::UNCHANGED;
        }

        $created = $rkey === null;
        $known = !$created && is_string($entity->standardsitesync_episode_cid) ? $entity->standardsitesync_episode_cid : null;
        $rkey ??= Tid::forEntity((int) $entity->created, (string) $entity->getID());

        if ($stillWanted !== null && !$stillWanted()) {
            return PostSync::SKIPPED;
        }

        $cid = RecordWriter::put($client, EpisodeRecord::EPISODE, $rkey, EpisodeRecord::episode($source), $known);
        if ($cid === null) {
            // The member deleted the episode on their PDS: it is not put back
            $this->forget($entity);
            $entity->standardsitesync_episode_gone = true;

            return PostSync::GONE;
        }

        $entity->standardsitesync_episode_uri = 'at://' . $did . '/' . EpisodeRecord::EPISODE . '/' . $rkey;
        $entity->standardsitesync_episode_cid = $cid;
        $entity->standardsitesync_episode_hash = $fingerprint;

        return $created ? PostSync::CREATED : PostSync::UPDATED;
    }

    /**
     * Delete the episode record of an entity from the PDS and forget it. The series stays: it is the member's, and may have other episodes.
     *
     * @return bool Whether the entity was changed (it had an episode record)
     */
    public function remove(ATProtoClient $client, Entity $entity, PendingRemovals $removals): bool
    {
        if (!self::hasRecord($entity)) {
            return false;
        }
        if (($rkey = $this->storedKey($client, $entity->standardsitesync_episode_uri, EpisodeRecord::EPISODE)) !== null) {
            $removals->delete($client, EpisodeRecord::EPISODE, $rkey);
        }
        $this->forget($entity);

        return true;
    }

    /**
     * The member's series record, written when it is not on the PDS or what it says has changed.
     *
     * @return string Its AT-URI
     */
    private function series(ATProtoClient $client, User $user): string
    {
        $did = $client->getDid();

        $name = trim((string) $user->getName()) ?: (string) $user->getHandle();
        $record = EpisodeRecord::series([
            'handle'   => (string) $user->getHandle(),
            'title'    => $name . ' on ' . $this->config->getTitle(),
            'author'   => $name,
            'url'      => (string) $user->getURL(),
            'language' => (string) $this->language->getLanguage(),
            'created'  => (int) $user->created,
        ]);
        $fingerprint = hash('sha256', (string) json_encode([self::VERSION, $did, $record], JSON_INVALID_UTF8_SUBSTITUTE));

        $rkey = $this->storedKey($client, $user->standardsitesync_series_uri, EpisodeRecord::SERIES);
        if ($rkey !== null && $user->standardsitesync_series_hash === $fingerprint) {
            return $user->standardsitesync_series_uri;
        }

        $known = $rkey !== null && is_string($user->standardsitesync_series_cid) ? $user->standardsitesync_series_cid : null;
        $rkey ??= Tid::forEntity((int) $user->created, (string) $user->getID());

        // An episode needs its series, so one that was deleted on the PDS is written again
        $cid = RecordWriter::put($client, EpisodeRecord::SERIES, $rkey, $record, $known)
            ?? RecordWriter::put($client, EpisodeRecord::SERIES, $rkey, $record, null);

        $user->standardsitesync_series_uri = 'at://' . $did . '/' . EpisodeRecord::SERIES . '/' . $rkey;
        $user->standardsitesync_series_cid = $cid;
        $user->standardsitesync_series_hash = $fingerprint;

        return $user->standardsitesync_series_uri;
    }

    /**
     * The key of a record this site wrote, if it is in the repository of the account that is connected now.
     */
    private function storedKey(ATProtoClient $client, mixed $uri, string $collection): ?string
    {
        $prefix = 'at://' . $client->getDid() . '/' . $collection . '/';
        if (!is_string($uri) || !str_starts_with($uri, $prefix)) {
            return null;
        }
        $rkey = substr($uri, strlen($prefix));

        return Tid::isValid($rkey) ? $rkey : null;
    }

    /** Clears the fields that remember the entity's episode record. */
    private function forget(Entity $entity): void
    {
        foreach (self::FIELDS as $field) {
            $entity->$field = null;
        }
    }
}
