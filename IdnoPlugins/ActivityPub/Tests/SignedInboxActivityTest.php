<?php

namespace IdnoPlugins\ActivityPub\Tests {

    use IdnoPlugins\ActivityPub\ActivityHandler;
    use IdnoPlugins\ActivityPub\Entities\ActivityPubFollower;
    use IdnoPlugins\ActivityPub\HTTPSignature;

    /**
     * What the inbox pages do with a POST: an activity is taken on the strength of its HTTP
     * signature, checked against the key its actor publishes, and of nothing else. No form
     * token and no session is involved.
     *
     * The web server cannot be pointed at a remote actor, so this calls the handler
     * that both inbox pages hand the request to, or hands the request to the kernel in this
     * process, with the remote client answering for the actor (ServesTestActor).
     * InboxRequestTest checks over HTTP that a POST without a form token reaches it.
     */
    class SignedInboxActivityTest extends \Tests\IdnoTestCase
    {
        use ServesTestActor;
        use InboxRequests;

        private static $publicKey;

        public static function setUpBeforeClass(): void
        {
            parent::setUpBeforeClass();
            static::$publicKey = self::makeActorKey();
        }

        protected function setUp(): void
        {
            parent::setUp();
            $this->serveActor(static::$publicKey);
        }

        protected function tearDown(): void
        {
            $this->stopServingActor();
            parent::tearDown();
        }

        public function testSignedActivityIsAccepted()
        {
            [$body, $headers] = $this->signedActivity('/actor/someone/inbox');

            $result = ActivityHandler::handle(self::inboxRequest('POST', '/actor/someone/inbox', $headers, $body), 'someone');

            $this->assertEquals(200, $result['status'], 'An activity signed by its actor should be accepted.');
            $this->assertSame(['GET ' . self::$actor], $this->remoteRequests, "The actor's key should have been fetched.");
        }

        public function testSignedActivityIsAcceptedByTheSharedInbox()
        {
            [$body, $headers] = $this->signedActivity('/inbox');

            $result = ActivityHandler::handle(self::inboxRequest('POST', '/inbox', $headers, $body));

            $this->assertEquals(200, $result['status'], 'An activity signed by its actor should be accepted.');
        }

        public function testActivityWithoutASignatureIsRefused()
        {
            [$body, $headers] = $this->signedActivity('/inbox');
            unset($headers['signature']);

            $result = ActivityHandler::handle(self::inboxRequest('POST', '/inbox', $headers, $body));

            $this->assertEquals(401, $result['status']);
        }

        public function testActivityChangedAfterSigningIsRefused()
        {
            [$body, $headers] = $this->signedActivity('/inbox');
            $body = str_replace('"Accept"', '"Reject"', $body);

            $result = ActivityHandler::handle(self::inboxRequest('POST', '/inbox', $headers, $body));

            $this->assertEquals(401, $result['status']);
        }

        public function testActivitySignedForAnotherAddressIsRefused()
        {
            [$body, $headers] = $this->signedActivity('/inbox');

            $result = ActivityHandler::handle(self::inboxRequest('POST', '/status/edit?x=/inbox', $headers, $body));

            $this->assertEquals(401, $result['status']);
        }

        /// Catches one account of a server with many accounts following, unfollowing or deleting as another account of the same server
        public function testAnActivitySignedByOneAccountNamingAnotherOfTheSameServerIsRefused()
        {
            [$body, $headers] = $this->signedActivity('/inbox', ['actor' => 'http://203.0.113.10/other']);

            $result = ActivityHandler::handle(self::inboxRequest('POST', '/inbox', $headers, $body));

            $this->assertEquals(401, $result['status'], 'Only the account that signed a delivery may be its actor.');
        }

        /// Catches a follower stored under an identity its server's actor document only claimed: the document must be the one at its own address
        public function testAFollowWhoseActorDocumentClaimsAnotherIdentityIsRefusedAndNothingIsStored()
        {
            $other = 'http://203.0.113.10/someone-else';
            $this->serveActor(static::$publicKey, ['id' => $other]);
            $user = $this->user();
            [$body, $headers] = $this->signedActivity('/inbox', ['type' => 'Follow', 'object' => $user->getActivityPubActorID()]);

            $result = ActivityHandler::handle(self::inboxRequest('POST', '/inbox', $headers, $body));

            $this->assertEquals(401, $result['status'], 'A key from an actor document that is not its own address should not be trusted.');
            $this->assertFalse(ActivityPubFollower::getByActorAndUser($other, $user->getUUID()));
            $this->assertFalse(ActivityPubFollower::getByActorAndUser(self::$actor, $user->getUUID()));
        }

