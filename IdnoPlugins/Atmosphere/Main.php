<?php

namespace IdnoPlugins\Atmosphere;

use Idno\Common\Plugin;
use Idno\Entities\User;

/**
 * Atmosphere: saves what members publish to their own account on the AT Protocol network.
 *
 * Syncs content to standard.site records on an AT Protocol PDS.
 * Supports OAuth authentication, automatic sync of new/edited content,
 * and one-click backfill of all existing posts.
 *
 * Site admins enable the feature site-wide; each user connects their own
 * PDS account and manages sync from their account settings.
 */
class Main extends Plugin
{
    /** @var array Entity IDs currently being synced (re-entrancy guard) */
    private static $syncingEntities = [];

    public function registerTranslations()
    {
        \Idno\Core\Idno::site()->language()->register(
            new \Idno\Core\GetTextTranslation(
                'atmosphere',
                dirname(__FILE__) . '/languages/'
            )
        );
    }

    public function registerPages()
    {
        // The pages are controllers in Http/; each address is reserved so that the legacy router leaves it to them
        $routes = \Idno\Core\Idno::site()->routes();

        // Admin settings (site-wide enable/disable)
        $routes->reserveForController('/admin/atmosphere/?');

        // User account settings (per-user PDS connection), the OAuth callback, disconnect and backfill
        $routes->reserveForController('/account/settings/atmosphere/?');
        $routes->reserveForController('/account/settings/atmosphere/callback/?');
        $routes->reserveForController('/account/settings/atmosphere/disconnect/?');
        $routes->reserveForController('/account/settings/atmosphere/backfill/?');

        // Client metadata endpoint (public, required by AT Protocol OAuth)
        $routes->reserveForController('/atmosphere/client-metadata\\.json');

        // .well-known/site.standard.publication endpoint (public)
        $routes->reserveForController('/.well-known/site\\.standard\\.publication');

        // Admin menu item
        \Idno\Core\Idno::site()->template()->extendTemplate(
            'admin/menu/items',
            'atmosphere/admin/menu'
        );

        // Account settings menu item
        \Idno\Core\Idno::site()->template()->extendTemplate(
            'account/menu/items',
            'atmosphere/account/menu'
        );

        // Add <link rel="site.standard.document"> to entity permalink pages
        \Idno\Core\Idno::site()->template()->extendTemplate(
            'shell/head',
            'atmosphere/head'
        );
    }

