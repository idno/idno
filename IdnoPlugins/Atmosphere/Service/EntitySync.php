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
 * - What a post becomes is the post's own to say (`Entity::asAtProtoSource()`, read by `PostSource`). A status update, a video or an audio post is
 *   written as a record of Idno's own lexicons (`FeedSync`; so is a photo); an audio post is also an episode of the member's series (`EpisodeSync`); and, for a
 *   member who asked for it, each is also a Bluesky post (`PostSync`). An article is a standard.site document. A type that names a collection of
 *   its own (an event, an RSVP, a bookmark, a check-in, any plugin's kind) is written as that record (`RecordSync`). A type that says it is not written
 *   (a static page, a like) writes nothing, and has what an earlier version wrote taken away when it is next saved. A type that fails to say
 *   (it throws, or answers with something that is not a source) has not said "not written": its posts are left exactly as they are, whatever they
 *   have on the account, and a removal that is waiting for one is neither tried nor dropped until the type answers again.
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

    /** Whether the post being written is one another post's record points at (written first, on that post's account) */
    private bool $writingATarget = false;

    /**
     * Takes the services that write a post to the member's PDS: the record writers for each kind, the pending removals, the failure log and the logger.
     */
    public function __construct(
        private readonly Config $config,
        private readonly SyncSettings $settings,
        private readonly DataConcierge $db,
        private readonly PostSync $posts,
        private readonly FeedSync $feed,
        private readonly EpisodeSync $episodes,
        private readonly RecordSync $records,
        private readonly PendingRemovals $removals,
        private readonly Failures $failures,
        private readonly LoggerInterface $logger,
    )
    {
    }

    /**
     * Whether syncing is turned on for the site.
     */
    public function enabled(): bool
    {
        return $this->settings->enabled();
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
        // A type that has not said what the post becomes: nothing is written and nothing is taken away
        if ($this->isUndecided($object)) {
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
        // A post of a type that is not written to the member's account (a static page, a bookmark) never is
        if ($this->posts->sourceKind($object) === null) {
            return false;
        }
        return $this->isPublicNow($object);
    }

    /**
     * Whether a post is public and published on a public site, whatever its type says it becomes.
     */
    private function isPublicNow(mixed $object): bool
    {
        // Nothing posted on a private site is public, whatever the post's own access says
        if (!self::isContent($object) || !$this->config->isPublicSite()) {
            return false;
        }

        return $object->isPublic() && $object->getPublishStatus() === 'published';
    }

    /**
     * Whether nothing can be decided for a post: it is public and published, and its type failed to say what it becomes. Its records are then left as
     * they are. A post that is no longer public is never undecided: its records are taken away whatever its type answers.
     */
    private function isUndecided(mixed $object): bool
    {
        return $this->isPublicNow($object) && $this->posts->isUnknown($object);
    }

    /**
     * Whether a record has been written to a PDS for an entity (a post or a document).
     */
    public function hasRemoteRecord(mixed $object): bool
    {
        return $object instanceof Entity
            && (FeedSync::hasRecord($object) || PostSync::hasRecord($object) || EpisodeSync::hasRecord($object) || RecordSync::hasRecord($object)
                || !empty($object->standardsitesync_uri));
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
     * When a post that is written is to be written again although nobody saves it, because what it gives changes then (a check-in whose place is
     * kept from visitors for a day); null for a post that is not written, or that stays as it is.
     */
    public function changesAt(mixed $object): ?int
    {
        return $this->actionFor($object) === 'sync' ? $this->posts->changesAt($object) : null;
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
        // A type that has not said what the post becomes leaves it as it is: not written, and not taken away either
        if ($this->isUndecided($entity)) {
            return;
        }
        $changed = $this->shouldSync($entity) ? $this->sync($entity) : $this->remove($entity, true);

        // The request that saved the post may save its own copy again: keep that copy in step
        if ($changed && $entity !== $object) {
            foreach (array_merge(FeedSync::FIELDS, PostSync::FIELDS, EpisodeSync::FIELDS, RecordSync::FIELDS, ['standardsitesync_uri', 'posse']) as $field) {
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
        // A post of a type that is not written (a static page, a bookmark) writes nothing; what was written before is taken away (remove())
        $kind = $this->posts->sourceKind($entity);
        if ($kind === null) {
            return false;
        }
        // A kind that is written as a record only while its plugin is on (a video): while it is off nothing new is written for it, not as a record and
        // not as a document. What was written before is still taken away (remove()).
        if ($this->posts->isRecordKind($entity) && !$this->posts->handles($entity)) {
            return false;
        }
        $entityId = (string) $entity->getID();

        $client = null;
        try {
            $client = new ATProtoClient(Main::getATProtoSessionForUser($user));
            // Whatever an earlier take-away could not remove is tried again now that the account answers
            $this->removals->drain($user, $client, false, $this->liveCheck());

            if ($this->posts->handles($entity)) {
                return $this->syncPost($client, $entity, $user, $skipExisting);
            }
            if ($kind === 'record') {
                return $this->syncRecord($client, $entity, $user, $skipExisting);
            }

            if ($skipExisting && $client->documentExists($entity)) {
                $this->logger->debug('Atmosphere: Skipping already-synced entity ' . $entityId);
                Main::saveAfterSuccess($user, $client);

                return false;
            }

            if (!$this->stillWanted((string) $entity->getID(), $client->getDid())()) {
                return false;
            }
            // A document names the member's publication, so that record is there first
            self::ensurePublication($client, $user);
            $result = $client->putDocument($entity);
            Main::saveAfterSuccess($user, $client);

            // Store the AT-URI on the entity so we can emit a <link> tag.
            $changed = false;
            if (!empty($result['uri']) && ($entity->standardsitesync_uri ?? null) !== $result['uri']) {
                $entity->standardsitesync_uri = $result['uri'];
                $this->keep($entity, true);
                $changed = true;
            }
            $this->logger->debug('Atmosphere: Synced entity ' . $entityId);

            return $changed;
        } catch (\Throwable $e) {
            $this->failures->record('Error syncing entity ' . $entityId, $e, $user, $client);

            return false;
        }
    }

    /**
     * Write the member's publication record when this site has not written it to the account, or what it says of the site has changed. What was
     * written is noted on the member (standardsitesync_publication_hash), which the caller keeps (`Main::keepSession()`).
     */
    public static function ensurePublication(ATProtoClient $client, User $user): void
    {
        $fingerprint = $client->publicationFingerprint();
        if ($user->standardsitesync_publication_hash === $fingerprint) {
            return;
        }
        $client->putPublication();
        $user->standardsitesync_publication_hash = $fingerprint;
    }

    /**
     * Writes a post to the member's PDS as a Bluesky post, as the post's own record, and as a podcast episode when it has audio, and takes away what it no longer is.
     * Returns whether anything was written or removed; false when `$skipExisting` is set and the post already has its records.
     */
    private function syncPost(ATProtoClient $client, Entity $entity, User $user, bool $skipExisting): bool
    {
        $bluesky = Main::postsToBluesky($user);
        $wanted = $this->stillWanted((string) $entity->getID(), $client->getDid());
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

        // Only for a member who asked for it (a post already on Bluesky is kept in step whatever the member chooses now): a Bluesky post, which
        // their followers there see
        if (($bluesky || PostSync::hasRecord($entity)) && in_array($this->posts->sync($client, $entity, $wanted), $changes, true)) {
            $changed = true;
        }

        // The record of the post itself, in Idno's own lexicons, which Bluesky does not show
        $this->removals->begin();
        $outcome = $this->feed->sync($client, $entity, $this->removals, $wanted);
        $changed = $changed || in_array($outcome, $changes, true);

        // An audio post is also an episode of the member's podcast series
        if ($audio && in_array($this->episodes->sync($client, $entity, $user, $wanted), $changes, true)) {
            $changed = true;
        }
        // A post that was audio and is not now (its file was replaced by a video) is no episode any more
        if (!$audio && $outcome !== PostSync::SKIPPED && EpisodeSync::hasRecord($entity) && $wanted() && $this->episodes->remove($client, $entity, $this->removals)) {
            $changed = true;
        }

        // A post that was a standard.site document before it was this kind (an earlier version wrote a photo as one) has that document taken away: a
        // removal the PDS does not take now is kept on the member's list to try again, so the post forgets the document either way (the list does not
        // name the post: the document is never written again, so a post that is public and published is no reason to drop the removal)
        if ($outcome !== PostSync::SKIPPED && !empty($entity->standardsitesync_uri) && $wanted()) {
            $this->removals->delete($client, 'site.standard.document', $client->entityToRkey($entity));
            $entity->standardsitesync_uri = null;
            $changed = true;
        }
        // Nothing to take away, or nothing that failed: the session is kept as after any write
        $this->removals->settle($user, $client);
        if ($changed) {
            $this->keep($entity, true);
        }
        $this->logger->debug('Atmosphere: Post for entity ' . $entity->getID() . ': ' . $outcome);

        return $changed;
    }

    /**
     * A post whose content type names its own collection: the one record, and nothing else. What an earlier version wrote for it as a standard.site
     * document is taken away, as syncPost() does.
     */
    private function syncRecord(ATProtoClient $client, Entity $entity, User $user, bool $skipExisting): bool
    {
        if ($skipExisting && RecordSync::hasRecord($entity)) {
            return false;
        }
        // What the record points at (the event an RSVP answers) is written first when it has no record yet: the queue and the backfill give no order.
        // Only a post that is itself to be written, and one step deep: the post written here is not asked what it points at in turn.
        if (!$this->writingATarget) {
            $this->writingATarget = true;
            try {
                foreach ($this->records->unwrittenTargets($entity) as $target) {
                    if ($this->shouldSync($target) && !$this->isUndecided($target)) {
                        $this->sync($target, true);
                    }
                }
            } finally {
                $this->writingATarget = false;
            }
        }
        $wanted = $this->stillWanted((string) $entity->getID(), $client->getDid());

        $this->removals->begin();
        $outcome = $this->records->sync($client, $entity, $this->removals, $wanted);
        $changed = in_array($outcome, [PostSync::CREATED, PostSync::UPDATED, PostSync::GONE], true);
        if ($outcome !== PostSync::SKIPPED && !empty($entity->standardsitesync_uri) && $wanted()) {
            $this->removals->delete($client, 'site.standard.document', $client->entityToRkey($entity));
            $entity->standardsitesync_uri = null;
            $changed = true;
        }
        $this->removals->settle($user, $client);
        if ($changed) {
            $this->keep($entity, true);
        }
        $this->logger->debug('Atmosphere: Record for entity ' . $entity->getID() . ': ' . $outcome);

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
        // Nothing here depends on the plugin of a kind of post being on: what is taken away is found from the fields stored on the post. Only a post
        // that is a standard.site document is also looked for blind, by its key; a record kind or a type that is not written has what it stored.
        $document = $this->posts->sourceKind($entity) === 'document';
        if ($user === null || (!$document && !$this->hasRemoteRecord($entity))) {
            return false;
        }

        $client = null;
        try {
            $client = new ATProtoClient(Main::getATProtoSessionForUser($user));
            $this->removals->drain($user, $client, false, $this->liveCheck());

            // A record the PDS does not take away now is kept on the member's list of removals to try again, so the post can forget it
            $this->removals->begin((string) $entity->getID());
            $changed = $this->posts->remove($client, $entity, $this->removals);
            if ($this->feed->remove($client, $entity, $this->removals)) {
                $changed = true;
            }
            if ($this->episodes->remove($client, $entity, $this->removals)) {
                $changed = true;
            }
            if ($this->records->remove($client, $entity, $this->removals)) {
                $changed = true;
            }
            if ($document || !empty($entity->standardsitesync_uri)) {
                $this->removals->delete($client, 'site.standard.document', $client->entityToRkey($entity));
                if (!empty($entity->standardsitesync_uri)) {
                    $entity->standardsitesync_uri = null;
                    $changed = true;
                }
            }
            $this->removals->settle($user, $client);
            if ($changed && $save) {
                $this->keep($entity, false);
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
     * Asks whether a post is public and published as it is stored now: a removal kept for a post that is, is no longer wanted. The answer is null
     * for a post whose content type has not said what it becomes: its removal is neither run nor dropped.
     *
     * @return \Closure(string): ?bool
     */
    public function liveCheck(): \Closure
    {
        return function (string $id): ?bool {
            $post = $this->stored($id);
            if ($post === null) {
                return false;
            }

            return $this->isUndecided($post) ? null : $this->shouldSync($post);
        };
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
     * What a sync or a take-away leaves on the post, written onto the post as it is stored NOW and nothing else.
     *
     * The work before this makes requests that take seconds, and the member or an administrator may have changed the post meanwhile (made it private,
     * taken it down, edited it). Saving the copy that was read first would undo that, so the post is read again and only the plugin's own fields (the
     * stored record addresses and the Bluesky link) are copied onto it. A post that has been deleted meanwhile is not saved; what was just written
     * for it is taken away. A post that is no longer public and published, or whose site is no longer public, has what was just written taken away too.
     *
     * @param bool $takeAwayWhenNotWanted Whether to delete the records just written when the post is no longer to be on the PDS (false when the
     *                                    work was itself a take-away)
     */
    private function keep(Entity $worked, bool $takeAwayWhenNotWanted): void
    {
        $fresh = $this->stored($worked->getID());
        if ($fresh === null) {
            if ($takeAwayWhenNotWanted) {
                $this->remove($worked, false);
            }

            return;
        }
        foreach (array_merge(FeedSync::FIELDS, PostSync::FIELDS, EpisodeSync::FIELDS, RecordSync::FIELDS, ['standardsitesync_uri']) as $field) {
            $fresh->$field = $worked->$field;
        }
        PostSync::copyLinks($worked, $fresh);
        $this->saveQuietly($fresh);

        if ($takeAwayWhenNotWanted && !$this->shouldSync($fresh) && $this->hasRemoteRecord($fresh) && !$this->isUndecided($fresh)) {
            $this->remove($fresh, true);
        }
    }

    /**
     * Whether a post is still to be on the account `$did`, asked again after a slow step: the site is public, the post is public and published as it
     * is stored now, and its owner is still connected to that account. A sync that began before the member disconnected, made the post private, or
     * was taken down must write nothing more.
     *
     * @return \Closure(): bool
     */
    private function stillWanted(string $id, string $did): \Closure
    {
        return function () use ($id, $did): bool {
            if (!$this->config->isPublicSite() || $did === '') {
                return false;
            }
            $fresh = $this->stored($id);
            if ($fresh === null || !$this->shouldSync($fresh)) {
                return false;
            }
            $owner = $fresh->getOwner();
            $session = $owner instanceof User ? Main::getATProtoSessionForUser($owner) : [];

            return !empty($session['access_token']) && ($session['did'] ?? null) === $did;
        };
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
