<?php

    /**
     * WebSub: tells the site's hub when something is published, and subscribes to the hubs
     * of the people a member follows
     *
     * @package    idno
     * @subpackage core
     */

namespace Idno\Core {

    use Idno\Common\Entity;

    /**
     * The protocol is WebSub (W3C). The names that were given out or stored while it was still
     * called by its earlier name are kept: the callback address, which hubs hold, and the
     * fields on members (`pubsub_pending`, `pubsub_self`, `pubsub_hub`, `pubsub_secrets`).
     */
    class WebSub extends \Idno\Common\Component
    {

        /// The event that pings the site's hub (queued when a post is published). Listeners
        /// registered under its earlier name still get it: see EventDispatcher::RENAMED.
        const PING_EVENT = 'websub/ping';

        /// Where hubs call back, under the site's address, followed by the ids of the
        /// subscriber and of the member subscribed to. Hubs hold this address for every
        /// subscription already made, so it does not change with the protocol's name.
        const CALLBACK_PATH = 'pubsub/callback/';

        /**
         * The address a hub calls back for one member's subscription to another.
         *
         * @param  \Idno\Entities\User $subscriber
         * @param  \Idno\Entities\User $following
         * @return string
         */
        static function callbackUrl($subscriber, $following)
        {
            return Idno::site()->config()->url . self::CALLBACK_PATH . $subscriber->getID() . '/' . $following->getID();
        }

        function init()
        {

        }

