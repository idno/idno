<?php

namespace IdnoPlugins\ActivityPub;

use Idno\Common\Plugin;
use Idno\Entities\User;
use IdnoPlugins\ActivityPub\Entities\ActivityPubFollower;

/**
 * Federates a site's members with the fediverse (Mastodon and other servers that speak ActivityPub).
 *
 * With this plugin on, each member has an actor that people on other servers can follow, and their
 * public posts are delivered to those followers. Edits and deletions follow the post. Follow and Undo
 * activities from other servers are handled as they arrive, and a member's followers are stored as
 * `ActivityPubFollower` records.
 *
 * Deliveries go through the site's event queue: in the background when the site has the
 * asynchronous queue and its worker, and inside the request that caused them when it does not (see
 * `deliversInBackground()`). A private site does not federate at all (see `federates()`).
 */
class Main extends Plugin
{

    /**
     * Loads the plugin's translations from its `languages/` folder.
     */
    function registerTranslations()
    {
        \Idno\Core\Idno::site()->language()->register(new \Idno\Core\GetTextTranslation('activitypub', __DIR__ . '/languages/'));
    }

    /**
     * Reserves the addresses other servers use (inboxes, actors and their collections, the quote stamp, NodeInfo) and the administration page for this plugin's controllers, and adds the plugin to the admin menu.
     */
    function registerPages()
    {
        // A private site does not federate: every one of these addresses answers 404 there. Which it is is decided on each request. They are
        // open to the visitor of a private site only to be answered so: other servers do not log in, and the walled garden would answer them 403.
        $routes = \Idno\Core\Idno::site()->routes();

        // The inboxes, where other servers deliver; what other servers read: the actor and its collections (core's profile page has the actor
        // address too, which this plugin takes while it is enabled), the quote authorization stamp (FEP-044f: the address stamps had before is the
        // second), NodeInfo and the administration page
        foreach ([
            '/actor/([^\/]+)/inbox/?',
            '/inbox/?',
            '/actor/([^\/]+)/outbox/?',
            '/actor/([^\/]+)/followers/?',
            '/actor/([^\/]+)/following/?',
            '/actor/([^\/]+)/?',
            '/activitypub/quote-stamp/([A-Za-z0-9_-]+)/([A-Za-z0-9_-]+)/([0-9a-f]+)',
            '/activitypub/quote-stamp/?',
            '/.well-known/nodeinfo/?',
            '/nodeinfo/2\\.0/?',
            '/admin/activitypub/?',
        ] as $pattern) {
            $routes->reserveForController($pattern);
        }

        // Admin menu item
        \Idno\Core\Idno::site()->template()->extendTemplate('admin/menu/items', 'activitypub/admin/menu');
    }

