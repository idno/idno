<?php

namespace IdnoPlugins\IndiePub\Tests {

    use IdnoPlugins\IndiePub\Service\Codes;
    use IdnoPlugins\IndiePub\Service\Grant;
    use IdnoPlugins\IndiePub\Service\Tokens;

    /**
     * IndieAuth authorization codes and access tokens are bearer secrets: whoever holds one
     * can act as the user. They must be unguessable, a code must work once and only for ten
     * minutes, and tokens issued before these rules existed must go on working.
     */
    class IndieAuthCodeAndTokenTest extends \Tests\IdnoTestCase
    {

        const CLIENT = 'https://client.example/';
        const REDIRECT = 'https://client.example/callback';

        protected function setUp(): void
        {
            parent::setUp();
            $user = $this->user();
            $user->indieauth_codes = [];
            $user->indieauth_tokens = [];
            $user->save(true);
        }

        private function codes(): Codes
        {
            return \Idno\Core\Idno::container()->get(Codes::class);
        }

        private function tokens(): Tokens
        {
            return \Idno\Core\Idno::container()->get(Tokens::class);
        }

        private function issueCode(array $changes = [])
        {
            $data = array_merge([
                'redirect_uri' => self::REDIRECT,
                'scope'        => 'create',
                'state'        => 'abc',
                'client_id'    => self::CLIENT,
                'code_challenge' => null,
                'code_challenge_method' => null,
            ], $changes);

            return $this->codes()->issue($this->user(), $data['client_id'], $data['redirect_uri'], $data['scope'], $data['state'], $data['code_challenge'], $data['code_challenge_method']);
        }

        /**
         * A code as the sign-in page gives it out: the member's id, a dot and the rest.
         */
        private function codeOf($name)
        {
            return $this->user()->getID() . '.' . $name;
        }

        /**
         * Store a code as if it had been issued some seconds ago.
         */
        private function storeCode($code, $age)
        {
            $user = $this->user();
            $codes = (array) $user->indieauth_codes;
            $codes[$code] = [
                'me'           => 'https://user.example/',
                'redirect_uri' => self::REDIRECT,
                'scope'        => 'create',
                'state'        => 'abc',
                'client_id'    => self::CLIENT,
                'issued_at'    => time() - $age,
            ];
            $user->indieauth_codes = $codes;
            $user->save(true);
        }

        private function storedCodes()
        {
            $user = \Idno\Entities\User::getByUUID($this->user()->getUUID(), false);

            return (array) $user->indieauth_codes;
        }

        /**
         * Whether a code was redeemed: the grant, or false with the reason it was refused.
         */
        private function redeem($code, $client = self::CLIENT, $redirect = self::REDIRECT, $verifier = null)
        {
            return $this->codes()->redeem($code, $client, $redirect, $verifier);
        }

        public function testCodesAndTokensAreLongRandomHex()
        {
            $first = $this->issueCode();
            $second = $this->issueCode();

            $this->assertMatchesRegularExpression('/^' . preg_quote($this->user()->getID(), '/') . '\.[0-9a-f]{64}$/', $first, 'a code names the member it was issued to, then 256 random bits');
            $this->assertNotEquals($first, $second);

            $token = $this->tokens()->issue($this->user(), new Grant($this->user()->getUUID(), '', self::CLIENT, self::REDIRECT, 'create'));
            $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $token);
        }

        public function testIssuedCodeCanBeRedeemed()
        {
            $code = $this->issueCode();

            $grant = $this->redeem($code);

            $this->assertInstanceOf(Grant::class, $grant);
            $this->assertEquals($this->user()->getUUID(), $grant->userUuid);
            $this->assertEquals($this->user()->getIndieAuthURL(), $grant->me, 'A code stands for the member who holds it, not for an address stored with it.');
            $this->assertEquals('create', $grant->scope);
            $this->assertEquals(self::CLIENT, $grant->clientId);
            $this->assertEquals(self::REDIRECT, $grant->redirectUri);
        }

