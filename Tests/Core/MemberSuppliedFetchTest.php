<?php

namespace Tests\Core {

    use Idno\Core\Event;
    use Idno\Core\Idno;
    use Idno\Core\Webmention;
    use Idno\Core\Webservice;

    /**
     * A member who is signed in, or a feed they follow, can name an address for the site to
     * fetch (a person to follow, a page to reply to or bookmark, a hub). Each of those fetches
     * goes through Webservice::safeSend(), so none of them can be made to read the site's own
     * machine or private network, by naming an address there or by redirecting to one.
     *
     * The "public" server is a local one reached through the proxy_string setting, at an address
     * in 203.0.113.0/24 (see \Tests\LocalHttpServer).
     */
    class MemberSuppliedFetchTest extends \Tests\OutboundHttpTestCase
    {

        /// An address on this machine, which the server must refuse to fetch
        private function loopback($path = '/person')
        {
            return static::$server->url($path);
        }

        /// A redirect from a public address to one on this machine
        private function redirectToLoopback($path = '/person')
        {
            return 'http://203.0.113.10/redirect?to=' . urlencode($this->loopback($path));
        }

        /// The redirect from the public address was requested, and the local address it named was not
        private function assertOnlyTheFirstHopWasRequested()
        {
            $this->assertSame(['GET ' . $this->redirectToLoopback()], array_values(array_unique(static::$server->requests())));
        }

        private function assertNothingWasRequested()
        {
            $this->assertSame([], static::$server->requests(), 'The address must not be requested.');
        }

        // Pages that member-supplied fetches (the share page, the follow bookmarklet) use

        public function testSafeFileGetContentsRefusesALocalAddressAndRedirectsToOne()
        {
            $this->useLocalServerAsProxy();

            $this->assertFalse(Webservice::safeFileGetContents($this->loopback()));
            $this->assertFalse(Webservice::safeFileGetContents($this->redirectToLoopback()));
            $this->assertOnlyTheFirstHopWasRequested();
        }

        public function testSafeFileGetContentsReadsAPublicPage()
        {
            $this->useLocalServerAsProxy();

            $this->assertStringContainsString('Fixture Person', Webservice::safeFileGetContents('http://203.0.113.10/person'));
        }

        // A bookmark's title

        public function testBookmarkTitleIsNotReadFromALocalAddress()
        {
            $this->useLocalServerAsProxy();
            $like = new \IdnoPlugins\Like\Like();

            $this->assertSame('', $like->getTitleFromURL($this->loopback()));
            $this->assertSame('', $like->getTitleFromURL($this->redirectToLoopback()));
            $this->assertOnlyTheFirstHopWasRequested();
        }

        public function testBookmarkTitleIsReadFromAPublicPage()
        {
            $this->useLocalServerAsProxy();

            $this->assertSame('Fixture Person', (new \IdnoPlugins\Like\Like())->getTitleFromURL('http://203.0.113.10/person'));
        }

        // Replying to a page, and a person's icon

        public function testSyndicatedReplyTargetsAreNotFetchedFromALocalAddress()
        {
            $this->useLocalServerAsProxy();

            $this->assertSame([], Webmention::addSyndicatedReplyTargets($this->loopback()));
            $this->assertSame([], Webmention::addSyndicatedReplyTargets($this->redirectToLoopback()));
            $this->assertOnlyTheFirstHopWasRequested();
        }

        public function testIconIsNotFetchedFromALocalAddress()
        {
            $this->useLocalServerAsProxy();

            $this->assertEmpty(Webmention::getIconFromURL($this->loopback()));
            $this->assertNothingWasRequested();
        }

        // Following a person: the person's page, their feed, and the hub the feed names

        private function follow($url, $event = 'follow', $hub = null)
        {
            $user = new class extends \Idno\Entities\User {
                public function save($overrideAccess = false)
                {
                    return true;
                }
            };
            $person = new class extends \Idno\Entities\RemoteUser {
                public function save($overrideAccess = true)
                {
                    return true;
                }
            };
            $person->url = $url;
            $person->pubsub_self = 'http://203.0.113.10/person/feed';
            if ($hub !== null) {
                $person->pubsub_hub = $hub;
            }
            $user->pubsub_pending = serialize((object) ['subscribe' => []]);

            // A running site has WebSub's listeners already (start.php); add them if it has not
            $symfony = (new \ReflectionProperty(\Idno\Core\EventDispatcher::class, 'dispatcher'))->getValue(Idno::site()->events());
            if (!$symfony->hasListeners($event)) {
                (new \ReflectionClass(\Idno\Core\WebSub::class))->newInstanceWithoutConstructor()->registerEventHooks();
            }

            Idno::site()->events()->dispatch($event, new Event(['user' => $user, 'following' => $person]));

            return $person;
        }

        public function testFollowingAPersonAtALocalAddressRequestsNothing()
        {
            $this->useLocalServerAsProxy();

            $this->follow($this->loopback());
            $this->follow($this->redirectToLoopback());

            $this->assertOnlyTheFirstHopWasRequested();
        }

        public function testFollowingAPublicPersonSubscribesAtTheirHub()
        {
            $this->useLocalServerAsProxy();

            $person = $this->follow('http://203.0.113.10/person');

            $this->assertContains('GET http://203.0.113.10/person/feed', static::$server->requests());
            $this->assertContains('POST http://203.0.113.10/hub', static::$server->requests());
            $this->assertSame('http://203.0.113.10/hub', $person->pubsub_hub);
        }

        public function testUnfollowingDoesNotRequestAHubOnALocalAddress()
        {
            $this->useLocalServerAsProxy();

            $this->follow('http://203.0.113.10/person', 'unfollow', $this->loopback('/hub'));

            $this->assertNothingWasRequested();
        }

        public function testUnfollowingAsksAPublicHub()
        {
            $this->useLocalServerAsProxy();

            $this->follow('http://203.0.113.10/person', 'unfollow', 'http://203.0.113.10/hub');

            $this->assertSame(['POST http://203.0.113.10/hub'], static::$server->requests());
        }

    }

}