    public function registerEventHooks()
    {

        // -------------------------------------------------------
        // Sync new content to PDS on save (via queue)
        // -------------------------------------------------------
        \Idno\Core\Idno::site()->events()->addListener('saved', function (\Idno\Core\Event $event) {

            $eventdata = $event->data();
            $object = $eventdata['object'];

            // An import brings in history, not news: nothing it imports is synced
            if (\Idno\Core\Idno::announcementsSuppressed()) {
                return;
            }

            if (!$this->shouldSync($object)) {
                return;
            }

            // Prevent infinite loop: syncEntity saves the AT-URI back
            // on the entity, which triggers 'saved' again.
            if (in_array($object->getID(), self::$syncingEntities)) {
                return;
            }

            $user = $object->getOwner();
            if (!$user || !($user instanceof User)) {
                return;
            }

            if (empty(self::getATProtoSessionForUser($user))) {
                return;
            }

            \Idno\Core\Idno::site()->queue()->enqueue(
                'default',
                'atmosphere/sync',
                ['object' => $object]
            );
        });

        // -------------------------------------------------------
        // Sync updates to PDS (via queue)
        // -------------------------------------------------------
        \Idno\Core\Idno::site()->events()->addListener('updated', function (\Idno\Core\Event $event) {

            $eventdata = $event->data();
            $object = $eventdata['object'];

            // An import brings in history, not news: nothing it imports is synced
            if (\Idno\Core\Idno::announcementsSuppressed()) {
                return;
            }

            // A like, a reply or a webmention is no change of the post
            if (!empty($eventdata['annotations_only'])) {
                return;
            }

            if (!$this->shouldSync($object)) {
                return;
            }

            if (in_array($object->getID(), self::$syncingEntities)) {
                return;
            }

            $user = $object->getOwner();
            if (!$user || !($user instanceof User)) {
                return;
            }

            if (empty(self::getATProtoSessionForUser($user))) {
                return;
            }

            \Idno\Core\Idno::site()->queue()->enqueue(
                'default',
                'atmosphere/sync',
                ['object' => $object]
            );
        });

        // -------------------------------------------------------
        // Delete from PDS when content is deleted (via queue)
        // -------------------------------------------------------
        \Idno\Core\Idno::site()->events()->addListener('delete', function (\Idno\Core\Event $event) {

            $eventdata = $event->data();
            $object = $eventdata['object'];

            // The posts of an account that is being deleted are not removed from its PDS one by one
            if (\Idno\Core\Idno::announcementsSuppressed()) {
                return;
            }

            if (!$this->shouldSync($object)) {
                return;
            }

            $user = $object->getOwner();
            if (!$user || !($user instanceof User)) {
                return;
            }

            if (empty(self::getATProtoSessionForUser($user))) {
                return;
            }

            \Idno\Core\Idno::site()->queue()->enqueue(
                'default',
                'atmosphere/delete',
                ['object' => $object]
            );
        });

        // -------------------------------------------------------
        // Handle queued backfill events
        // -------------------------------------------------------
        \Idno\Core\Idno::site()->events()->addListener(
            'atmosphere/backfill',
            function (\Idno\Core\Event $event) {

                $data = $event->data();

                // A private site writes nothing to a PDS, whenever the event was queued
                if (!\Idno\Core\Idno::site()->config()->isPublicSite()) {
                    return;
                }

                if (empty($data['entity_id'])) {
                    \Idno\Core\Idno::site()->logging()->warning(
                        'Atmosphere: Backfill event missing entity_id'
                    );
                    return;
                }

                $entity = \Idno\Common\Entity::getByID($data['entity_id']);
                if (!$entity) {
                    \Idno\Core\Idno::site()->logging()->warning(
                        'Atmosphere: Entity not found for backfill: ' . $data['entity_id']
                    );
                    return;
                }

                $user = $entity->getOwner();
                if (!$user || !($user instanceof User)) {
                    return;
                }

                $session = self::getATProtoSessionForUser($user);
                if (empty($session)) {
                    \Idno\Core\Idno::site()->logging()->warning(
                        'Atmosphere: No AT Protocol session for backfill user'
                    );
                    return;
                }

                $this->syncEntity($entity, $session, $user, true);
            }
        );

        // -------------------------------------------------------
        // Handle queued sync events
        // -------------------------------------------------------
        \Idno\Core\Idno::site()->events()->addListener(
            'atmosphere/sync',
            function (\Idno\Core\Event $event) {

                $data = $event->data();

                // A private site writes nothing to a PDS, whenever the event was queued
                if (!\Idno\Core\Idno::site()->config()->isPublicSite()) {
                    return;
                }

                $object = $data['object'] ?? null;

                if (empty($object) || !($object instanceof \Idno\Common\Entity)) {
                    \Idno\Core\Idno::site()->logging()->warning(
                        'Atmosphere: Sync event missing valid object'
                    );
                    return;
                }

                $user = $object->getOwner();
                if (!$user || !($user instanceof User)) {
                    return;
                }

                $session = self::getATProtoSessionForUser($user);
                if (empty($session)) {
                    return;
                }

                $this->syncEntity($object, $session, $user);
            }
        );

        // -------------------------------------------------------
        // Handle queued delete events
        // -------------------------------------------------------
        \Idno\Core\Idno::site()->events()->addListener(
            'atmosphere/delete',
            function (\Idno\Core\Event $event) {

                $data = $event->data();

                // A private site writes nothing to a PDS, whenever the event was queued
                if (!\Idno\Core\Idno::site()->config()->isPublicSite()) {
                    return;
                }

                $object = $data['object'] ?? null;

                if (empty($object) || !($object instanceof \Idno\Common\Entity)) {
                    \Idno\Core\Idno::site()->logging()->warning(
                        'Atmosphere: Delete event missing valid object'
                    );
                    return;
                }

                $user = $object->getOwner();
                if (!$user || !($user instanceof User)) {
                    return;
                }

                $session = self::getATProtoSessionForUser($user);
                if (empty($session)) {
                    return;
                }

                $client = null;
                try {
                    $client = new ATProtoClient($session);
                    $client->deleteDocument($object);
                    self::saveAfterSuccess($user, $client);
                    \Idno\Core\Idno::site()->logging()->debug(
                        'Atmosphere: Deleted document for entity ' . $object->getID()
                    );
                } catch (\Exception $e) {
                    self::logFailure('Error deleting document', $e, $user, $client);
                }
            }
        );
    }