    /**
     * Listens to the site's events to federate.
     *
     * A new member gets a key pair for signing deliveries. A post that is saved, updated or deleted is
     * delivered to the member's followers as a Create, Update or Delete, and so are the moderators'
     * takedowns and restorations. A closed account tells followers once that the actor is gone. Two queue
     * events, `activitypub/deliver` and `activitypub/deliver-signed`, make the deliveries themselves. An
     * import announces nothing.
     */
    function registerEventHooks()
    {

        // Nothing here depends on which event queue the site has: without the asynchronous
        // one the site federates all the same, and each delivery is made at once, inside the
        // request (see deliversInBackground()). Delivery::deliverToFollowers() logs that where
        // it happens; nothing is logged here, which runs for every request.

        // The inboxes take POSTs that have no form token: Http\InboxController declares what
        // authenticates them instead. Nothing here may mark a request as an API request: that
        // turns off the form token check for whichever page the request reaches, and ends the
        // session of a logged-in visitor.

        // -------------------------------------------------------
        // Eager key generation for new users
        // -------------------------------------------------------
        \Idno\Core\Idno::site()->events()->addListener('saved', function (\Idno\Core\Event $event) {

            $eventdata = $event->data();
            $object = $eventdata['object'];

            if ($object instanceof User && empty($object->publicKeyPem)) {
                $object->generateKeyPair();
                \Idno\Core\Idno::site()->logging()->debug('ActivityPub: Generated key pair for new user ' . $object->getHandle());
            }
        });

        // -------------------------------------------------------
        // Deliver Create activity when a new entity is first saved
        // -------------------------------------------------------
        \Idno\Core\Idno::site()->events()->addListener('saved', function (\Idno\Core\Event $event) {

            $eventdata = $event->data();
            $object = $eventdata['object'];

            // An import brings in history, not news: nothing it imports is federated
            if (\Idno\Core\Idno::announcementsSuppressed()) return;

            // Only a public, published post of a content type that is announced (and not a member, a follower, a queued event)
            if (!ActivityBuilder::isFederated($object)) return;
            if ($object->getPublishStatus() !== 'published') return;

            $user = $object->getOwner();
            if (!$user || !($user instanceof User)) return;

            try {
                $activity = ActivityBuilder::buildCreate($object);
                if ($activity === null) return;
                Delivery::deliverToFollowers($user, $activity);
            } catch (\Throwable $e) {
                \Idno\Core\Idno::site()->logging()->error('ActivityPub: Error building Create activity: ' . $e->getMessage());
            }
        });

        // -------------------------------------------------------
        // Deliver Update activity when an existing entity is updated
        // -------------------------------------------------------
        \Idno\Core\Idno::site()->events()->addListener('updated', function (\Idno\Core\Event $event) {

            $eventdata = $event->data();
            $object = $eventdata['object'];

            // An import brings in history, not news: nothing it imports is federated
            if (\Idno\Core\Idno::announcementsSuppressed()) return;

            // A like, a reply or a webmention is no change of the post (the activity does not carry them): followers are not told of an Update
            if (!empty($eventdata['annotations_only'])) return;

            if (!ActivityBuilder::isFederated($object)) return;
            if ($object->getPublishStatus() !== 'published') return;

            // The save that puts a post back from a takedown is announced by the restoration's Create (moderation/restore below), not by an Update of a post the servers deleted
            if ($object->takeRestoredNotSaved()) return;

            $user = $object->getOwner();
            if (!$user || !($user instanceof User)) return;

            try {
                $activity = ActivityBuilder::buildUpdate($object);
                if ($activity === null) return;
                Delivery::deliverToFollowers($user, $activity);
            } catch (\Throwable $e) {
                \Idno\Core\Idno::site()->logging()->error('ActivityPub: Error building Update activity: ' . $e->getMessage());
            }
        });

        // -------------------------------------------------------
        // Deliver Delete activity when an entity is about to be deleted
        // (We hook 'delete' not 'deleted' so we still have entity data)
        // -------------------------------------------------------
        \Idno\Core\Idno::site()->events()->addListener('delete', function (\Idno\Core\Event $event) {

            $eventdata = $event->data();
            $object = $eventdata['object'];

            // The posts of an account that is being deleted are not announced one by one: its followers are sent one Delete of the actor
            if (\Idno\Core\Idno::announcementsSuppressed()) return;

            if (!ActivityBuilder::isPost($object)) return;

            // A draft was never sent to anyone, so there is nothing to take back
            if (!self::shouldFederateDeletion($object)) return;

            $user = $object->getOwner();
            if (!$user || !($user instanceof User)) return;

            try {
                $activity = ActivityBuilder::buildDelete($object);
                if ($activity === null) return;
                Delivery::deliverToFollowers($user, $activity);
            } catch (\Exception $e) {
                \Idno\Core\Idno::site()->logging()->error('ActivityPub: Error building Delete activity: ' . $e->getMessage());
            }
        });

        // -------------------------------------------------------
        // Moderation: a post the moderators take down is deleted on other servers, and announced again when it is put back (the Moderation plugin
        // triggers moderation/takedown and moderation/restore with the post as `object`). Saving a post that is taken down delivers nothing: the
        // 'updated' listener above sends only what is published. The save that restores a post sends no Update; its Create is the announcement. A server that has deleted a post may still refuse it (Mastodon keeps a tombstone), so a restore may not reach it.
        // -------------------------------------------------------
        foreach (['moderation/takedown' => 'buildDelete', 'moderation/restore' => 'buildCreate'] as $moderationEvent => $builder) {
            \Idno\Core\Idno::site()->events()->addListener($moderationEvent, function (\Idno\Core\Event $event) use ($builder) {

                $object = $event->data()['object'] ?? null;
                if (!ActivityBuilder::isPost($object)) return;
                if (!$object->isPublic()) return;
                // Only a post that other servers have (or may have): a draft taken down, or put back as a draft, was never sent to anyone and is not now
                if (!self::wasPublished($object, $builder === 'buildCreate')) return;

                $user = $object->getOwner();
                if (!$user instanceof User) return;

                try {
                    $activity = ActivityBuilder::$builder($object);
                    if ($activity === null) return;
                    Delivery::deliverToFollowers($user, $activity);
                } catch (\Throwable $e) {
                    \Idno\Core\Idno::site()->logging()->error('ActivityPub: Error building moderation activity: ' . $e->getMessage());
                }
            });
        }

        // -------------------------------------------------------
        // An account that is being deleted: tell the followers' servers once that the actor is gone
        // (the account's posts are deleted without an activity each; see Delivery::announceActorDeleted())
        // -------------------------------------------------------
        \Idno\Core\Idno::site()->events()->addListener('account/closed', function (\Idno\Core\Event $event) {

            $object = $event->data()['object'] ?? null;
            if (!$object instanceof User) return;

            try {
                Delivery::announceActorDeleted($object);
            } catch (\Throwable $e) {
                \Idno\Core\Idno::site()->logging()->error('ActivityPub: Error telling followers an account was deleted: ' . get_class($e));
            }
        });

        // A body that was signed when it was queued (the Delete of an actor): it needs no user, so it runs as nobody
        \Idno\Core\Idno::site()->events()->addListener('activitypub/deliver-signed', function (\Idno\Core\Event $event) {

            $data = $event->data();
            if (empty($data['inbox']) || empty($data['body']) || empty($data['headers']) || !is_array($data['headers'])) {
                \Idno\Core\Idno::site()->logging()->warning('ActivityPub: Incomplete signed delivery event data');
                return;
            }

            Delivery::deliverSigned((string) $data['inbox'], (string) $data['body'], $data['headers']);
        });

        // -------------------------------------------------------
        // Handle queued delivery (dispatched by the async queue)
        // -------------------------------------------------------
        \Idno\Core\Idno::site()->events()->addListener('activitypub/deliver', function (\Idno\Core\Event $event) {

            $data = $event->data();

            // The member is named by record id
            $named = $data['user_id'] ?? '';
            if (!is_string($named) || $named === '' || empty($data['activity']) || empty($data['inbox'])) {
                \Idno\Core\Idno::site()->logging()->warning('ActivityPub: Incomplete delivery event data');
                return;
            }

            $user = User::getByID($named);
            if (!$user instanceof User) {
                \Idno\Core\Idno::site()->logging()->warning('ActivityPub: User not found for delivery: ' . preg_replace('/[^A-Za-z0-9\\-_.:\/]/', '?', substr($named, 0, 200)));
                return;
            }

            Delivery::deliver($user, $data['activity'], $data['inbox']);
        });
    }