        public function testCodeCanBeRedeemedOnlyOnce()
        {
            $code = $this->issueCode();

            $this->assertInstanceOf(Grant::class, $this->redeem($code));

            $this->assertSame('unrecognized code.', $this->redeem($code));
            $this->assertArrayNotHasKey($code, $this->storedCodes());
        }

        /**
         * Catches two redemptions of one code at the same moment both getting a token: the second request read the member's list before the first
         * saved it, which is the same as the code being back in the list after it was redeemed.
         */
        public function testACodeStillInAListReadBeforeItWasRedeemedIsNotRedeemedAgain()
        {
            $code = $this->issueCode();
            $before = $this->storedCodes();

            $this->assertInstanceOf(Grant::class, $this->redeem($code));

            $user = \Idno\Entities\User::getByUUID($this->user()->getUUID(), false);
            $user->indieauth_codes = $before;
            $user->save(true);

            $this->assertSame('unrecognized code.', $this->redeem($code));
        }

        public function testCodeOlderThanTenMinutesIsRefused()
        {
            $this->storeCode($this->codeOf('oldcode'), 10 * 60 + 5);

            $this->assertSame('authentication code has expired', $this->redeem($this->codeOf('oldcode')));
            $this->assertArrayNotHasKey($this->codeOf('oldcode'), $this->storedCodes());
        }

        public function testCodeJustUnderTenMinutesOldIsAccepted()
        {
            $this->storeCode($this->codeOf('recentcode'), 10 * 60 - 30);

            $this->assertInstanceOf(Grant::class, $this->redeem($this->codeOf('recentcode')));
        }

        public function testCodeWithoutAnIssueTimeIsRefused()
        {
            $user = $this->user();
            $user->indieauth_codes = [$this->codeOf('timeless') => ['redirect_uri' => self::REDIRECT, 'client_id' => self::CLIENT, 'me' => '', 'scope' => '']];
            $user->save(true);

            $this->assertIsString($this->redeem($this->codeOf('timeless')));
        }

        /**
         * Codes issued before codes named their member are no longer recognised: the app asks the member again.
         */
        public function testCodeWithoutTheMembersIdIsRefused()
        {
            $this->storeCode('anoldercode', 60);

            $this->assertSame('unrecognized code.', $this->redeem('anoldercode'));
        }

        /**
         * Catches a code being looked for in another member's list: the id at its start names whose list holds it.
         */
        public function testCodeIsOnlyFoundInTheListOfTheMemberItNames()
        {
            $code = $this->issueCode();
            $other = $this->admin()->getID() . substr($code, strlen($this->user()->getID()));

            $this->assertSame('unrecognized code.', $this->redeem($other));
            $this->assertInstanceOf(Grant::class, $this->redeem($code));
        }

        public function testCodeIsRefusedForAnotherClientAndCannotBeTriedAgain()
        {
            $code = $this->issueCode();

            $this->assertSame('client_id does not match', $this->redeem($code, 'https://other.example/'));
            $this->assertIsString($this->redeem($code));
        }

        public function testCodeIsRefusedForAnotherRedirectUri()
        {
            $code = $this->issueCode();

            $this->assertSame('redirect_uri does not match', $this->redeem($code, self::CLIENT, 'https://client.example/other'));
        }

        public function testUnknownEmptyAndMalformedCodesAreRefused()
        {
            $this->issueCode();

            $this->assertSame('unrecognized code.', $this->redeem($this->codeOf('nosuchcode')));
            $this->assertSame('unrecognized code.', $this->redeem('nosuchcode'));
            $this->assertSame('unrecognized code.', $this->redeem(''));
            $this->assertSame('unrecognized code.', $this->redeem('.'));
            $this->assertSame('unrecognized code.', $this->redeem('no-such-member.' . str_repeat('0', 64)));
        }

        public function testIssuingACodeDropsExpiredOnes()
        {
            $this->storeCode($this->codeOf('stale'), 11 * 60);
            $this->storeCode($this->codeOf('fresh'), 60);

            $code = $this->issueCode();
            $stored = $this->storedCodes();

            $this->assertArrayNotHasKey($this->codeOf('stale'), $stored);
            $this->assertArrayHasKey($this->codeOf('fresh'), $stored);
            $this->assertArrayHasKey($code, $stored);
        }

