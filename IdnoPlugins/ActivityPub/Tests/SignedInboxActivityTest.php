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

        /**
         * Generates the key pair the test actor signs with, once for the whole class.
         */
        public static function setUpBeforeClass(): void
        {
            parent::setUpBeforeClass();
            static::$publicKey = self::makeActorKey();
        }

        /**
         * Serves the test actor, with its public key, to the inbox's key fetch.
         */
        protected function setUp(): void
        {
            parent::setUp();
            $this->serveActor(static::$publicKey);
        }

        /**
         * Stops serving the test actor.
         */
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

        /// Catches a remote account that can never unfollow, or is delivered to twice: a Follow stores one follower (named by the member's record id), saying it again adds nobody, and an Undo removes it
        public function testAFollowIsStoredOnceAndAnUndoRemovesIt()
        {
            $user = $this->user();
            try {
                [$body, $headers] = $this->signedActivity('/inbox', ['type' => 'Follow', 'object' => $user->getActivityPubActorID()]);
                $this->assertEquals(202, ActivityHandler::handle(self::inboxRequest('POST', '/inbox', $headers, $body))['status']);
                $stored = ActivityPubFollower::getByActorAndUser(self::$actor, $user->getID());
                $this->assertInstanceOf(ActivityPubFollower::class, $stored);
                $this->assertSame($user->getID(), $stored->user_id);
                $this->assertSame(1, ActivityPubFollower::countFromAll(['actor_uri' => self::$actor]));

                [$body, $headers] = $this->signedActivity('/inbox', ['type' => 'Follow', 'object' => $user->getActivityPubActorID()]);
                ActivityHandler::handle(self::inboxRequest('POST', '/inbox', $headers, $body));
                $this->assertSame(1, ActivityPubFollower::countFromAll(['actor_uri' => self::$actor]), 'A second Follow adds nobody.');

                [$body, $headers] = $this->signedActivity('/inbox', ['type' => 'Undo', 'object' => ['type' => 'Follow', 'actor' => self::$actor, 'object' => $user->getActivityPubActorID()]]);
                $result = ActivityHandler::handle(self::inboxRequest('POST', '/inbox', $headers, $body));
                $this->assertEquals(200, $result['status']);
                $this->assertSame(0, ActivityPubFollower::countFromAll(['actor_uri' => self::$actor]), 'The Undo removes the follower.');
            } finally {
                ActivityPubFollower::removeByActor(self::$actor);
            }
        }

        /// Catches a banned member taking a Follow (shared inbox or their own), so a remote server is told it follows someone whose actor is gone; an Undo of an earlier follow still removes the record
        public function testABannedMemberTakesNoFollowAndStillTakesAnUndo()
        {
            $user = $this->user();
            $target = $user->getActivityPubActorID();
            $by = $this->admin();
            try {
                [$body, $headers] = $this->signedActivity('/inbox', ['type' => 'Follow', 'object' => $target]);
                $this->assertEquals(202, ActivityHandler::handle(self::inboxRequest('POST', '/inbox', $headers, $body))['status'], 'control: a member who is not banned takes the follow');
                $this->assertSame(1, ActivityPubFollower::countFromAll(['actor_uri' => self::$actor]));
                ActivityPubFollower::removeByActor(self::$actor);

                $this->assertTrue($user->ban('test', $by->getID()));
                $user->save(true);

                [$body, $headers] = $this->signedActivity('/inbox', ['type' => 'Follow', 'object' => $target]);
                $this->assertEquals(404, ActivityHandler::handle(self::inboxRequest('POST', '/inbox', $headers, $body))['status'], 'the shared inbox');
                [$body, $headers] = $this->signedActivity('/actor/' . $user->getHandle() . '/inbox', ['type' => 'Follow', 'object' => $target]);
                $this->assertEquals(404, ActivityHandler::handle(self::inboxRequest('POST', '/actor/' . $user->getHandle() . '/inbox', $headers, $body), $user->getHandle())['status'], 'their own inbox');
                $this->assertSame(0, ActivityPubFollower::countFromAll(['actor_uri' => self::$actor]), 'nobody follows a banned member');

                // a follower who followed before the ban, and unfollows during it
                $follower = new ActivityPubFollower();
                $follower->user_id = $user->getID();
                $follower->actor_uri = self::$actor;
                $follower->actor_inbox = 'http://203.0.113.10/inbox';
                $follower->save(true);
                [$body, $headers] = $this->signedActivity('/inbox', ['type' => 'Undo', 'object' => ['type' => 'Follow', 'actor' => self::$actor, 'object' => $target]]);
                $this->assertEquals(200, ActivityHandler::handle(self::inboxRequest('POST', '/inbox', $headers, $body))['status']);
                $this->assertSame(0, ActivityPubFollower::countFromAll(['actor_uri' => self::$actor]), 'the Undo removes the record, so nothing is delivered to them when the ban is lifted');
            } finally {
                $user->unban();
                $user->save(true);
                ActivityPubFollower::removeByActor(self::$actor);
            }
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
            $this->assertFalse(ActivityPubFollower::getByActorAndUser($other, $user->getID()));
            $this->assertFalse(ActivityPubFollower::getByActorAndUser(self::$actor, $user->getID()));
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

        /**
         * Activities whose actor or object id is not text, with the status the inbox must answer.
         */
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
         * A Follow changed after it was signed is refused the same way, so the test fails if the route reaches
         * the handler without the signature being checked.
         *
         * @dataProvider whereTheSiteIs
         */
        public function testASignedFollowThroughTheInboxAddressIsAcceptedInASubdirectoryToo(string $prefix, array $server, bool $changedAfterSigning)
        {
            $user = $this->user();
            $site = rtrim(\Idno\Core\Idno::site()->config()->getURL(), '/');
            $origin = preg_replace('#^(https?://[^/]+).*$#', '$1', $site);
            [$body, $headers] = $this->signedActivity($prefix . '/inbox', ['type' => 'Follow', 'object' => $user->getActivityPubActorID()], $origin . '/');
            if ($changedAfterSigning) {
                $body = str_replace('"Follow"', '"Follow" ', $body);
            }
            $request = self::inboxRequest('POST', $origin . $prefix . '/inbox', $headers + ['content-type' => 'application/activity+json'], $body, $server);
            // (the request is answered in this process, as ActivityPub and as a signed request: what it leaves on the site the tests share is put back)
            $templateType = \Idno\Core\Idno::site()->template()->getTemplateType();

            try {
                $response = \Idno\Core\Idno::container()->get('http_kernel')->handle($request);
                $stored = ActivityPubFollower::getByActorAndUser(self::$actor, $user->getID());

                $this->assertContains('GET ' . self::$actor, $this->remoteRequests, "The sender's key should have been fetched.");
                if ($changedAfterSigning) {
                    $this->assertSame(401, $response->getStatusCode());
                    $this->assertFalse($stored, 'Nothing should have been stored.');
                    $this->assertNotContains('POST http://203.0.113.10/inbox', $this->remoteRequests, 'Nothing should have been sent.');
                } else {
                    $this->assertSame(202, $response->getStatusCode(), (string) $response->getContent());
                    $this->assertNotFalse($stored, 'The follower should have been stored.');
                    $this->assertContains('POST http://203.0.113.10/inbox', $this->remoteRequests, 'The Accept should have been sent to the follower\'s inbox.');
                }
            } finally {
                ActivityPubFollower::removeByActor(self::$actor);
                \Idno\Core\Idno::site()->template()->setTemplateType($templateType);
                \Idno\Core\Idno::site()->session()->resetStatelessAuthentication();
            }
        }

        /**
         * Where the site is installed (root or /blog), and whether its address changes after signing.
         */
        public static function whereTheSiteIs(): array
        {
            $blog = ['SCRIPT_NAME' => '/blog/index.php', 'SCRIPT_FILENAME' => '/srv/idno/index.php'];

            return [
                'at the root'                         => ['', [], false],
                'in /blog'                            => ['/blog', $blog, false],
                'at the root, changed after signing'  => ['', [], true],
                'in /blog, changed after signing'     => ['/blog', $blog, true],
            ];
        }

        /// Catches servers whose keys have an address of their own (GoToSocial: <actor>/main-key) being refused
        public function testAnActivitySignedWithAKeyThatHasItsOwnAddressIsAccepted()
        {
            $actor = 'http://203.0.113.10/users/gts';
            $keyId = $actor . '/main-key';
            $document = self::actorDocument($actor, static::$publicKey, $keyId);
            // The key's address answers with a short document of the actor, as GoToSocial's does
            $this->serveDocuments([$keyId => ['id' => $actor, 'type' => 'Person', 'publicKey' => $document['publicKey']], $actor => $document]);
            [$body, $headers] = $this->signedActivity('/inbox', ['actor' => $actor], null, $keyId);

            $result = ActivityHandler::handle(self::inboxRequest('POST', '/inbox', $headers, $body));

            $this->assertEquals(200, $result['status']);
        }

        /// Catches servers that name a key <actor>/#main-key, with a slash the actor's address lacks (BookWyrm), being refused
        public function testAnActivitySignedWithAKeyNamedWithASlashAfterTheActorIsAccepted()
        {
            $actor = 'http://203.0.113.10/user/bookwyrm';
            $keyId = $actor . '/#main-key';
            $document = self::actorDocument($actor, static::$publicKey, $keyId);
            $this->serveDocuments([$actor . '/' => $document, $actor => $document]);
            [$body, $headers] = $this->signedActivity('/inbox', ['actor' => $actor], null, $keyId);

            $result = ActivityHandler::handle(self::inboxRequest('POST', '/inbox', $headers, $body));

            $this->assertEquals(200, $result['status']);
        }

        /// Catches a key at an address of its own taken as the key of an actor whose own document does not publish it
        public function testAKeyThatTheActorItNamesDoesNotPublishIsRefused()
        {
            $actor = 'http://203.0.113.11/users/someone';
            $keyId = 'http://203.0.113.10/keys/1';
            $this->serveDocuments(
                [
                    $keyId => ['id' => $keyId, 'owner' => $actor, 'publicKeyPem' => static::$publicKey],
                    $actor => self::actorDocument($actor, self::makeOtherKey()),
                ]
            );
            [$body, $headers] = $this->signedActivity('/inbox', ['actor' => $actor], null, $keyId);

            $result = ActivityHandler::handle(self::inboxRequest('POST', '/inbox', $headers, $body));

            $this->assertEquals(401, $result['status']);
        }

        /// Catches a sender whose address later answers with somebody else's actor being stored, or answered, as that actor
        public function testAFollowIsNotStoredAsAnActorTheSendersAddressRedirectsTo()
        {
            $other = 'http://203.0.113.11/users/victim';
            $document = self::actorDocument(self::$actor, static::$publicKey);
            $document['inbox'] = 'http://203.0.113.10/inbox';
            // The first request for the sender's address answers its document, every later one redirects to the other actor
            $this->serveDocuments([self::$actor => [$document, $other], $other => self::actorDocument($other, self::makeOtherKey())]);
            $user = $this->user();
            [$body, $headers] = $this->signedActivity('/inbox', ['type' => 'Follow', 'object' => $user->getActivityPubActorID()]);

            try {
                ActivityHandler::handle(self::inboxRequest('POST', '/inbox', $headers, $body));

                $this->assertFalse(ActivityPubFollower::getByActorAndUser($other, $user->getID()), 'The other actor must not be stored as a follower.');
                $this->assertNotContains('POST ' . $other . '/inbox', $this->remoteRequests, 'Nothing may be sent to the other actor.');
            } finally {
                ActivityPubFollower::removeByActor(self::$actor);
                ActivityPubFollower::removeByActor($other);
            }
        }

        /**
         * Returns the public key of a freshly generated key pair that is not the test actor's.
         *
         * @return string The public key in PEM form
         */
        private static function makeOtherKey()
        {
            $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);

            return openssl_pkey_get_details($key)['key'];
        }

        /**
         * An activity from the test actor, and the headers of a signed POST of it to $path
         * as the inbox pages read them (names in lower case)
         *
         * @param string      $path    The inbox path the request is signed for
         * @param array       $changes Members of the activity to replace
         * @param string|null $base    The address $path is under (the site's address if null)
         * @param string|null $keyId   The key the signature names (the test actor's if null)
         * @return array body, headers
         */
        private function signedActivity($path, array $changes = [], ?string $base = null, ?string $keyId = null)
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
            foreach (HTTPSignature::sign(self::$privateKey, $keyId ?? self::$actor . '#main-key', $url, $body) as $line) {
                [$name, $value] = explode(': ', $line, 2);
                $headers[strtolower($name)] = $value;
            }

            return [$body, $headers];
        }
    }

}