    /**
     * Does this site federate? Not when it is private (the "walled_garden" setting): nothing its members post may leave it, and it does not say
     * who they are. Then there are no actors, outboxes, collections, inboxes or NodeInfo, no Follow is accepted and nothing is delivered. This is
     * asked on every request and every delivery, so making the site private or public again takes effect at once, with nothing saved again.
     */
    public static function federates(): bool
    {
        return \Idno\Core\Idno::site()->config()->isPublicSite();
    }

    /**
     * Are deliveries made in the background? Only with the asynchronous event queue
     * (event_queue = 'AsynchronousQueue' and its worker). A site without it federates all the
     * same, but its queue runs each event at once: every delivery to every follower's inbox is
     * made inside the request of the member who published, changed or deleted the post, who
     * waits for all of them. This decides nothing about WHETHER the site federates (that is
     * federates()); it is what the log and the administration page tell the administrator.
     */
    public static function deliversInBackground(): bool
    {
        return \Idno\Core\Idno::site()->queue()->isAsynchronous();
    }

    /**
     * Is this post one that other servers have, or may now have, because it is published? A post taken down is asked for the status it had before
     * (`$restored` false); a post put back is asked for the status it has now (`$restored` true), which is the one it had before it was taken down.
     */
    private static function wasPublished(\Idno\Common\Entity $object, bool $restored): bool
    {
        $status = $object->isModerated() && !$restored ? (string) $object->moderation_prior_status : (string) $object->getPublishStatus();
        if ($restored && $object->isModerated()) {
            return false; // still taken down: nothing is announced
        }

        return $status === '' || $status === 'published';
    }

    /**
     * Should followers be told that this post was deleted? Not when it was never published: a post whose publish status is set and
     * is not "published" (a draft, for example) has not been delivered to anyone. A post with no publish status counts as published.
     */
    public static function shouldFederateDeletion(\Idno\Common\Entity $object): bool
    {
        $status = $object->getPublishStatus();

        return empty($status) || $status === 'published';
    }

    /**
     * The icon next to the plugin in the admin sidebar (a Lucide icon name).
     */
    function getAdminIcon()
    {
        return 'globe';
    }
}