        public function testIssuedTokenIdentifiesItsUser()
        {
            $token = $this->tokens()->issue($this->user(), new Grant($this->user()->getUUID(), 'https://user.example/', self::CLIENT, self::REDIRECT, 'create'));

            $owner = $this->tokens()->ownerOf($token);

            $this->assertEquals($this->user()->getUUID(), $owner->user->getUUID());
            $this->assertEquals('create', $owner->scope);
            $this->assertEquals(self::CLIENT, $owner->clientId);
            $this->assertEqualsWithDelta(time(), $owner->stored['issued_at'], 5);
        }

        /**
         * Tokens issued by earlier versions are 32 hex characters, and micropub clients still hold them.
         */
        public function testTokenIssuedByAnEarlierVersionStillWorks()
        {
            $legacy = md5('a token issued in 2019 ' . microtime(true));
            $user = $this->user();
            $user->indieauth_tokens = [$legacy => [
                'me'           => 'https://user.example/',
                'redirect_uri' => self::REDIRECT,
                'scope'        => 'post',
                'client_id'    => self::CLIENT,
                'issued_at'    => 1560000000,
                'nonce'        => 1234567,
            ]];
            $user->save(true);
            // the site has not looked for tokens stored before the index yet
            $records = \Idno\Core\Idno::container()->get(\Idno\Storage\RecordStore::class);
            $settings = $records->findLatest('config') ?? [];
            $settings[Tokens::INDEXED_SETTING] = false;
            $records->save('config', $settings);

            $check = \Idno\Core\Webservice::get(\Idno\Core\Idno::site()->config()->url . 'indieauth/token', [], ['Authorization: Bearer ' . $legacy]);

            $this->assertEquals(200, $check['response']);
            $this->assertStringContainsString('scope=post', $check['content']);
            $this->assertEquals($user->getUUID(), $this->tokens()->ownerOf($legacy)->user->getUUID());
        }

        public function testUnknownEmptyAndMalformedTokensFindNobody()
        {
            $token = $this->tokens()->issue($this->user(), new Grant($this->user()->getUUID(), '', '', self::CLIENT, 'create'));

            $this->assertNull($this->tokens()->ownerOf('nosuchtoken'));
            $this->assertNull($this->tokens()->ownerOf(substr($token, 0, 32)));
            $this->assertNull($this->tokens()->ownerOf(''));
            $this->assertNotNull($this->tokens()->ownerOf($token));
        }

        private function challengeFor($verifier)
        {
            return rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
        }

        private function verifier()
        {
            return bin2hex(random_bytes(32));
        }

        public function testCodeIssuedWithAChallengeNeedsItsVerifier()
        {
            $verifier = $this->verifier();
            $changes = ['code_challenge' => $this->challengeFor($verifier), 'code_challenge_method' => 'S256'];

            $code = $this->issueCode($changes);
            $this->assertInstanceOf(Grant::class, $this->redeem($code, self::CLIENT, self::REDIRECT, $verifier));

            $code = $this->issueCode($changes);
            $this->assertSame('code_verifier does not match', $this->redeem($code, self::CLIENT, self::REDIRECT, $this->verifier()));
            // a wrong guess spends the code
            $this->assertIsString($this->redeem($code, self::CLIENT, self::REDIRECT, $verifier));

            $code = $this->issueCode($changes);
            $this->assertIsString($this->redeem($code));
        }

        /**
         * Clients that do not use PKCE keep working, but a verifier with nothing to check it against is refused.
         */
        public function testCodeIssuedWithoutAChallenge()
        {
            $code = $this->issueCode();
            $this->assertInstanceOf(Grant::class, $this->redeem($code));

            $code = $this->issueCode();
            $this->assertIsString($this->redeem($code, self::CLIENT, self::REDIRECT, $this->verifier()));
        }

