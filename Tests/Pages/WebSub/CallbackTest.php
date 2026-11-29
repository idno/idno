<?php

namespace Tests\Pages\WebSub {

    use Idno\Core\Idno;
    use Idno\Core\Webservice;
    use Idno\Core\WebSub;

    /**
     * A WebSub hub verifies a subscription by asking the callback to repeat the hub.challenge it
     * sends, and delivers a feed's content to the same address. The callback must answer a
     * verification only for what the site asked the hub for, answer it as plain text, and hand on
     * only deliveries for subscriptions a member made. No test here talks to a real hub.
     */
    class CallbackTest extends \Tests\IdnoTestCase
    {

        /// A challenge that would run a script if it were served as HTML
        const CHALLENGE = '<script>alert(document.domain)</script>';

        const TOPIC = 'http://example.com/feed';

        protected function setUp(): void
        {
            // The feed the site subscribed to, and no secret, hub or pending subscription
            $admin               = $this->admin();
            $admin->pubsub_self  = self::TOPIC;
            $admin->pubsub_hub   = 'http://hub.example.com/';
            $this->assertNotEmpty($admin->save(true));
            $user                  = $this->user();
            $user->pubsub_pending  = serialize(new \stdClass());
            $user->pubsub_secrets  = [];
            $user->following       = [];
            $this->assertNotEmpty($user->save(true));
        }

        protected function tearDown(): void
        {
            $user                 = $this->user();
            $user->pubsub_pending = serialize(new \stdClass());
            $user->pubsub_secrets = [];
            $user->following      = [];
            $user->save(true);
            $admin = $this->admin();
            $admin->pubsub_self = '';
            $admin->pubsub_hub  = '';
            $admin->save(true);
        }

        /**
         * Record what the test user is waiting for a hub to verify, by the ids given.
         */
        private function setPending($mode, array $entries)
        {
            $pending        = new \stdClass();
            $pending->$mode = $entries;
            $user           = $this->user();
            $user->pubsub_pending = serialize($pending);
            $this->assertNotEmpty($user->save(true), 'The subscriber should have been saved.');
        }

        /**
         * The pending subscriptions as stored now.
         */
        private function storedPending()
        {
            $fresh = \Idno\Entities\User::getByUUID($this->user()->getUUID());

            return WebSub::readPending($fresh->pubsub_pending);
        }

        /**
         * Ask the callback to verify, as a hub (or a link in a browser) would.
         */
        private function requestVerification(array $fields = [], $subscriber = null, $subscription = null)
        {
            $fields += ['hub.mode' => 'subscribe', 'hub.topic' => self::TOPIC, 'hub.challenge' => self::CHALLENGE];
            $url = Idno::site()->config()->getDisplayURL()
                . 'pubsub/callback/' . ($subscriber ?: $this->user()->getID()) . '/' . ($subscription ?: $this->admin()->getID())
                . '?' . http_build_query($fields);

            return Webservice::get($url);
        }

        private function headerValues($result, $name)
        {
            preg_match_all('/^' . preg_quote($name, '/') . ':\s*(.*?)\s*$/mi', (string) $result['header'], $matches);

            return $matches[1];
        }

        public function testChallengeIsRepeatedAsPlainText()
        {
            $this->setPending('subscribe', [$this->admin()->getUUID()]);

            $result = $this->requestVerification();

            $this->assertEquals(200, $result['response'], 'A pending subscription should be verified. If this is failing, you may need to set IDNO_DOMAIN.');
            $this->assertSame(self::CHALLENGE, $result['content'], 'The hub expects the challenge back, unchanged and with nothing around it.');

            $contentTypes = $this->headerValues($result, 'Content-Type');
            $this->assertCount(1, $contentTypes, 'The response should have one content type.');
            $this->assertMatchesRegularExpression('#^text/plain\s*(;|$)#i', $contentTypes[0], 'The challenge should be served as plain text, not as HTML.');

            $this->assertSame(['nosniff'], array_map('strtolower', $this->headerValues($result, 'X-Content-Type-Options')), 'Browsers should be told not to guess another content type.');
        }

        public function testChallengeIsNotRepeatedWhenNothingIsPending()
        {
            $result = $this->requestVerification();

            $this->assertEquals(403, $result['response'], 'A subscription that was not asked for should be refused.');
            $this->assertStringNotContainsString('<script>alert', (string) $result['content'], 'The page that refuses the request should not repeat the challenge.');
        }

        /**
         * A member who followed someone could never follow anyone again: the verified list was
         * stored as a plain array, and the next follow failed reading it as an object.
         */
        public function testVerifyingLeavesTheOtherEntriesAndAWorkingList()
        {
            $this->setPending('subscribe', [$this->admin()->getUUID(), 'http://other.example/profile/x']);

            $this->assertEquals(200, $this->requestVerification()['response']);

            $pending = $this->storedPending();
            $this->assertSame(['http://other.example/profile/x'], $pending->subscribe, 'Only the verified subscription should leave the list.');

            // The next follow adds to the list as it is read back
            WebSub::addPending($pending, 'subscribe', 'http://third.example/profile/y');
            $this->assertCount(2, $pending->subscribe);
        }

        public function testVerifiedSubscriptionCannotBeVerifiedTwice()
        {
            $this->setPending('subscribe', [$this->admin()->getUUID()]);

            $this->assertEquals(200, $this->requestVerification()['response']);
            $this->assertEquals(403, $this->requestVerification()['response'], 'A hub replaying a verification should be refused.');
        }