        function registerEventHooks()
        {

            // Hook into the "published" event to inform the WebSub hub when an entity is published
            Idno::site()->events()->addListener(
                'published', function (Event $event) {
                    $eventdata = $event->data();
                    if (Idno::announcementsSuppressed()) {
                        return; // An import brings in history, not news
                    }
                    if ($object = $eventdata['object']) {
                        /* @var \Idno\Common\Entity $object */
                        if ($object->isPublic() && Idno::site()->config()->isPublicSite()) {
                            Idno::site()->queue()->enqueue('default', self::PING_EVENT, $eventdata);
                        }
                    }
                }
            );

            Idno::site()->events()->addListener(
                self::PING_EVENT, function (Event $event) {
                    $eventdata = $event->data();
                    $object    = $eventdata['object'] ?? null;
                    $result    = self::publish($object);
                    $event->setResponse($result);
                }
            );

            // Add the hub headers to the top of the page
            Idno::site()->events()->addListener(
                'page/head', function (Event $event) {

                    // A hub stored before the settings checked it may hold what a header cannot: it is not advertised
                    $hub = site()->config()->getHub();
                    if ($hub !== '') {
                        $eventdata = $event->data();
                        header('Link: <' . $hub . '>; rel="hub"', false);
                        $self = site()->template()->getCurrentURL();
                        // The WebSub callback is asked with a challenge in its query, which is answered once and is no part of the page's address
                        $page = Idno::site()->currentPage();
                        if (is_object($page) && method_exists($page, 'pageClassName') && $page->pageClassName() === 'Idno\\Pages\\WebSub\\Callback') {
                            $self = strtok($self, '?');
                        }
                        header('Link: <' . $self . '>; rel="self"', false);
                    }

                }
            );

            // When we follow a user, try and subscribe to their hub
            Idno::site()->events()->addListener(
                'follow', function (Event $event) {

                    $eventdata = $event->data();
                    $user      = $eventdata['user'];
                    $eventdata = $event->data();
                    $following = $eventdata['following'];

                    if (($user instanceof \Idno\Entities\User) && ($following instanceof \Idno\Entities\User)) {

                        $url = $following->getURL();

                        // Find self reference from profile url
                        if ($feed = $this->findSelf($url)) {
                            $following->pubsub_self = $feed;

                            if ($hubs = $this->discoverHubs($url)) {

                                // The pending list is read by the one rule (an earlier release left lists of other shapes) and the entry is dated: it expires
                                $pending = \Idno\Http\Controller\WebSub\PendingList::read($user->pubsub_pending);
                                \Idno\Http\Controller\WebSub\PendingList::add($pending, 'subscribe', (string) $following->getID(), time());
                                $user->pubsub_pending = serialize($pending);

                                $request = array(
                                    'hub.callback' => self::callbackUrl($user, $following), // Callback, unique to each subscriber
                                    'hub.mode'     => 'subscribe',
                                    'hub.verify'   => 'async', // Backwards compatibility with v0.3 hubs
                                    'hub.topic'    => $feed, // Subscribe to rss
                                );
                                // A hub signs what it delivers with the secret it is given (WebSub: only over https, never over plain http). The secret
                                // is kept on the subscriber, by the subscription, and is never logged or printed. A hub that is no longer https (the
                                // followed site changed it) is given none, and the secret kept for this subscription goes: it would only make every
                                // delivery fail its signature
                                $kept    = is_array($user->pubsub_secrets) ? $user->pubsub_secrets : array();
                                $secrets = $kept;
                                $secret  = null;
                                if (\Idno\Http\Controller\WebSub\WebSubCallbacks::secretIsSentTo($hubs[0])) {
                                    $secret = bin2hex(random_bytes(32));
                                    $secrets[$following->getID()] = $secret;
                                    $request['hub.secret'] = $secret;
                                } else {
                                    unset($secrets[$following->getID()]);
                                }
                                if ($secrets !== $kept) {
                                    $user->pubsub_secrets = $secrets;
                                }
                                $user->save();

                                $following->pubsub_hub = $hubs[0];
                                $following->save();

                                // A request with a secret in it is sent where it was asked to be and nowhere else: an answer that is a redirect (a 307 or
                                // 308 would send the secret again, to whatever address it names, over plain http if it says so) is a subscription that
                                // was not made, and its secret goes
                                if ($secret !== null) {
                                    $return = Webservice::safeSendWithoutRedirects('post', $following->pubsub_hub, $request);
                                    if (in_array($return['response'] ?? 0, array(301, 302, 303, 307, 308), true)) {
                                        // (the hub is not asked again at the address it names, even if that is https too: the owner is told, and the hub's
                                        // settings, or the followed site's, are the thing to put right. Nothing waits for a verification that cannot come.)
                                        unset($secrets[$following->getID()]);
                                        $user->pubsub_secrets = $secrets;
                                        \Idno\Http\Controller\WebSub\PendingList::remove($pending, 'subscribe', array((string) $following->getID()));
                                        $user->pubsub_pending = serialize($pending);
                                        $user->save();
                                        Idno::site()->logging()->warning("WebSub subscription was not made: the hub answered with a redirect, which a subscription that carries a secret does not follow", ['response' => (int) $return['response']]);

                                        return;
                                    }
                                } else {
                                    $return = Webservice::safeSend('post', $following->pubsub_hub, $request);
                                }

                                Idno::site()->logging()->info("WebSub subscribed", ['response' => $return['response'] ?? 0]);
                            } else {
                                Idno::site()->logging()->info("WebSub: No hubs found");
                            }
                        }
                    }
                }
            );

            // Send unfollow notification to their hub
            Idno::site()->events()->addListener(
                'unfollow', function (Event $event) {

                    $eventdata = $event->data();
                    $user      = $eventdata['user'];
                    $eventdata = $event->data();
                    $following = $eventdata['following'];

                    if (($user instanceof \Idno\Entities\User) && ($following instanceof \Idno\Entities\User)) {

                        $url = $following->getURL();

                        $pending = \Idno\Http\Controller\WebSub\PendingList::read($user->pubsub_pending);
                        \Idno\Http\Controller\WebSub\PendingList::add($pending, 'unsubscribe', (string) $following->getID(), time());
                        $user->pubsub_pending   = serialize($pending);
                        $user->save();

                        $return = Webservice::safeSend(
                            'post', $following->pubsub_hub, array(
                            'hub.callback' => self::callbackUrl($user, $following), // Callback, unique to each subscriber
                            'hub.mode'     => 'unsubscribe',
                            'hub.verify'   => 'async', // Backwards compatibility with v0.3 hubs
                            'hub.topic'    => $following->pubsub_self
                            )
                        );

                        Idno::site()->logging()->info("WebSub unsubscribed.", ['response' => $return['response'] ?? 0]);
                    }
                }
            );
        }

        function registerPages()
        {
            // Create an endpoint for subscription pings
            Idno::site()->routes()->addRoute('/' . self::CALLBACK_PATH . ':id/:id/?', \Idno\Legacy\ControllerRoute::class);

        }

        /**
         * Find all hub urls for a given url, by looking at its feeds.
         *
         * @param $url  the URL of the page to check
         * @param $page optionally, the contents of the page at $url
         * @todo  replace this with xpath.
         */
        protected function discoverHubs($url, $page = '')
        {

            $hubs = array();

            // Get page, if necessary
            if (empty($page)) {
                $page = Webservice::safeFileGetContents($url);
            }

            // Find the feed in page
            $feed = $this->findFeed($url, $page);

            // See if we have a hub link in the main page
            if (preg_match_all('/<link href=["\']{1}([^"]+)["\']{1} rel=["\']{1}hub["\']{1}[\s]*\/?>/i', $page, $match)) {
                $hubs = array_merge($match[1]);
            }
            if (preg_match_all('/<link rel=["\']{1}hub["\']{1} href=["\']{1}([^"]+)["\']{1}[\s]*\/?>/i', $page, $match)) {
                $hubs = array_merge($match[1]);
            }

            if ($feed) {

                $page = Webservice::safeFileGetContents($feed);

                // We may be looking on a feed
                if (preg_match_all('/<atom:link href=["\']{1}([^"]+)["\']{1} rel=["\']{1}hub["\']{1}[\s]*\/?>/i', $page, $match)) {
                    $hubs = array_merge($match[1]);
                }
                if (preg_match_all('/<atom:link rel=["\']{1}hub["\']{1} href=["\']{1}([^"]+)["\']{1}[\s]*\/?>/i', $page, $match)) {
                    $hubs = array_merge($match[1]);
                }
            }

            if (count($hubs)) {
                return $hubs;
            }

            return false;
        }

