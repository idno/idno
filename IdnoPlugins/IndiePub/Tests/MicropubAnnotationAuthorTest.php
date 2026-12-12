<?php

namespace IdnoPlugins\IndiePub\Tests {

    use Idno\Core\Idno;
    use Idno\Entities\User;
    use IdnoPlugins\Status\Status;

    /**
     * A like or a reply made through the Micropub endpoint is its token holder's. The request
     * says who the author is (a name, an address, a picture), and an address on this site is a
     * member's profile: the like or reply is then shown with that member's name and picture and
     * is theirs to remove. So the only profile of this site a request may name is its own.
     *
     * These tests ask the endpoint over HTTP, so they need the site to be running
     * (see IDNO_DOMAIN / IDNO_PORT).
     */
    class MicropubAnnotationAuthorTest extends \Tests\IdnoTestCase
    {

        /// @var User The member whose token makes the requests
        private static $holder;

        /// @var User Another member of the site
        private static $other;

        private static $token;

        private $toDelete = [];

        public static function setUpBeforeClass(): void
        {
            parent::setUpBeforeClass();

            static::$token = bin2hex(random_bytes(32));
            static::$holder = static::member('Annotation Token Holder', [
                static::$token => [
                    'me' => 'http://example.com/',
                    'redirect_uri' => 'http://client.example.com/callback',
                    'scope' => 'create',
                    'client_id' => 'http://client.example.com/',
                    'issued_at' => time(),
                ],
            ]);
            static::$other = static::member('Another Member');
        }

        public static function tearDownAfterClass(): void
        {
            foreach ([static::$holder, static::$other] as $member) {
                if ($member) {
                    $member->delete();
                }
            }
            static::$holder = static::$other = null;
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
            $old = $this->swapUser(static::$other);
            foreach ($this->toDelete as $entity) {
                $entity->delete();
            }
            $this->toDelete = [];
            $this->swapUser($old);
        }

        // A member must not be able to post a like or a reply that appears as another member's,
        // with that member's name and picture, and that the other member is taken to have made.
        public function testAMemberCannotPostALikeOrReplyAsAnotherMember()
        {
            $site = $this->siteAddress();
            $profile = $site . 'profile/' . static::$other->getHandle();
            $addresses = [
                $profile,
                $profile . '/',
                preg_replace('#^http://#', 'https://', $profile),
                $site . 'view/' . static::$other->getID(),
            ];
            foreach (['like', 'reply'] as $type) {
                foreach ($addresses as $address) {
                    $post = $this->post();
                    $result = $this->annotate($post, $type, $address);

                    $this->assertEquals(400, $result['status'], "$type as $address");
                    $this->assertEquals('invalid_request', json_decode($result['body'], true)['error'] ?? null, "$type as $address");
                    $this->assertSame([], Status::getByID($post->getID())->getAnnotations($type), "No $type should have been stored for $address.");
                }
            }
        }

        // A client that names its own member, or an author elsewhere on the web, still gets its like or reply stored.
        public function testALikeOrReplyByTheTokenHolderOrARemoteAuthorIsStored()
        {
            $own = $this->siteAddress() . 'profile/' . static::$holder->getHandle();
            foreach (['like', 'reply'] as $type) {
                foreach ([$own => $own, $own . '/' => $own, 'https://author.example.com/' => 'https://author.example.com/'] as $address => $stored) {
                    $post = $this->post();
                    $result = $this->annotate($post, $type, $address);
                    $this->assertEquals(204, $result['status'], "$type as $address");

                    $annotations = array_values(Status::getByID($post->getID())->getAnnotations($type));
                    $this->assertCount(1, $annotations, "$type as $address");
                    $this->assertSame($stored, $annotations[0]['owner_url']);
                }
            }
        }

        // -----------------------------------------------------------------
        // Helpers
        // -----------------------------------------------------------------

        private static function member($name, array $tokens = [])
        {
            $user = new User();
            $user->handle = 'mpannotation' . substr(md5(rand() . microtime(true)), 0, 8);
            $user->email = $user->handle . '@example.com';
            $user->setPassword(bin2hex(random_bytes(12)));
            $user->setTitle($name);
            if ($tokens) {
                $user->indieauth_tokens = $tokens;
            }
            $user->save(true);

            return $user;
        }

        /**
         * A public post of the other member
         */
        private function post()
        {
            $old = $this->swapUser(static::$other);
            $status = new Status();
            $status->body = 'mpannotationmarker' . md5(rand() . microtime(true));
            $status->setAccess('PUBLIC');
            $this->assertNotEmpty($status->save(), 'The status should have been saved.');
            $this->toDelete[] = $status;
            $this->swapUser($old);

            return $status;
        }

        /**
         * The address the running site knows itself by, which is what it compares an author's
         * address with: the web server of a test site may give it another name than the tests use.
         */
        private function siteAddress()
        {
            $config = json_decode($this->micropub('GET', '?q=config')['body'], true);
            $this->assertIsArray($config, 'The endpoint should describe itself.');
            $this->assertStringEndsWith('micropub/endpoint', (string) ($config['media-endpoint'] ?? ''));

            return substr($config['media-endpoint'], 0, -strlen('micropub/endpoint'));
        }

        /**
         * Ask the Micropub endpoint, with the holder's token, for a like or a reply by the author at $author
         */
        private function annotate(Status $post, $type, $author)
        {
            return $this->micropub('POST', '', [
                'h' => 'annotation',
                'url' => $post->getURL(),
                'type' => $type,
                'content' => 'A few words',
                'username' => 'A name the client sent',
                'userurl' => $author,
                'userphoto' => 'https://author.example.com/picture.png',
            ]);
        }

        private function micropub($method, $query, ?array $fields = null)
        {
            $curl = curl_init(Idno::site()->config()->getURL() . 'micropub/endpoint' . $query);
            curl_setopt($curl, CURLOPT_CUSTOMREQUEST, $method);
            curl_setopt($curl, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($curl, CURLOPT_FOLLOWLOCATION, false);
            curl_setopt($curl, CURLOPT_TIMEOUT, 30);
            if ($fields !== null) {
                curl_setopt($curl, CURLOPT_POSTFIELDS, http_build_query($fields));
            }
            curl_setopt($curl, CURLOPT_HTTPHEADER, ['Authorization: Bearer ' . static::$token]);
            $body = (string) curl_exec($curl);
            $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
            unset($curl);

            return ['status' => $status, 'body' => $body];
        }
    }

}
