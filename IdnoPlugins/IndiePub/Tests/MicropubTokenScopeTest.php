<?php

namespace IdnoPlugins\IndiePub\Tests {

    use Idno\Core\Idno;
    use Idno\Entities\User;
    use IdnoPlugins\IndiePub\Service\Grant;
    use IdnoPlugins\IndiePub\Service\Tokens;

    /**
     * A member approves an IndieAuth client for a scope, and the access token is stored with it. The Micropub endpoint holds a token to that scope: a
     * client approved to sign in ("profile") or to read must not be able to publish, delete or upload as the member.
     *
     * These tests ask the endpoint over HTTP, so they need the site to be running (see IDNO_DOMAIN / IDNO_PORT).
     */
    class MicropubTokenScopeTest extends \Tests\IdnoTestCase
    {

        /// @var User
        private static $member;

        /// Access tokens of the test user, by the name of what they were approved for
        private static $tokens = [];

        private $toDelete = [];

        public static function setUpBeforeClass(): void
        {
            parent::setUpBeforeClass();

            $user = new User();
            $user->handle = 'micropubscope' . substr(md5(rand() . microtime(true)), 0, 8);
            $user->email = $user->handle . '@example.com';
            $user->setPassword(bin2hex(random_bytes(12)));
            $user->setTitle('Micropub Scope Test User');
            $user->save(true);

            $tokens = Idno::container()->get(Tokens::class);
            foreach (['profile' => 'profile email', 'read' => 'read', 'draft' => 'draft', 'create' => 'create', 'post' => 'post', 'update' => 'update', 'delete' => 'delete', 'media' => 'media', 'empty' => ''] as $name => $scope) {
                static::$tokens[$name] = $tokens->issue($user, new Grant((string) $user->getUUID(), 'http://example.com/', 'http://client.example.com/', 'http://client.example.com/callback', $scope));
            }
            // A token as the earliest versions stored it, with no scope at all
            static::$tokens['none'] = $tokens->issue($user, new Grant((string) $user->getUUID(), 'http://example.com/', 'http://client.example.com/', 'http://client.example.com/callback', 'create'));
            $stored = $user->indieauth_tokens;
            unset($stored[static::$tokens['none']]['scope']);
            $user->indieauth_tokens = $stored;
            $user->save(true);

            static::$member = $user;
        }

        public static function tearDownAfterClass(): void
        {
            if (static::$member) {
                static::$member->delete();
                static::$member = null;
            }
            parent::tearDownAfterClass();
        }

        protected function setUp(): void
        {
            if (!Idno::site()->plugins()->get('IndiePub') || !Idno::site()->plugins()->get('Status')) {
                $this->markTestSkipped('The IndiePub and Status plugins are not both enabled.');
            }
        }

        protected function tearDown(): void
        {
            $old = $this->swapUser(static::$member);
            foreach (array_merge($this->toDelete, $this->statuses()) as $entity) {
                $entity->delete();
            }
            $this->toDelete = [];
            $this->swapUser($old);
        }

        // A client approved only to sign in, to read, or for a scope the endpoint cannot act on must not publish, delete, upload or learn the member's syndication accounts.
        public function testATokenWithoutAMicropubWriteScopeChangesNothing()
        {
            foreach (['profile', 'read', 'draft'] as $name) {
                $marker = $this->marker();
                $this->assertRefusedForScope($this->micropub($name, ['h' => 'entry', 'content' => $marker]), "$name: create");
                $this->assertFalse($this->statusExists($marker), "A token approved for \"$name\" must not publish.");

                $marker = $this->marker();
                $body = json_encode(['type' => ['h-entry'], 'properties' => ['content' => [$marker]]]);
                $this->assertRefusedForScope($this->micropub($name, $body, ['Content-Type: application/json']), "$name: create from JSON");
                $this->assertFalse($this->statusExists($marker), "A token approved for \"$name\" must not publish from JSON.");

                $status = $this->createStatus();
                $this->assertRefusedForScope($this->micropub($name, ['h' => 'annotation', 'type' => 'like', 'url' => $status->getUUID()]), "$name: annotation");
                $this->assertRefusedForScope($this->micropub($name, ['action' => 'delete', 'url' => $status->getUUID()]), "$name: delete");
                $this->assertNotEmpty(\IdnoPlugins\Status\Status::getByID($status->getID()), "A token approved for \"$name\" must not delete.");

                $upload = $this->upload($name);
                $this->assertRefusedForScope($upload, "$name: upload");
                $this->assertStringNotContainsString('/file/', $upload['headers'], "A token approved for \"$name\" must not store a file.");
            }

            foreach (['profile', 'read'] as $name) {
                $this->assertRefusedForScope($this->micropub($name, null, [], 'GET', '?q=config'), "$name: q=config");
            }
        }