        /**
         * Unfollowing never completed: the callback looked for the subscription's uuid in a list
         * that was written with its id.
         */
        public function testUnsubscriptionIsVerifiedByUuidOrId()
        {
            $this->setPending('unsubscribe', [$this->admin()->getUUID()]);
            $this->assertEquals(200, $this->requestVerification(['hub.mode' => 'unsubscribe'])['response']);

            $this->setPending('unsubscribe', [(string) $this->admin()->getID()]);
            $this->assertEquals(200, $this->requestVerification(['hub.mode' => 'unsubscribe'])['response']);
            $this->assertSame([], $this->storedPending()->unsubscribe);
        }

        public function testVerificationIsRefusedForTheWrongModeOrTopicOrAnOversizedChallenge()
        {
            $this->setPending('subscribe', [$this->admin()->getUUID()]);

            $this->assertEquals(403, $this->requestVerification(['hub.mode' => 'unsubscribe'])['response'], 'The mode must be one the site asked for.');
            $this->assertEquals(403, $this->requestVerification(['hub.mode' => 'publish'])['response'], 'Only subscribe and unsubscribe are verified.');
            $this->assertEquals(403, $this->requestVerification(['hub.topic' => 'http://elsewhere.example/feed'])['response'], 'The topic must be the one the site subscribed to.');
            $this->assertEquals(403, $this->requestVerification(['hub.topic' => ''])['response']);
            $this->assertEquals(403, $this->requestVerification(['hub.challenge' => str_repeat('a', WebSub::MAX_CHALLENGE + 1)])['response'], 'A challenge is short.');
            $this->assertEquals(403, $this->requestVerification(['hub.mode' => ['subscribe']])['response'], 'A mode that is no text is refused, not an error.');

            $this->assertSame([$this->admin()->getUUID()], $this->storedPending()->subscribe, 'Nothing refused should use up the pending subscription.');
        }

        public function testUnknownPartiesGetTheGonePageNotAnError()
        {
            $this->assertEquals(410, $this->requestVerification([], 'nosuchmember', $this->admin()->getID())['response']);
            $this->assertEquals(410, $this->requestVerification([], $this->user()->getID(), 'nosuchentity')['response']);
        }

        public function testDeliveryIsRefusedUnlessTheMemberFollowsASubscriptionWithAHub()
        {
            $url = Idno::site()->config()->getDisplayURL() . 'pubsub/callback/' . $this->user()->getID() . '/' . $this->admin()->getID();

            $result = Webservice::post($url, 'hello');
            $this->assertEquals(410, $result['response'], 'A stranger posting to the address of a member who follows nobody should be refused.');

            // Following, but the subscription has no hub
            $user = $this->user();
            $user->following = [$this->admin()->getUUID() => ['name' => 'x']];
            $user->save(true);
            $admin = $this->admin();
            $admin->pubsub_hub = '';
            $admin->save(true);
            $this->assertEquals(410, Webservice::post($url, 'hello')['response']);
        }

        /**
         * What a hub delivers is another server's content: it reaches listeners of its own
         * event, and never the event the site uses to ping its own hub.
         */
        public function testDeliveryIsHandedToTheReceivedEventAndNotThePingEvent()
        {
            $received = [];
            $pinged   = 0;
            Idno::site()->events()->addListener(WebSub::RECEIVED_EVENT, function ($event) use (&$received) {
                $received[] = $event->data();
            });
            Idno::site()->events()->addListener(WebSub::PING_EVENT, function ($event) use (&$pinged) {
                $pinged++;
            });

            $page = new \Idno\Pages\WebSub\Callback();
            $this->assertTrue($page->deliver($this->user(), $this->admin(), "  <feed/>\n", null));

            $this->assertCount(1, $received);
            $this->assertSame('<feed/>', $received[0]['data']);
            $this->assertSame(0, $pinged, 'A delivery should not make the site ping its own hub.');
        }

        /**
         * A delivery for a subscription made with a secret counts only when the hub signed it.
         */
        public function testSignedDeliveriesCountWhenTheSubscriptionHasASecret()
        {
            $user = $this->user();
            WebSub::setSecret($user, $this->admin(), 's3cret');
            $received = 0;
            Idno::site()->events()->addListener(WebSub::RECEIVED_EVENT, function ($event) use (&$received) {
                $received++;
            });
            $page = new \Idno\Pages\WebSub\Callback();
            $body = '<feed>x</feed>';

            $this->assertFalse($page->deliver($user, $this->admin(), $body, null), 'No signature.');
            $this->assertFalse($page->deliver($user, $this->admin(), $body, 'sha256=' . hash_hmac('sha256', $body, 'wrong')), 'Wrong secret.');
            $this->assertFalse($page->deliver($user, $this->admin(), $body, 'sha1=' . hash_hmac('sha1', $body, 's3cret')), 'sha1 is not accepted.');
            $this->assertSame(0, $received);

            foreach (['sha256', 'sha384', 'sha512'] as $method) {
                $this->assertTrue($page->deliver($user, $this->admin(), $body, $method . '=' . hash_hmac($method, $body, 's3cret')), $method);
            }
            $this->assertSame(3, $received);
        }

        /**
         * Whatever an earlier release left in pubsub_pending, the next follow can add to it.
         */
        public function testPendingListReadsEveryStoredShape()
        {
            $shapes = ['nothing' => null, 'empty text' => '', 'text' => 'junk', 'a plain array' => serialize(['a', 'b']),
                'another class' => serialize(new \ArrayObject([1])), 'an object' => serialize((object) ['subscribe' => ['a']])];
            foreach ($shapes as $name => $stored) {
                $pending = WebSub::readPending($stored);
                $this->assertInstanceOf(\stdClass::class, $pending, $name);
                WebSub::addPending($pending, 'subscribe', 'c');
                WebSub::addPending($pending, 'unsubscribe', 'd');
                $this->assertContains('c', $pending->subscribe, $name);
                $this->assertSame(['d'], $pending->unsubscribe, $name);
            }
        }

    }

}
