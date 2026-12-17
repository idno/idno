<?php

declare(strict_types=1);

namespace IdnoPlugins\Atmosphere\Service;

use Idno\Common\Entity;
use Idno\Core\Config;
use Idno\Core\DataConcierge;
use Idno\Entities\AsynchronousQueuedEvent;
use Idno\Entities\User;
use IdnoPlugins\Atmosphere\ATProtoClient;
use IdnoPlugins\Atmosphere\Main;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autoconfigure;

/**
 * What a member's posts become on their own PDS, and when. Called from the plugin's listeners and from the queue, never from a request that a visitor
 * controls: it acts for the owner of a post, with the connection that owner made, whoever saved the post.
 *
 * - A status update, a video or an audio post is written as a record of Idno's own lexicons (`FeedSync`); an audio post is also an episode of the
 *   member's series (`EpisodeSync`); and, for a member who asked for it, each is also a Bluesky post (`PostSync`). Any other post is a standard.site
 *   document, as it always was.
 * - Only a post that is public and published, on a public site, is written (`shouldSync()`). A private site writes nothing.
 * - When a post that has a record stops being that (it is deleted, made private, turned into a draft, or taken down by moderation or by a ban), the
 *   record is deleted, and written again when the post is public and published again. A site made private deletes the records it had written.
 * - An edit replaces the record under the same key, written against the version this site wrote last (a swap: see `RecordWriter`).
 *
 * Whatever goes wrong is logged and noted for the member (`Failures`), and the post is saved all the same.
 */
#[Autoconfigure(public: true)]
final class EntitySync
{
    /** @var array<string, true> the ids of the posts being saved by this class: that save is no change to write */
    private array $saving = [];

    public function __construct(
        private readonly Config $config,
        private readonly SyncSettings $settings,
        private readonly DataConcierge $db,
        private readonly PostSync $posts,
        private readonly FeedSync $feed,
        private readonly EpisodeSync $episodes,
        private readonly Failures $failures,
        private readonly LoggerInterface $logger,
    )
    {
    }

    /**
     * What saving an entity asks of the plugin.
     *
     * @return string|null "sync" (write it to the owner's PDS), "unsync" (it has a record there and is no longer public and published: take it away)
     *                     or null (nothing)
     */
    public function actionFor(mixed $object): ?string
    {
        if (!self::isContent($object) || !$this->settings->enabled()) {
            return null;
        }
        // Writing a post saves its record's address on the entity, which is not a change to write
        if (isset($this->saving[(string) $object->getID()])) {
            return null;
        }
        if ($this->memberFor($object) === null) {
            return null;
        }
        if ($this->shouldSync($object)) {
            return 'sync';
        }

        return $this->hasRemoteRecord($object) ? 'unsync' : null;
    }

    /**
     * Whether a post may be on the PDS: only one that is public and published, on a site that is public. A draft, a private post, a post for members
     * only, a post taken down, or any post of a private site (the "walled_garden" setting) is never written there.
     */
    public function shouldSync(mixed $object): bool
    {
        if (!self::isContent($object)) {
            return false;
        }
        // Nothing posted on a private site is public, whatever the post's own access says
        if (!$this->config->isPublicSite()) {
            return false;
        }

        return $object->isPublic() && $object->getPublishStatus() === 'published';
    }

    /**
     * Whether a record has been written to a PDS for an entity (a post or a document).
     */
    public function hasRemoteRecord(mixed $object): bool
    {
        return $object instanceof Entity
            && (FeedSync::hasRecord($object) || PostSync::hasRecord($object) || EpisodeSync::hasRecord($object) || !empty($object->standardsitesync_uri));
    }

    /**
     * Whether a deleted post's record is to be deleted: the plugin is on, the post had a record or could have, and its owner is connected.
     */
    public function shouldRemoveDeleted(mixed $object): bool
    {
        return self::isContent($object) && $this->settings->enabled()
            && ($this->shouldSync($object) || $this->hasRemoteRecord($object)) && $this->memberFor($object) !== null;
    }