        // A client approved to publish must not be able to delete the member's posts.
        public function testACreateTokenCreatesAndDoesNotDelete()
        {
            foreach (['create', 'post'] as $name) {
                $marker = $this->marker();
                $created = $this->micropub($name, ['h' => 'entry', 'content' => $marker]);

                $this->assertEquals(201, $created['status'], "A token approved for \"$name\" should publish.");
                $this->assertTrue($this->statusExists($marker));

                $status = $this->createStatus();
                $this->assertRefusedForScope($this->micropub($name, ['action' => 'delete', 'url' => $status->getUUID()]), "$name: delete");
                $this->assertNotEmpty(\IdnoPlugins\Status\Status::getByID($status->getID()), "A token approved for \"$name\" must not delete.");
            }
        }

        // A client approved to delete must be able to, and must not publish with that approval.
        public function testADeleteTokenDeletesAndDoesNotCreate()
        {
            $status = $this->createStatus();
            $deleted = $this->micropub('delete', ['action' => 'delete', 'url' => $status->getUUID()]);

            $this->assertEquals(204, $deleted['status']);
            $this->assertEmpty(\IdnoPlugins\Status\Status::getByID($status->getID()));

            $marker = $this->marker();
            $this->assertRefusedForScope($this->micropub('delete', ['h' => 'entry', 'content' => $marker]), 'delete: create');
            $this->assertFalse($this->statusExists($marker));
        }

        // The endpoint has no update or undelete: a token without the scope is told it lacks the scope, and one with it is told the action is not there, as before.
        public function testUpdateAndUndeleteAskForTheirScopeFirst()
        {
            $status = $this->createStatus();
            $update = ['action' => 'update', 'url' => $status->getUUID(), 'replace' => ['content' => ['changed']]];

            $this->assertRefusedForScope($this->micropub('create', $update), 'create: update');
            $this->assertRefusedForScope($this->micropub('create', ['action' => 'undelete', 'url' => $status->getUUID()]), 'create: undelete');
            $this->assertEquals(501, $this->micropub('update', $update)['status']);
            $this->assertEquals(501, $this->micropub('delete', ['action' => 'undelete', 'url' => $status->getUUID()])['status']);
        }

        // A file is taken from a client approved for media or to publish, and from no other.
        public function testTheMediaEndpointTakesMediaOrCreate()
        {
            foreach (['media', 'create', 'post'] as $name) {
                $upload = $this->upload($name);

                $this->assertEquals(201, $upload['status'], "A token approved for \"$name\" should upload a file.");
                $this->assertMatchesRegularExpression('#^Location: \S+/file/([0-9a-f]+)#mi', $upload['headers']);
                $this->deleteUploaded($upload);
            }

            foreach (['delete', 'update'] as $name) {
                $upload = $this->upload($name);

                $this->assertRefusedForScope($upload, "$name: upload");
                $this->assertStringNotContainsString('/file/', $upload['headers']);
            }

            $marker = $this->marker();
            $this->assertRefusedForScope($this->micropub('media', ['h' => 'entry', 'content' => $marker]), 'media: create');
            $this->assertFalse($this->statusExists($marker), 'A token approved for media must not publish.');
        }

        // A client asks what the endpoint can do before it posts: any Micropub scope is enough.
        public function testAQueryIsAnsweredForAnyMicropubScope()
        {
            foreach (['create', 'post', 'update', 'delete', 'media', 'draft'] as $name) {
                $config = $this->micropub($name, null, [], 'GET', '?q=config');

                $this->assertEquals(200, $config['status'], "A token approved for \"$name\" should be told the configuration.");
                $this->assertArrayHasKey('media-endpoint', (array) json_decode($config['body'], true));
            }
        }