        /**
         * Find the (first) feed on a given URL.
         *
         * @param  type $url
         * @return type
         */
        protected function findFeed($url, $data = null)
        {
            $feed = null;

            if (!$data) {
                $data = Webservice::safeFileGetContents($url);
            }

            // search for all 'RSS Feed' declarations
            if (preg_match_all('#<link[^>]+type="application/rss\+xml"[^>]*>#is', $data, $rawMatches)) {

                if (preg_match('#href="([^"]+)"#i', $rawMatches[0][0], $rawUrl)) {
                    $feed = $rawUrl[1];
                }

            }

            if (empty($feed)) {
                if (preg_match_all('#<link[^>]+type="application/atom\+xml"[^>]*>#is', $data, $rawMatches)) {

                    if (preg_match('#href="([^"]+)"#i', $rawMatches[0][0], $rawUrl)) {
                        $feed = $rawUrl[1];
                    }

                }
            }

            return $feed;
        }

        /**
         * Find the self resource.
         * This method will find a link self on a feed, finding the feed first
         *
         * @param type $url
         */
        protected function findSelf($url)
        {

            $self = null;
            $feed = null;

            // Find RSS
            $feed = $this->findFeed($url);

            // Find self
            if ($feed) {
                $data = Webservice::safeFileGetContents($feed);

                if (preg_match('/<atom:link[^>]+href="([^"]+)"[^>]*rel="self"[^>]*>/i', $data, $match)) {
                    $self = $match[1];
                }
                if (preg_match('/<atom:link[^>]+rel="self"[^>]*href="([^"]+)"[^>]*>/i', $data, $match)) {
                    $self = $match[1];
                }
            }

            return $self;
        }

        /**
         * If this Idno installation has a WebSub hub, send a publish notification to the hub
         *
         * @param  \Idno\Common\Entity $object
         * @return array
         */
        static function publish($object)
        {
            // A private site tells no hub that something was posted on it, whenever the ping was queued: the addresses it
            // would send include the post's tags, and nobody could read the feeds anyway
            if (!Idno::site()->config()->isPublicSite()) {
                return false;
            }

            if ($hub = Idno::site()->config()->getHub()) {

                $base   = Idno::site()->config()->getDisplayURL();
                $feeds  = array();

                // Check to make sure there's an entity
                if (!($object instanceof Entity)) {
                    return false;
                }

                // homepage feed
                $homepage_types   = Idno::site()->config()->getHomepageContentTypes();
                $type_in_homepage = false;
                if ($object instanceof Entity) {
                    if ($object->getContentType() && in_array($object->getContentType()->getEntityClass(), $homepage_types)) {
                        $type_in_homepage = true;
                    }
                }
                if (empty($homepage_types) || $type_in_homepage) {
                    $feeds[] = $base;
                }

                // type-specific feeds
                if ($object instanceof Entity) {
                    $feeds[] = $base . 'content/' . $object->getContentTypeCategorySlug() . '/';
                }
                $feeds[] = $base . 'content/all/';

                // tag feeds
                foreach ($object->getTags() as $tag) {
                    $feeds[] = $base . 'tag/' . $tag;
                }

                if (!empty($feeds)) {
                    // encode the feeds and their RSS counterparts
                    $encurls = array();
                    foreach ($feeds as $feed) {
                        $encurls[] = urlencode($feed);
                        $encurls[] = urlencode(
                            Idno::site()->template()->getURLWithVar('_t', 'rss', $feed)
                        );
                    }

                    $formdata = 'hub.mode=publish&hub.url=' . implode(',', $encurls);
                    Idno::site()->logging()->info('Pinging ' . $hub . ' with data ' . $formdata);
                    Webservice::post(
                        $hub, $formdata, array(
                        'Content-Type' => 'application/x-www-form-urlencoded')
                    );
                }

                return true;
            }

            return false;
        }

    }

    // The class's name before the protocol was renamed. Deprecated: use \Idno\Core\WebSub.
    class_alias('Idno\\Core\\WebSub', 'Idno\\Core\\PubSubHubbub');

}