    /**
     * Handle a queued write or take-away. The queue may run long after the post was saved, and with a copy of it made then, so the post is read again
     * (whoever it is hidden from): one that has been deleted since is not written, and one that is no longer public and published is taken away.
     */
    public function handleQueued(Entity $object): void
    {
        if (!$this->settings->enabled()) {
            return;
        }
        $entity = $this->stored($object->getID());
        if ($entity === null) {
            // Deleted since. A post that was to be taken away still is, from the copy the queue was handed; nothing is ever written from it.
            if (!$this->shouldSync($object)) {
                $this->remove($object, false);
            }

            return;
        }
        $changed = $this->shouldSync($entity) ? $this->sync($entity) : $this->remove($entity, true);

        // The request that saved the post may save its own copy again: keep that copy in step
        if ($changed && $entity !== $object) {
            foreach (array_merge(FeedSync::FIELDS, PostSync::FIELDS, EpisodeSync::FIELDS, ['standardsitesync_uri', 'posse']) as $field) {
                $object->$field = $entity->$field;
            }
        }
    }

    /**
     * Handle a queued backfill of one post: it is written unless it has its records already.
     */
    public function handleBackfill(string $entityId): void
    {
        $entity = $this->stored($entityId);
        if ($entity === null) {
            $this->logger->warning('Atmosphere: Entity not found for backfill');

            return;
        }
        if ($this->settings->enabled() && $this->shouldSync($entity)) {
            $this->sync($entity, true);
        }
    }

    /**
     * Write a single entity to its owner's PDS.
     *
     * @param Entity $entity       A public, published post
     * @param bool   $skipExisting If true, leave a post alone that already has its record
     *
     * @return bool Whether the entity was changed and saved
     */
    public function sync(Entity $entity, bool $skipExisting = false): bool
    {
        // Nothing is written to a PDS from a private site, whoever asks
        if (!$this->config->isPublicSite() || !self::isContent($entity)) {
            return false;
        }
        $user = $this->memberFor($entity);
        if ($user === null) {
            return false;
        }
        $entityId = (string) $entity->getID();

        $client = null;
        try {
            $client = new ATProtoClient(Main::getATProtoSessionForUser($user));

            if ($this->posts->handles($entity)) {
                return $this->syncPost($client, $entity, $user, $skipExisting);
            }

            if ($skipExisting && $client->documentExists($entity)) {
                $this->logger->debug('Atmosphere: Skipping already-synced entity ' . $entityId);
                Main::saveAfterSuccess($user, $client);

                return false;
            }

            $result = $client->putDocument($entity);
            Main::saveAfterSuccess($user, $client);

            // Store the AT-URI on the entity so we can emit a <link> tag.
            $changed = false;
            if (!empty($result['uri']) && ($entity->standardsitesync_uri ?? null) !== $result['uri']) {
                $entity->standardsitesync_uri = $result['uri'];
                $this->saveQuietly($entity);
                $changed = true;
            }
            $this->logger->debug('Atmosphere: Synced entity ' . $entityId);

            return $changed;
        } catch (\Throwable $e) {
            $this->failures->record('Error syncing entity ' . $entityId, $e, $user, $client);

            return false;
        }
    }