        // Clients approved before the scope was checked must not stop working: a token stored with no scope, or an empty one, does what every token did.
        public function testATokenStoredWithNoScopeKeepsWorking()
        {
            foreach (['none', 'empty'] as $name) {
                $marker = $this->marker();
                $created = $this->micropub($name, ['h' => 'entry', 'content' => $marker]);

                $this->assertEquals(201, $created['status'], "$name: create");
                $this->assertTrue($this->statusExists($marker));

                $status = $this->createStatus();
                $this->assertEquals(204, $this->micropub($name, ['action' => 'delete', 'url' => $status->getUUID()])['status'], "$name: delete");

                $upload = $this->upload($name);
                $this->assertEquals(201, $upload['status'], "$name: upload");
                $this->deleteUploaded($upload);

                $this->assertEquals(200, $this->micropub($name, null, [], 'GET', '?q=config')['status'], "$name: q=config");
            }
        }

        // -----------------------------------------------------------------
        // Helpers
        // -----------------------------------------------------------------

        private function assertRefusedForScope(array $result, $what)
        {
            $this->assertEquals(403, $result['status'], $what);
            $this->assertEquals('insufficient_scope', json_decode($result['body'], true)['error'] ?? null, $what);
        }

        /**
         * Ask the Micropub endpoint with one of the test user's tokens
         */
        private function micropub($token, $body, array $headers = [], $method = 'POST', $query = '')
        {
            $headers[] = 'Authorization: Bearer ' . static::$tokens[$token];

            return $this->request($method, 'micropub/endpoint' . $query, $body, $headers);
        }

        /**
         * Send a small picture to the media endpoint
         */
        private function upload($token)
        {
            $file = tempnam(sys_get_temp_dir(), 'idno-micropub-scope-');
            file_put_contents($file, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg=='));

            try {
                return $this->micropub($token, ['file' => new \CURLFile($file, 'image/png', 'picture.png')]);
            } finally {
                unlink($file);
            }
        }

        private function deleteUploaded(array $upload)
        {
            if (preg_match('#^Location: \S+/file/([0-9a-f]+)#mi', $upload['headers'], $match)) {
                $file = \Idno\Entities\File::getByID($match[1]);
                if ($file) {
                    $file->delete();
                }
            }
        }

        private function marker()
        {
            return 'micropubscopemarker' . md5(rand() . microtime(true));
        }

        private function statuses()
        {
            Idno::site()->db()->setIgnoreAccess(true);
            $statuses = \IdnoPlugins\Status\Status::get(['owner' => static::$member->getUUID()], [], 100);
            Idno::site()->db()->setIgnoreAccess(false);

            return $statuses ?: [];
        }

        private function statusExists($marker)
        {
            foreach ($this->statuses() as $status) {
                if (strpos((string) $status->body, $marker) !== false) {
                    return true;
                }
            }

            return false;
        }

        private function createStatus()
        {
            $old = $this->swapUser(static::$member);
            $status = new \IdnoPlugins\Status\Status();
            $status->body = $this->marker();
            $status->setAccess('PUBLIC');
            $this->assertNotEmpty($status->save(), 'The status should have been saved.');
            $this->toDelete[] = $status;
            $this->swapUser($old);

            return $status;
        }

        /**
         * Make a request over HTTP, with no cookies.
         *
         * @return array 'status', 'headers' and 'body'
         */
        private function request($method, $path, $body = null, array $headers = [])
        {
            $curl = curl_init(Idno::site()->config()->getURL() . $path);
            curl_setopt($curl, CURLOPT_CUSTOMREQUEST, $method);
            curl_setopt($curl, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($curl, CURLOPT_HEADER, true);
            curl_setopt($curl, CURLOPT_FOLLOWLOCATION, false);
            curl_setopt($curl, CURLOPT_TIMEOUT, 30);
            if ($body !== null) {
                $multipart = is_array($body) && array_filter($body, 'is_object');
                curl_setopt($curl, CURLOPT_POSTFIELDS, is_array($body) && !$multipart ? http_build_query($body) : $body);
            }
            if ($headers) {
                curl_setopt($curl, CURLOPT_HTTPHEADER, $headers);
            }
            $response = (string) curl_exec($curl);
            $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
            $headerSize = curl_getinfo($curl, CURLINFO_HEADER_SIZE);
            unset($curl);

            return ['status' => $status, 'headers' => substr($response, 0, $headerSize), 'body' => substr($response, $headerSize)];
        }
    }

}