    /**
     * Determine whether an entity should be synced to the PDS.
     */
    private function shouldSync($object): bool
    {
        // Skip non-content entities
        if ($object instanceof User) {
            return false;
        }
        if ($object instanceof \Idno\Entities\AsynchronousQueuedEvent) {
            return false;
        }

        // Must be a content entity
        if (!($object instanceof \Idno\Common\Entity)) {
            return false;
        }

        // Nothing posted on a private site is public, whatever the post's own access says: it is written to no PDS
        if (!\Idno\Core\Idno::site()->config()->isPublicSite()) {
            return false;
        }

        // Only sync public, published content
        if (method_exists($object, 'isPublic') && !$object->isPublic()) {
            return false;
        }
        if (method_exists($object, 'getPublishStatus') && $object->getPublishStatus() !== 'published') {
            return false;
        }

        // Must have a real content type
        $type = $object->getActivityStreamsObjectType();
        if (empty($type) || $type === 'entity') {
            return false;
        }

        // Check if sync is enabled site-wide
        return self::isEnabled();
    }

    /**
     * Whether an administrator has turned syncing on for the site. A site that turned it on when the plugin was called StandardSiteSync
     * (the setting `standardsitesync_enabled`) still has it on until it is saved again under the new name.
     */
    public static function isEnabled(): bool
    {
        $config = \Idno\Core\Idno::site()->config();
        $enabled = $config->atmosphere_enabled;

        return !empty($enabled !== null ? $enabled : $config->standardsitesync_enabled);
    }

    /**
     * Sync a single entity to the PDS.
     *
     * @param \Idno\Common\Entity $entity
     * @param array               $session      AT Protocol session data
     * @param User                $user         The entity owner
     * @param bool                $skipExisting If true, skip entities already synced
     */
    private function syncEntity(
        \Idno\Common\Entity $entity,
        array $session,
        User $user,
        bool $skipExisting = false
    ): void
    {
        // Nothing is written to a PDS from a private site, whoever asks
        if (!\Idno\Core\Idno::site()->config()->isPublicSite()) {
            return;
        }

        $entityId = $entity->getID();

        $client = null;
        try {
            $client = new ATProtoClient($session);

            if ($skipExisting && $client->documentExists($entity)) {
                \Idno\Core\Idno::site()->logging()->debug(
                    'Atmosphere: Skipping already-synced entity ' . $entityId
                );
                self::saveAfterSuccess($user, $client);
                return;
            }

            $result = $client->putDocument($entity);
            self::saveAfterSuccess($user, $client);

            // Store the AT-URI on the entity so we can emit a <link> tag.
            // Use a re-entrancy guard so the save() here does not trigger
            // another sync via the 'saved' event listener.
            if (!empty($result['uri']) && ($entity->standardsitesync_uri ?? null) !== $result['uri']) {
                self::$syncingEntities[] = $entityId;
                try {
                    $entity->standardsitesync_uri = $result['uri'];
                    $entity->save();
                } finally {
                    self::$syncingEntities = array_diff(self::$syncingEntities, [$entityId]);
                }
            }

            \Idno\Core\Idno::site()->logging()->debug(
                'Atmosphere: Synced entity ' . $entityId . ' -> ' . ($result['uri'] ?? 'unknown')
            );
        } catch (\Exception $e) {
            self::logFailure('Error syncing entity ' . $entityId, $e, $user, $client);
        }
    }