    private function syncPost(ATProtoClient $client, Entity $entity, User $user, bool $skipExisting): bool
    {
        $bluesky = Main::postsToBluesky($user);
        $audio = $this->episodes->handles($entity);
        if (
            $skipExisting && FeedSync::hasRecord($entity)
            && (!$audio || EpisodeSync::hasRecord($entity))
            && (!$bluesky || PostSync::hasRecord($entity))
        ) {
            return false;
        }
        $changes = [PostSync::CREATED, PostSync::UPDATED, PostSync::GONE];
        $changed = false;

        // Only for a member who asked for it: a Bluesky post, which their followers there see
        if ($bluesky && in_array($this->posts->sync($client, $entity), $changes, true)) {
            $changed = true;
        }

        // The record of the post itself, in Idno's own lexicons, which Bluesky does not show
        $outcome = $this->feed->sync($client, $entity);
        $changed = $changed || in_array($outcome, $changes, true);

        // An audio post is also an episode of the member's podcast series
        if ($audio && in_array($this->episodes->sync($client, $entity, $user), $changes, true)) {
            $changed = true;
        }

        // Earlier versions wrote these posts as standard.site documents: that record is replaced
        if ($outcome !== PostSync::SKIPPED && !empty($entity->standardsitesync_uri)) {
            $client->deleteDocument($entity);
            $entity->standardsitesync_uri = null;
            $changed = true;
        }
        Main::saveAfterSuccess($user, $client);
        if ($changed) {
            $this->saveQuietly($entity);
        }
        $this->logger->debug('Atmosphere: Post for entity ' . $entity->getID() . ': ' . $outcome);

        return $changed;
    }

    /**
     * Delete the record of an entity from its owner's PDS.
     *
     * @param bool $save Whether the entity still exists and is to be saved without its record
     *
     * @return bool Whether the entity was changed (and saved, if asked)
     */
    public function remove(Entity $entity, bool $save): bool
    {
        $user = self::isContent($entity) ? $this->memberFor($entity) : null;
        if ($user === null || ($this->posts->handles($entity) && !$this->hasRemoteRecord($entity))) {
            return false;
        }

        $client = null;
        try {
            $client = new ATProtoClient(Main::getATProtoSessionForUser($user));

            $changed = $this->posts->handles($entity) && $this->posts->remove($client, $entity);
            if ($this->feed->remove($client, $entity)) {
                $changed = true;
            }
            if ($this->episodes->remove($client, $entity)) {
                $changed = true;
            }
            if (!$this->posts->handles($entity) || !empty($entity->standardsitesync_uri)) {
                $client->deleteDocument($entity);
                if (!empty($entity->standardsitesync_uri)) {
                    $entity->standardsitesync_uri = null;
                    $changed = true;
                }
            }
            Main::saveAfterSuccess($user, $client);
            if ($changed && $save) {
                $this->saveQuietly($entity);
            }
            $this->logger->debug('Atmosphere: Deleted record for entity ' . $entity->getID());

            return $changed;
        } catch (\Throwable $e) {
            $this->failures->record('Error deleting record for entity ' . $entity->getID(), $e, $user, $client);

            return false;
        }
    }

    /**
     * The owner of an entity, when they have connected an account.
     */
    private function memberFor(Entity $entity): ?User
    {
        $user = $entity->getOwner();

        return ($user instanceof User && !empty(Main::getATProtoSessionForUser($user))) ? $user : null;
    }

    /**
     * Whether an object is a post: an entity with a content type.
     */
    private static function isContent(mixed $object): bool
    {
        if (!($object instanceof Entity) || $object instanceof User || $object instanceof AsynchronousQueuedEvent) {
            return false;
        }
        $type = $object->getActivityStreamsObjectType();

        return !empty($type) && $type !== 'entity';
    }

    /**
     * A post as it is stored, whoever is allowed to see it: this runs for the post's owner's own account, and a post that was taken down or made a
     * draft still has to be found to be taken away.
     */
    private function stored(mixed $id): ?Entity
    {
        if (!is_string($id) || $id === '') {
            return null;
        }
        $before = $this->db->setIgnoreAccess(true);
        try {
            $entity = Entity::getByID($id);
        } finally {
            $this->db->setIgnoreAccess($before);
        }

        return $entity instanceof Entity ? $entity : null;
    }

    /**
     * Save an entity without that save being taken for a change to the post.
     */
    private function saveQuietly(Entity $entity): void
    {
        $id = (string) $entity->getID();
        $this->saving[$id] = true;
        try {
            $entity->save(true);
        } finally {
            unset($this->saving[$id]);
        }
    }
}
