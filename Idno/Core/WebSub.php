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
     * fields on members (`pubsub_pending`, `pubsub_self`, `pubsub_hub`).
     */
    class WebSub extends \Idno\Common\Component
    {

        /// The event that pings the site's hub (queued when a post is published) and that the
        /// callback triggers when a hub delivers something. Listeners registered under its
        /// earlier name still get it: see EventDispatcher::RENAMED.
        const PING_EVENT = 'websub/ping';

        /// The event the callback triggers when a hub delivers content for a subscription a member
        /// made. Its data are `subscriber` and `subscription` (members) and `data` (the body,
        /// as the hub sent it). It is separate from PING_EVENT, which is the site telling its own
        /// hub about a post: what a hub delivers is another server's content.
        const RECEIVED_EVENT = 'websub/received';

        /// The longest hub.challenge the callback repeats, in bytes: a hub's are short random strings.
        const MAX_CHALLENGE = 512;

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


        /**
         * Read the subscriptions a member is waiting for a hub to verify (`pubsub_pending`): an
         * object with the lists `subscribe` and `unsubscribe`. Whatever is stored (nothing, text,
         * the plain array an earlier release stored after a verification, an object of another
         * class) gives an object, and no class is made from stored text.
         *
         * @param  mixed $stored
         * @return \stdClass
         */
        static function readPending($stored)
        {
            if (is_string($stored) && $stored !== '') {
                $pending = @unserialize($stored, ['allowed_classes' => [\stdClass::class]]);
                if ($pending instanceof \stdClass) {
                    return $pending;
                }
            }

            return new \stdClass();
        }

        /**
         * Add an entry to one list of the pending subscriptions (once).
         *
         * @param \stdClass $pending
         * @param string    $mode  'subscribe' or 'unsubscribe'
         * @param string    $entry The subscription's uuid
         */
        static function addPending(\stdClass $pending, $mode, $entry)
        {
            if (!isset($pending->$mode) || !is_array($pending->$mode)) {
                $pending->$mode = array();
            }
            if (!in_array($entry, $pending->$mode, true)) {
                $pending->{$mode}[] = $entry;
            }
        }

        /**
         * Whether one of the entries is in the mode's list.
         *
         * @param  \stdClass $pending
         * @param  string    $mode
         * @param  array     $entries The ids a subscription is known by (uuid and id)
         * @return bool
         */
        static function isPending(\stdClass $pending, $mode, array $entries)
        {
            if (!isset($pending->$mode) || !is_array($pending->$mode)) {
                return false;
            }
            foreach ($pending->$mode as $entry) {
                if (is_string($entry) && in_array($entry, $entries, true)) {
                    return true;
                }
            }

            return false;
        }

        /**
         * Remove the entries from the mode's list, and leave the other list as it is.
         *
         * @param \stdClass $pending
         * @param string    $mode
         * @param array     $entries
         */
        static function removePending(\stdClass $pending, $mode, array $entries)
        {
            $list           = (isset($pending->$mode) && is_array($pending->$mode)) ? $pending->$mode : array();
            $pending->$mode = array_values(
                array_filter(
                    $list, function ($entry) use ($entries) {
                        return !in_array($entry, $entries, true);
                    }
                )
            );
        }

        /**
         * The secret the site gave a hub for a member's subscription, or '' when it gave none
         * (a subscription made before secrets were sent, or to a hub that is not https).
         *
         * @param  \Idno\Entities\User $subscriber
         * @param  \Idno\Entities\User $following
         * @return string
         */
        static function getSecret($subscriber, $following)
        {
            $secrets = $subscriber->pubsub_secrets;
            if (is_array($secrets) && isset($secrets[$following->getUUID()]) && is_string($secrets[$following->getUUID()])) {
                return $secrets[$following->getUUID()];
            }

            return '';
        }

        /**
         * Keep (or, with '', forget) the secret for a member's subscription. Does not save the member.
         *
         * @param \Idno\Entities\User $subscriber
         * @param \Idno\Entities\User $following
         * @param string              $secret
         */
        static function setSecret($subscriber, $following, $secret)
        {
            $secrets = $subscriber->pubsub_secrets;
            if (!is_array($secrets)) {
                $secrets = array();
            }
            if ($secret === '') {
                unset($secrets[$following->getUUID()]);
            } else {
                $secrets[$following->getUUID()] = $secret;
            }
            $subscriber->pubsub_secrets = $secrets;
        }

        /**
         * Whether a delivery's X-Hub-Signature header is the HMAC of its body with the secret,
         * by sha256, sha384 or sha512 (sha1 is not accepted).
         *
         * @param  string      $secret
         * @param  string      $body
         * @param  string|null $header
         * @return bool
         */
        static function isSignedWith($secret, $body, $header)
        {
            if (!is_string($header) || strpos($header, '=') === false) {
                return false;
            }
            list($method, $digest) = explode('=', $header, 2);
            $method = strtolower(trim($method));
            if (!in_array($method, array('sha256', 'sha384', 'sha512'), true)) {
                return false;
            }

            return hash_equals(hash_hmac($method, $body, $secret), strtolower(trim($digest)));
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
                    if ($object = $eventdata['object']) {
                        /* @var \Idno\Common\Entity $object */
                        if ($object->isPublic()) {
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

                    if (!empty(site()->config()->hub)) {
                        $eventdata = $event->data();
                        header('Link: <' . site()->config()->hub . '>; rel="hub"', false);
                        header('Link: <' . site()->template()->getCurrentURL() . '>; rel="self"', false);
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

                                $pending = self::readPending($user->pubsub_pending);
                                self::addPending($pending, 'subscribe', $following->getUUID());
                                $user->pubsub_pending = serialize($pending);

                                $following->pubsub_hub = $hubs[0];
                                $following->save();

                                $params = array(
                                    'hub.callback' => self::callbackUrl($user, $following), // Callback, unique to each subscriber
                                    'hub.mode'     => 'subscribe',
                                    'hub.verify'   => 'async', // Backwards compatibility with v0.3 hubs
                                    'hub.topic'    => $feed, // Subscribe to rss
                                );

                                // A secret lets the callback tell the hub's deliveries from anybody else's.
                                // It is only sent over https, and is never written to the log.
                                if (preg_match('#^https://#i', $following->pubsub_hub)) {
                                    $secret = bin2hex(random_bytes(32));
                                    self::setSecret($user, $following, $secret);
                                    $params['hub.secret'] = $secret;
                                } else {
                                    self::setSecret($user, $following, '');
                                }
                                $user->save();

                                $return = Webservice::safeSend('post', $following->pubsub_hub, $params);

                                Idno::site()->logging()->info("WebSub subscribed", ['response' => $return]);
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

                        // A person who was never subscribed to at a hub has nothing to cancel
                        if (empty($following->pubsub_hub) || empty($following->pubsub_self)) {
                            return;
                        }

                        $pending = self::readPending($user->pubsub_pending);
                        self::addPending($pending, 'unsubscribe', $following->getUUID());
                        $user->pubsub_pending = serialize($pending);
                        $user->save();

                        $return = Webservice::safeSend(
                            'post', $following->pubsub_hub, array(
                            'hub.callback' => self::callbackUrl($user, $following), // Callback, unique to each subscriber
                            'hub.mode'     => 'unsubscribe',
                            'hub.verify'   => 'async', // Backwards compatibility with v0.3 hubs
                            'hub.topic'    => $following->pubsub_self
                            )
                        );

                        Idno::site()->logging()->info("WebSub unsubscribed.", ['response' => $return]);
                    }
                }
            );
        }

        function registerPages()
        {
            // Create an endpoint for subscription pings
            Idno::site()->routes()->addRoute('/' . self::CALLBACK_PATH . ':id/:id/?', '\Idno\Pages\WebSub\Callback');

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
            // A private site tells no hub that something was posted on it: the addresses it
            // would send include the post's tags, and nobody could read the feeds anyway
            if (!Idno::site()->config()->isPublicSite()) {
                return false;
            }

            if ($hub = Idno::site()->config()->hub) {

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