    /**
     * Log a failure to write to a member's PDS, and keep it for the member's settings page. The log line holds the exception's message, which
     * the client writes itself (the remote server's words in it are cut to plain text); the stored failure holds a kind and an HTTP status,
     * never the server's words, a token or a proof.
     */
    public static function logFailure(string $what, \Exception $e, User $user, ?ATProtoClient $client): void
    {
        \Idno\Core\Idno::site()->logging()->error('Atmosphere: ' . $what . ': ' . $e->getMessage());

        try {
            // Keep what the client learned (a refreshed token, a new nonce) and tell the member
            $user->standardsitesync_failure = self::describeFailure($e) + ['at' => time()];
            if ($client) {
                self::saveATProtoSessionForUser($user, $client->getSession());
            } else {
                $user->save();
            }
        } catch (\Exception $ignored) {
            // Nothing more can be done here
        }
    }

    /**
     * What a failure means for the member: that their connection is no longer accepted and they must connect again ("expired"), or that one
     * attempt failed ("failed"). The detail is the HTTP status of the PDS's answer when there was one, and nothing the server said.
     *
     * @param  \Exception $e
     * @return array 'kind' ("expired" or "failed") and 'detail'
     */
    public static function describeFailure(\Exception $e): array
    {
        $message = $e->getMessage();
        $detail = '';
        $expired = in_array($message, ['No refresh token available', 'Not authenticated with AT Protocol PDS'], true)
            || strpos($message, 'Token refresh failed') === 0;

        if (preg_match('/^XRPC error \((\d{3})\)/', $message, $found) === 1) {
            $detail = $found[1];
            $expired = $expired || $found[1] === '401';
        }

        return ['kind' => $expired ? 'expired' : 'failed', 'detail' => $detail];
    }

    /**
     * The last failure to write to a member's PDS, if nothing has been written since.
     *
     * @return array|null 'kind' ("expired" or "failed"), 'detail' (text) and 'at' (when, seconds since the UNIX epoch)
     */
    public static function getSyncFailure(User $user): ?array
    {
        $failure = $user->standardsitesync_failure;
        if (!is_array($failure) || !in_array($failure['kind'] ?? null, ['expired', 'failed'], true)) {
            return null;
        }

        return [
            'kind'   => $failure['kind'],
            'detail' => is_string($failure['detail'] ?? null) ? substr($failure['detail'], 0, 200) : '',
            'at'     => (int) ($failure['at'] ?? 0),
        ];
    }

    /**
     * Keep the session after something was written (or deleted) on the PDS; an earlier failure is over.
     */
    public static function saveAfterSuccess(User $user, ATProtoClient $client): void
    {
        $user->standardsitesync_failure = null;
        self::saveATProtoSessionForUser($user, $client->getSession());
    }

    /**
     * A session message with a value that is not fixed text in it. Session messages are printed as markup, so a value from a
     * remote server, the request or an exception is escaped, and so is the text around it (a translator's string).
     *
     * @param string $format    fixed text with one %s
     * @param string $untrusted the value for it
     */
    public static function sessionMessage(string $format, string $untrusted): string
    {
        return str_replace('%s', htmlspecialchars($untrusted, ENT_QUOTES), htmlspecialchars($format, ENT_QUOTES));
    }

    /**
     * Get the stored AT Protocol session for a specific user.
     */
    public static function getATProtoSessionForUser(User $user): array
    {
        return $user->standardsitesync_session ?? [];
    }

    /**
     * Save the AT Protocol session for a specific user.
     */
    public static function saveATProtoSessionForUser(User $user, array $session): void
    {
        $user->standardsitesync_session = $session;
        $user->save();
    }

    /**
     * Check if a user has an active AT Protocol connection.
     */
    public static function isUserConnected(User $user): bool
    {
        $session = self::getATProtoSessionForUser($user);
        return !empty($session['access_token']) && !empty($session['did']);
    }

    function getAdminIcon()
    {
        return 'refresh-cw';
    }
}
