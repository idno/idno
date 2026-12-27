<?php

namespace IdnoPlugins\Atmosphere;

use Idno\Common\Plugin;
use Idno\Entities\User;
use IdnoPlugins\Atmosphere\Service\EntitySync;

/**
 * Atmosphere: saves what members publish to their own account on the AT Protocol network.
 *
 * Articles and other posts are written as standard.site documents; status updates, videos, audio and photos as records of Idno's own lexicons (and, for a
 * member who asks, as Bluesky posts). A member's connection is made with OAuth; new, edited and deleted posts are followed automatically (through the
 * queue, by `Service\EntitySync`), and one click sends the posts that were already there.
 *
 * Site admins enable the feature site-wide; each user connects their own PDS account and manages sync from their account settings.
 */
class Main extends Plugin
{
    /**
     * Loads the plugin's translations from its `languages/` folder.
     */
    public function registerTranslations()
    {
        \Idno\Core\Idno::site()->language()->register(
            new \Idno\Core\GetTextTranslation(
                'atmosphere',
                dirname(__FILE__) . '/languages/'
            )
        );
    }

    /**
     * Adds the plugin's menu entries and the `<head>` link to post pages. Its pages (the admin settings, the member's connection and its OAuth return, the
     * client metadata and the publication address) are its controllers' routes, in `Http/`.
     */
    public function registerPages()
    {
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

    /**
     * Listens to the site's events to sync.
     *
     * A post that is saved or changed is queued to be written to the member's account, or taken away from
     * it when it is no longer public and published. A deleted post is queued for removal, and a deleted
     * account logs how many records could not be removed. The queue events `atmosphere/sync`,
     * `atmosphere/unsync`, `atmosphere/delete` and `atmosphere/backfill` do the writing, and one more event
     * retries removals the member's server refused. An import syncs nothing.
     */
    public function registerEventHooks()
    {
        $events = \Idno\Core\Idno::site()->events();

        // A post was saved for the first time, or changed: write it to the PDS, or take it away from there when it is no longer public and published
        // (via the queue)
        $saved = function (\Idno\Core\Event $event) {
            // An import brings in history, not news: nothing it imports is synced
            if (\Idno\Core\Idno::announcementsSuppressed()) {
                return;
            }
            $object = $event->data()['object'] ?? null;
            if ($action = self::sync()->actionFor($object)) {
                \Idno\Core\Idno::site()->queue()->enqueue('default', 'atmosphere/' . $action, ['object' => $object]);
                // What the post gives will change with no save (a protected place is told after a day): it is written again then. The queued
                // job reads the post afresh, so one deleted or hidden meanwhile is not written.
                if ($action === 'sync' && ($at = self::sync()->changesAt($object)) !== null) {
                    \Idno\Core\Idno::site()->queue()->enqueueLater('atmosphere/sync', ['object' => $object], $at - time() + 60);
                }
            }
        };
        $events->addListener('saved', $saved);
        $events->addListener('updated', function (\Idno\Core\Event $event) use ($saved) {
            // A like, a reply or a webmention changes nothing the record holds, nor does what the site keeps for itself (a link preview)
            if (empty($event->data()['annotations_only']) && empty($event->data()['local_only'])) {
                $saved($event);
            }
        });

        // A post is being deleted: delete its record (via the queue)
        $events->addListener('delete', function (\Idno\Core\Event $event) {
            // The account itself goes: what is still waiting to come off its PDS can no longer be tried, so the count is logged (nothing else)
            $account = $event->data()['object'] ?? null;
            if ($account instanceof User && ($waiting = Service\PendingRemovals::count($account)) > 0) {
                \Idno\Core\Idno::site()->logging()->warning('Atmosphere: an account was deleted with ' . $waiting . ' record(s) still waiting to be removed from its PDS');
            }
            // The posts of an account that is being deleted are not taken off its PDS one by one: the PDS is the member's own, and the connection
            // goes with the account
            if (\Idno\Core\Idno::announcementsSuppressed()) {
                return;
            }
            $object = $event->data()['object'] ?? null;
            if (self::sync()->shouldRemoveDeleted($object)) {
                \Idno\Core\Idno::site()->queue()->enqueue('default', 'atmosphere/delete', ['object' => $object]);
            }
        });

        // Queued: backfill one post
        $events->addListener('atmosphere/backfill', function (\Idno\Core\Event $event) {
            $id = $event->data()['entity_id'] ?? null;
            if (!is_string($id) || $id === '') {
                \Idno\Core\Idno::site()->logging()->warning('Atmosphere: Backfill event missing entity_id');

                return;
            }
            self::sync()->handleBackfill($id);
        });

        // Queued: write one post, or take one away that is no longer public and published
        foreach (['atmosphere/sync', 'atmosphere/unsync'] as $name) {
            $events->addListener($name, function (\Idno\Core\Event $event) {
                $object = $event->data()['object'] ?? null;
                if (!($object instanceof \Idno\Common\Entity)) {
                    \Idno\Core\Idno::site()->logging()->warning('Atmosphere: Sync event missing valid object');

                    return;
                }
                self::sync()->handleQueued($object);
            });
        }

        // Queued: try again to remove records from a member's account that it would not take away
        $events->addListener(Service\PendingRemovals::RETRY_EVENT, function (\Idno\Core\Event $event) {
            $id = $event->data()['member_id'] ?? null;
            if (is_string($id) && $id !== '' && self::sync()->enabled()) {
                \Idno\Core\Idno::container()->get(Service\PendingRemovals::class)->retryFor($id, self::sync()->liveCheck());
            }
        });

        // Queued: delete the record of a post that has been deleted
        $events->addListener('atmosphere/delete', function (\Idno\Core\Event $event) {
            $object = $event->data()['object'] ?? null;
            if (!($object instanceof \Idno\Common\Entity)) {
                \Idno\Core\Idno::site()->logging()->warning('Atmosphere: Delete event missing valid object');

                return;
            }
            self::sync()->remove($object, false);
        });
    }

    /**
     * The service that writes and removes the records of posts.
     */
    private static function sync(): EntitySync
    {
        return \Idno\Core\Idno::container()->get(EntitySync::class);
    }

    /**
     * Whether an administrator has turned syncing on for the site. A site that turned it on when the plugin was called StandardSiteSync
     * (the setting `standardsitesync_enabled`) still has it on until it is saved again under the new name.
     *
     * @return bool True when syncing is turned on for the site
     */
    public static function isEnabled(): bool
    {
        $config = \Idno\Core\Idno::site()->config();
        $enabled = $config->atmosphere_enabled;

        return !empty($enabled !== null ? $enabled : $config->standardsitesync_enabled);
    }

    /**
     * What a failure means for the member: that their connection is no longer accepted and they must connect again ("expired"), or that one
     * attempt failed ("failed"). The detail is the HTTP status of the PDS's answer and the name of its error when there was one, and nothing else the
     * server said.
     *
     * @param  \Throwable $e The exception a write to, or a removal from, the member's PDS failed with
     * @return array 'kind' ("expired" or "failed") and 'detail'
     */
    public static function describeFailure(\Throwable $e): array
    {
        $detail = '';
        $expired = in_array($e->getMessage(), ['No refresh token available', 'Not authenticated with AT Protocol PDS'], true);

        if ($e instanceof XrpcException) {
            $detail = trim($e->getStatus() . ' ' . $e->getErrorName());
            $expired = str_starts_with($e->getMessage(), 'Token refresh failed')
                || $e->getStatus() === 401
                || in_array(strtolower($e->getErrorName()), ['invalid_grant', 'invalid_token', 'invalidtoken', 'expiredtoken', 'authmissing'], true);
        }

        return ['kind' => $expired ? 'expired' : 'failed', 'detail' => $detail];
    }

    /**
     * The last failure to write to a member's PDS, if nothing has been written since.
     *
     * @return array|null 'kind' ("expired" or "failed"), 'detail' (text) and 'at' (when, seconds since the UNIX epoch)
     * @param User $user The member whose last failure is wanted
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
     *
     * @param User $user The member whose session is kept
     * @param ATProtoClient $client The client the write was made with, whose session is kept
     */
    public static function saveAfterSuccess(User $user, ATProtoClient $client): void
    {
        self::keepSession($user, $client, null);
    }

    /**
     * Keep what a sync learned (a refreshed token, a new nonce, the member's series record, the publication record as written) and whether the last write failed.
     *
     * A sync can run for a long time, and the member may have disconnected, or been banned, while it did. So the member is read again, and only these
     * fields are written onto what is stored now, and only while the member is still connected to the same account: a disconnect is never undone by a
     * sync that began before it, and nothing else of the member's record is written back. The tokens are written only if this client refreshed them or
     * the stored ones are still the ones it started with: another job may have refreshed them meanwhile, and an older refresh token written back would
     * end the connection.
     *
     * @param User          $worked  The member the sync worked for, whose series and publication records are kept
     * @param ATProtoClient|null $client The client the sync used, whose session is kept; null when the stored session is kept as it is
     * @param array|null    $failure The failure to note, or null when the write succeeded (the earlier failure is cleared)
     * @param \Closure|null $edit    Called with the member as stored now, to change what else of the plugin's own the caller keeps on them (the list of removals still to do)
     */
    public static function keepSession(User $worked, ?ATProtoClient $client, ?array $failure, ?\Closure $edit = null): void
    {
        $fresh = self::storedMember($worked);
        if ($fresh === null) {
            return;
        }
        $stored = self::getATProtoSessionForUser($fresh);
        $mine = $client !== null ? $client->getSession() : $stored;
        if (empty($stored['access_token']) || empty($stored['did']) || ($mine['did'] ?? null) !== $stored['did']) {
            return;
        }
        if ($client === null || $client->hasRefreshed() || self::sameTokens($stored, $client->startedWith())) {
            $fresh->standardsitesync_session = $mine;
        }
        $fresh->standardsitesync_failure = $failure;
        foreach (['uri', 'cid', 'hash'] as $field) {
            $fresh->{'standardsitesync_series_' . $field} = $worked->{'standardsitesync_series_' . $field};
        }
        $fresh->standardsitesync_publication_hash = $worked->standardsitesync_publication_hash;
        if ($edit !== null) {
            $edit($fresh);
        }
        $fresh->save(true);
    }

    /**
     * Whether a stored session holds the tokens a client started with.
     *
     * @param array $session The session stored on the member
     * @param array $tokens  'access_token' and 'refresh_token'
     * @return bool True when the stored access and refresh tokens are the ones given
     */
    private static function sameTokens(array $session, array $tokens): bool
    {
        return ($session['refresh_token'] ?? null) === $tokens['refresh_token'] && ($session['access_token'] ?? null) === $tokens['access_token'];
    }

    /**
     * The member as stored now, by record id (the queue's retry of a removal knows nobody else).
     *
     * @param string $id The member's record id
     * @return User|null The member as stored now; null when there is no such member
     */
    public static function storedMemberById(string $id): ?User
    {
        $db = \Idno\Core\Idno::site()->db();
        $before = $db->setIgnoreAccess(true);
        try {
            $fresh = User::getByID($id);
        } finally {
            $db->setIgnoreAccess($before);
        }

        return $fresh instanceof User ? $fresh : null;
    }

    /**
     * The member as stored now, whoever may see them (a sync acts for a member who may have been closed since).
     *
     * @param User $user The member as a request or job read them
     * @return User|null The member as stored now; null when there is no such member
     */
    public static function storedMember(User $user): ?User
    {
        $db = \Idno\Core\Idno::site()->db();
        $before = $db->setIgnoreAccess(true);
        try {
            $fresh = User::getByID((string) $user->getID());
        } finally {
            $db->setIgnoreAccess($before);
        }

        return $fresh instanceof User ? $fresh : null;
    }

    /**
     * A session message with a value that is not fixed text in it. Session messages are printed as markup, so a value from a
     * remote server, the request or an exception is escaped, and so is the text around it (a translator's string).
     *
     * @param string $format    fixed text with one %s
     * @param string $untrusted the value for it
     * @return string The message with the format and the value escaped, ready to print as markup
     */
    public static function sessionMessage(string $format, string $untrusted): string
    {
        return str_replace('%s', htmlspecialchars($untrusted, ENT_QUOTES), htmlspecialchars($format, ENT_QUOTES));
    }

    /**
     * Whether a member has asked for their status updates, videos, audio and photos to be posted to Bluesky as well. Nobody has unless they turned it on in
     * their settings.
     *
     * @param User $user The member asked about
     * @return bool True when the member turned posting to Bluesky on
     */
    public static function postsToBluesky(User $user): bool
    {
        return !empty($user->standardsitesync_bluesky);
    }

    /**
     * Get the stored AT Protocol session for a specific user.
     *
     * @param User $user The member whose session is wanted
     * @return array The member's stored session; empty when they have none
     */
    public static function getATProtoSessionForUser(User $user): array
    {
        return $user->standardsitesync_session ?? [];
    }

    /**
     * Save the AT Protocol session for a specific user.
     *
     * @param User $user The member the session is stored on
     * @param array $session The AT Protocol session to store
     */
    public static function saveATProtoSessionForUser(User $user, array $session): void
    {
        $user->standardsitesync_session = $session;
        $user->save();
    }

    /**
     * Put a connection on a member, or end it ($session is empty), onto the member as stored now and nothing else of them: the request that holds
     * the member may have been slow, and the member may have been banned or closed since it read them. A banned or closed member is not connected.
     *
     * @param User  $member  The member to connect, as the request read them
     * @param array $session The connection to store; empty to end it
     * @return bool Whether the member was saved
     */
    public static function storeConnection(User $member, array $session): bool
    {
        $fresh = self::storedMember($member);
        if ($fresh === null || $fresh->isBanned() || $fresh->isClosed()) {
            return false;
        }
        $fresh->standardsitesync_session = $session;
        $fresh->standardsitesync_failure = null;
        if ($session === []) {
            $fresh->standardsitesync_pending_removals = null;
        }

        return (bool) $fresh->save(true);
    }

    /**
     * Check if a user has an active AT Protocol connection.
     *
     * @param User $user The member asked about
     * @return bool True when the member's session has an access token and a DID
     */
    public static function isUserConnected(User $user): bool
    {
        $session = self::getATProtoSessionForUser($user);
        return !empty($session['access_token']) && !empty($session['did']);
    }

    /**
     * The icon next to the plugin in the admin sidebar (a Lucide icon name).
     *
     * @return string The Lucide icon name
     */
    function getAdminIcon()
    {
        return 'refresh-cw';
    }
}