        public function testOnlyAWellFormedS256ChallengeIsAccepted()
        {
            $challenge = $this->challengeFor($this->verifier());
            $codes = $this->codes();

            $this->assertNull($codes->challengeError($challenge, 'S256'));
            $this->assertNull($codes->challengeError('', ''));
            $this->assertNull($codes->challengeError(null, null));

            $this->assertNotNull($codes->challengeError($challenge, 'plain'));
            $this->assertNotNull($codes->challengeError($challenge, ''));
            $this->assertNotNull($codes->challengeError(substr($challenge, 0, 20), 'S256'));
            $this->assertNotNull($codes->challengeError(str_repeat('!', 43), 'S256'));
            $this->assertNotNull($codes->challengeError('', 'S256'));
        }

        public function testTokenEndpointChecksTheVerifier()
        {
            $verifier = $this->verifier();
            $changes = ['code_challenge' => $this->challengeFor($verifier), 'code_challenge_method' => 'S256'];
            $endpoint = \Idno\Core\Idno::site()->config()->url . 'indieauth/token';
            $params = ['client_id' => self::CLIENT, 'redirect_uri' => self::REDIRECT];

            $refused = \Idno\Core\Webservice::post($endpoint, $params + ['code' => $this->issueCode($changes), 'code_verifier' => 'not-the-verifier']);
            $this->assertEquals(400, $refused['response']);

            $listed = \Idno\Core\Webservice::post($endpoint, $params + ['code' => $this->issueCode($changes), 'code_verifier' => [$verifier]]);
            $this->assertEquals(400, $listed['response'], 'a verifier sent as a list matches nothing');

            $granted = \Idno\Core\Webservice::post($endpoint, $params + ['code' => $this->issueCode($changes), 'code_verifier' => $verifier]);
            $this->assertEquals(200, $granted['response']);
            $this->assertNotEmpty(json_decode($granted['content'], true)['access_token']);
        }

        /**
         * A code granted with no scope identifies the user and nothing more: the authorization
         * endpoint confirms it, the token endpoint issues no token for it.
         */
        public function testCodeWithoutScopeBuysNoToken()
        {
            $base = \Idno\Core\Idno::site()->config()->url;
            $params = ['client_id' => self::CLIENT, 'redirect_uri' => self::REDIRECT];

            $refused = \Idno\Core\Webservice::post($base . 'indieauth/token', $params + ['code' => $this->issueCode(['scope' => ''])]);

            $this->assertEquals(400, $refused['response']);
            $this->assertStringNotContainsString('access_token', $refused['content']);
            $stored = \Idno\Entities\User::getByUUID($this->user()->getUUID(), false);
            $this->assertEmpty($stored->indieauth_tokens);

            $confirmed = \Idno\Core\Webservice::post($base . 'indieauth/auth', $params + ['code' => $this->issueCode(['scope' => ''])]);

            $this->assertEquals(200, $confirmed['response']);
            $this->assertEquals($this->user()->getIndieAuthURL(), json_decode($confirmed['content'], true)['me']);
        }

        /**
         * The whole exchange over HTTP: a code buys one token, and the token is accepted afterwards.
         */
        public function testTokenEndpointExchangesACodeOnce()
        {
            $code = $this->issueCode();
            $endpoint = \Idno\Core\Idno::site()->config()->url . 'indieauth/token';
            $params = ['code' => $code, 'client_id' => self::CLIENT, 'redirect_uri' => self::REDIRECT, 'state' => 'abc'];

            $first = \Idno\Core\Webservice::post($endpoint, $params);
            $body = json_decode($first['content'], true);

            $this->assertEquals(200, $first['response']);
            $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $body['access_token']);
            $this->assertEquals('create', $body['scope']);

            $second = \Idno\Core\Webservice::post($endpoint, $params);

            $this->assertEquals(400, $second['response']);

            $check = \Idno\Core\Webservice::get($endpoint, [], ['Authorization: Bearer ' . $body['access_token']]);

            $this->assertEquals(200, $check['response']);
            $this->assertStringContainsString('scope=create', $check['content']);

            $wrong = \Idno\Core\Webservice::get($endpoint, [], ['Authorization: Bearer ' . str_repeat('0', 64)]);

            $this->assertEquals(404, $wrong['response']);
        }
    }
}
