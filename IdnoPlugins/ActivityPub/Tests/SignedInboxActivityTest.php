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
     * The web server cannot be pointed at the local test server, so this calls the handler
     * that both inbox pages hand the request to. InboxRequestTest checks over HTTP that a
     * POST without a form token reaches it.
     */
    class SignedInboxActivityTest extends \Tests\OutboundHttpTestCase
    {

        private static $privateKey;

        private static $actor;

        public static function setUpBeforeClass(): void
        {
            parent::setUpBeforeClass();

            $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
            openssl_pkey_export($key, static::$privateKey);
            $public = openssl_pkey_get_details($key)['key'];

            // The local test server answers for this actor, with this key
            static::$actor = 'http://203.0.113.10/actor?key=' . rtrim(strtr(base64_encode($public), '+/', '-_'), '=');
        }

        public function testSignedActivityIsAccepted()
        {
            $this->useLocalServerAsProxy();
            [$body, $headers] = $this->signedActivity('/actor/someone/inbox');

            $result = ActivityHandler::handle($body, $headers, 'POST', '/actor/someone/inbox', 'someone');

            $this->assertEquals(200, $result['status'], 'An activity signed by its actor should be accepted.');
            $this->assertSame(['GET ' . static::$actor], static::$server->requests(), "The actor's key should have been fetched.");
        }

        public function testSignedActivityIsAcceptedByTheSharedInbox()
        {
            $this->useLocalServerAsProxy();
            [$body, $headers] = $this->signedActivity('/inbox');

            $result = ActivityHandler::handle($body, $headers, 'POST', '/inbox');

            $this->assertEquals(200, $result['status'], 'An activity signed by its actor should be accepted.');
        }

        public function testActivityWithoutASignatureIsRefused()
        {
            $this->useLocalServerAsProxy();
            [$body, $headers] = $this->signedActivity('/inbox');
            unset($headers['signature']);

            $result = ActivityHandler::handle($body, $headers, 'POST', '/inbox');

            $this->assertEquals(401, $result['status']);
        }

        public function testActivityChangedAfterSigningIsRefused()
        {
            $this->useLocalServerAsProxy();
            [$body, $headers] = $this->signedActivity('/inbox');
            $body = str_replace('"Accept"', '"Reject"', $body);

            $result = ActivityHandler::handle($body, $headers, 'POST', '/inbox');

            $this->assertEquals(401, $result['status']);
        }

        public function testActivitySignedForAnotherAddressIsRefused()
        {
            $this->useLocalServerAsProxy();
            [$body, $headers] = $this->signedActivity('/inbox');

            $result = ActivityHandler::handle($body, $headers, 'POST', '/status/edit?x=/inbox');

            $this->assertEquals(401, $result['status']);
        }

        // Catches one account of a server acting as another account of the same server
        public function testActivityNamingAnotherActorOfTheSignersServerIsRefused()
        {
            $this->useLocalServerAsProxy();
            [$body, $headers] = $this->signedActivity('/inbox', ['actor' => 'http://203.0.113.10/actor?key=somebodyelse']);

            $result = ActivityHandler::handle($body, $headers, 'POST', '/inbox');

            $this->assertEquals(401, $result['status']);
        }

        // Catches a delivery that embeds its actor being refused, or ending in an error
        public function testActivityWhoseActorIsAnObjectIsTakenByItsId()
        {
            $this->useLocalServerAsProxy();
            [$body, $headers] = $this->signedActivity('/inbox', ['actor' => ['id' => static::$actor, 'type' => 'Person']]);

            $result = ActivityHandler::handle($body, $headers, 'POST', '/inbox');

            $this->assertEquals(200, $result['status']);
        }

        /**
         * Catches an actor that is no address ending in an error instead of a refusal
         *
         * @dataProvider actorsThatAreNoAddress
         */
        public function testActivityWhoseActorIsNoAddressIsRefused($actor)
        {
            $this->useLocalServerAsProxy();
            [$body, $headers] = $this->signedActivity('/inbox', ['actor' => $actor]);

            $result = ActivityHandler::handle($body, $headers, 'POST', '/inbox');

            $this->assertEquals(401, $result['status']);
        }

        public function actorsThatAreNoAddress()
        {
            return [
                'a number' => [42],
                'a list' => [['http://203.0.113.10/actor']],
                'an object whose id is no text' => [['id' => ['http://203.0.113.10/actor']]],
                'nothing' => [null],
            ];
        }

        // Catches servers whose keys have an address of their own (GoToSocial) being locked out
        public function testActivitySignedWithAKeyThatHasItsOwnAddressIsAccepted()
        {
            $this->useLocalServerAsProxy();
            $actor = static::$actor . '&keypath=1';
            $keyId = str_replace('/actor?', '/actor/main-key?', $actor);
            [$body, $headers] = $this->signedActivity('/inbox', ['actor' => $actor], $keyId);

            $result = ActivityHandler::handle($body, $headers, 'POST', '/inbox');

            $this->assertEquals(200, $result['status']);
        }

        // Catches servers that name a key <actor>/#main-key, with a slash the actor's address lacks (BookWyrm), being locked out
        public function testActivitySignedWithAKeyNamedWithASlashAfterTheActorIsAccepted()
        {
            $this->useLocalServerAsProxy();
            $actor = static::$actor . '&slashkey=1';
            $keyId = str_replace('/actor?', '/actor/?', $actor) . '#main-key';
            [$body, $headers] = $this->signedActivity('/inbox', ['actor' => $actor], $keyId);

            $result = ActivityHandler::handle($body, $headers, 'POST', '/inbox');

            $this->assertEquals(200, $result['status']);
        }

        // Catches a follow being refused, or stored under another address than its sender's
        public function testFollowIsStoredForTheActorThatSignedIt()
        {
            $this->useLocalServerAsProxy();
            $member = $this->user();
            [$body, $headers] = $this->signedActivity('/inbox', ['type' => 'Follow', 'object' => $member->getActivityPubActorID()]);

            $result = ActivityHandler::handle($body, $headers, 'POST', '/inbox');

            $this->assertEquals(202, $result['status']);
            $this->assertSame([static::$actor], $this->takeFollowers($member, [static::$actor]));
        }

        // Catches a sender whose address later answers with somebody else's actor being stored as that actor
        public function testFollowIsNotStoredAsAnActorTheSendersAddressRedirectsTo()
        {
            $this->useLocalServerAsProxy();
            $member = $this->user();
            $other = 'http://203.0.113.11/actor';
            $sender = static::$actor . '&then=' . rawurlencode($other);
            [$body, $headers] = $this->signedActivity(
                '/inbox',
                ['type' => 'Follow', 'actor' => $sender, 'object' => $member->getActivityPubActorID()],
                $sender . '#main-key'
            );

            $result = ActivityHandler::handle($body, $headers, 'POST', '/inbox');
            $stored = $this->takeFollowers($member, [$sender, $other]);

            $this->assertEquals(400, $result['status']);
            $this->assertEmpty($stored, 'No follower may be stored.');
            $this->assertNotContains('POST http://203.0.113.11/inbox', static::$server->requests(), 'Nothing may be sent to the other actor.');
        }

        // Catches a key document that says it belongs to an actor who does not publish that key
        public function testKeyThatItsNamedOwnerDoesNotPublishIsRefused()
        {
            $this->useLocalServerAsProxy();
            $owner = 'http://203.0.113.10/actor?key=' . $this->anotherPublicKey();
            $keyId = str_replace('/actor?', '/actor/main-key?', static::$actor) . '&id=' . rawurlencode($owner);
            [$body, $headers] = $this->signedActivity('/inbox', ['actor' => $owner], $keyId);

            $result = ActivityHandler::handle($body, $headers, 'POST', '/inbox');

            $this->assertEquals(401, $result['status']);
        }

        // Catches a signer whose own actor document says it is somebody else
        public function testSignerWhoseActorDocumentNamesAnotherActorIsRefused()
        {
            $this->useLocalServerAsProxy();
            $signer = static::$actor . '&id=' . rawurlencode('http://203.0.113.11/actor');
            [$body, $headers] = $this->signedActivity('/inbox', ['actor' => $signer], $signer . '#main-key');

            $result = ActivityHandler::handle($body, $headers, 'POST', '/inbox');

            $this->assertEquals(401, $result['status']);
        }

        // Catches a request, which need not be signed, making the site load every member at once
        public function testNamingAnActorThatIsNoMemberDoesNotListEveryMember()
        {
            $this->useLocalServerAsProxy();
            // The site's database, with every lookup of entities noted on its way through
            $limits = [];
            $real = \Idno\Core\Idno::site()->db();
            $recording = $this->getMockBuilder(get_class($real))->disableOriginalConstructor()->onlyMethods(['getObjects'])->getMock();
            for ($class = new \ReflectionObject($real); $class; $class = $class->getParentClass()) {
                foreach ($class->getProperties() as $property) {
                    if (!$property->isStatic() && $property->isInitialized($real)) {
                        $property->setValue($recording, $property->getValue($real));
                    }
                }
            }
            $recording->method('getObjects')->willReturnCallback(
                function (...$arguments) use (&$limits, $real) {
                    $limits[] = $arguments[3] ?? 10;
                    return $real->getObjects(...$arguments);
                }
            );
            [$body, $headers] = $this->signedActivity('/inbox', ['type' => 'Follow', 'object' => 'http://203.0.113.10/actor/nobody']);
            $headers['signature'] = str_replace('signature="', 'signature="AAAA', $headers['signature']);

            $db = &\Idno\Core\Idno::site()->db();
            $db = $recording;
            try {
                $result = ActivityHandler::handle($body, $headers, 'POST', '/inbox');
            } finally {
                $db = $real;
            }

            $this->assertEquals(401, $result['status']);
            $this->assertLessThanOrEqual(50, max($limits ?: [0]), 'No lookup may ask for more than a page of entities.');
        }

        /**
         * Which of these actors are stored as followers of a member; their records are removed
         *
         * @return string[]
         */
        private function takeFollowers($member, array $actors)
        {
            $found = [];
            foreach (ActivityPubFollower::get(['user_uuid' => $member->getUUID()], [], 1000) ?: [] as $follower) {
                if (in_array($follower->actor_uri, $actors, true)) {
                    $found[] = $follower->actor_uri;
                    $follower->delete();
                }
            }

            return $found;
        }

        private function anotherPublicKey()
        {
            $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);

            return rtrim(strtr(base64_encode(openssl_pkey_get_details($key)['key']), '+/', '-_'), '=');
        }

        /**
         * An activity from the test actor, and the headers of a signed POST of it to $path
         * as the inbox pages read them (names in lower case)
         *
         * @param  string      $path
         * @param  array       $fields Fields of the activity to set, 'actor' for example
         * @param  string|null $keyId  The key the signature names, when not the test actor's
         * @return array body, headers
         */
        private function signedActivity($path, array $fields = [], $keyId = null)
        {
            $body = json_encode(
                $fields + [
                '@context' => 'https://www.w3.org/ns/activitystreams',
                'id' => 'http://203.0.113.10/activity/' . md5(rand() . microtime(true)),
                'type' => 'Accept',
                'actor' => static::$actor,
                'object' => 'http://203.0.113.10/activity/follow',
                ], JSON_UNESCAPED_SLASHES
            );

            $url = \Idno\Core\Idno::site()->config()->getURL() . ltrim($path, '/');
            $parsed = parse_url($url);
            $headers = ['host' => $parsed['host'] . (empty($parsed['port']) || in_array($parsed['port'], [80, 443]) ? '' : ':' . $parsed['port'])];
            foreach (HTTPSignature::sign(static::$privateKey, $keyId ?? static::$actor . '#main-key', $url, $body) as $line) {
                [$name, $value] = explode(': ', $line, 2);
                $headers[strtolower($name)] = $value;
            }

            return [$body, $headers];
        }
    }

}