        /**
         * Catches a delivery whose actor or object is not an address answering with a server error (and
         * a stack trace in the log) instead of the refusal a malformed delivery gets.
         *
         * @dataProvider activitiesWithAnAddressThatIsNotText
         */
        public function testAnActorOrObjectThatIsNotAnAddressIsRefused(array $changes, int $status)
        {
            [$body, $headers] = $this->signedActivity('/inbox', $changes);

            $result = ActivityHandler::handle(self::inboxRequest('POST', '/inbox', $headers, $body));

            $this->assertEquals($status, $result['status']);
        }

        public static function activitiesWithAnAddressThatIsNotText(): array
        {
            return [
                'actor is a list'       => [['type' => 'Follow', 'actor' => ['http://203.0.113.10/actor']], 401],
                'object id is a list'   => [['type' => 'Follow', 'object' => ['id' => ['http://203.0.113.10/x']]], 400],
                'object id is a number' => [['type' => 'Follow', 'object' => ['id' => 7]], 400],
            ];
        }

        /**
         * Catches deliveries refused, or not stored, once a request reaches the inbox through the router and the
         * site-page lifecycle, at the root and in a subdirectory.
         *
         * The request is handled in this process by the kernel that booted the site (the response is not sent), so
         * the remote client still answers for the actor.
         *
         * @dataProvider whereTheSiteIs
         */
        public function testASignedFollowThroughTheInboxAddressIsAcceptedInASubdirectoryToo(string $prefix, array $server)
        {
            $user = $this->user();
            $site = rtrim(\Idno\Core\Idno::site()->config()->getURL(), '/');
            $origin = preg_replace('#^(https?://[^/]+).*$#', '$1', $site);
            [$body, $headers] = $this->signedActivity($prefix . '/inbox', ['type' => 'Follow', 'object' => $user->getActivityPubActorID()], $origin . '/');
            $request = self::inboxRequest('POST', $origin . $prefix . '/inbox', $headers + ['content-type' => 'application/activity+json'], $body, $server);

            try {
                $response = \Idno\Core\Idno::container()->get('http_kernel')->handle($request);

                $this->assertSame(202, $response->getStatusCode(), (string) $response->getContent());
                $this->assertNotFalse(ActivityPubFollower::getByActorAndUser(self::$actor, $user->getUUID()), 'The follower should have been stored.');
                $this->assertContains('POST http://203.0.113.10/inbox', $this->remoteRequests, 'The Accept should have been sent to the follower\'s inbox.');
            } finally {
                ActivityPubFollower::removeByActor(self::$actor);
            }
        }

        public static function whereTheSiteIs(): array
        {
            return [
                'at the root'      => ['', []],
                'in /blog'         => ['/blog', ['SCRIPT_NAME' => '/blog/index.php', 'SCRIPT_FILENAME' => '/srv/idno/index.php']],
            ];
        }

        /**
         * An activity from the test actor, and the headers of a signed POST of it to $path
         * as the inbox pages read them (names in lower case)
         *
         * @param array       $changes Members of the activity to replace
         * @param string|null $base    The address $path is under (the site's address if null)
         * @return array body, headers
         */
        private function signedActivity($path, array $changes = [], ?string $base = null)
        {
            $body = json_encode(
                array_replace(
                    [
                    '@context' => 'https://www.w3.org/ns/activitystreams',
                    'id' => 'http://203.0.113.10/activity/' . md5(rand() . microtime(true)),
                    'type' => 'Accept',
                    'actor' => self::$actor,
                    'object' => 'http://203.0.113.10/activity/follow',
                    ], $changes
                ), JSON_UNESCAPED_SLASHES
            );

            $url = ($base ?? \Idno\Core\Idno::site()->config()->getURL()) . ltrim($path, '/');
            $parsed = parse_url($url);
            $headers = ['host' => $parsed['host'] . (empty($parsed['port']) || in_array($parsed['port'], [80, 443]) ? '' : ':' . $parsed['port'])];
            foreach (HTTPSignature::sign(self::$privateKey, self::$actor . '#main-key', $url, $body) as $line) {
                [$name, $value] = explode(': ', $line, 2);
                $headers[strtolower($name)] = $value;
            }

            return [$body, $headers];
        }
    }

}
