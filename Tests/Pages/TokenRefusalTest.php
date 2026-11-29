<?php

namespace Tests\Pages {

    use Idno\Core\Idno;
    use Idno\Entities\User;

    /**
     * A PUT or DELETE with no valid form token is an ordinary refusal: the site's 403 page, in the
     * template type of the request, with nothing changed. It was an exception, which drew the 500
     * page and mailed the administrator, so anyone could make a site write to its administrator by
     * sending such a request to any page. A DELETE with a valid token still deletes.
     *
     * The requests are made over HTTP, so these tests need the site to be running (see
     * IDNO_DOMAIN / IDNO_PORT).
     */
    class TokenRefusalTest extends \Tests\BrowserTestCase
    {

        private static $owner;
        private $sink;
        private $savedNotify;

        public static function setUpBeforeClass(): void
        {
            parent::setUpBeforeClass();
            static::$owner = static::member('tokown');
        }

        protected function setUp(): void
        {
            parent::setUp();
            $this->sink = \Tests\SmtpSink::start();
            $this->sink->configure();
            $this->savedNotify = Idno::site()->config()->oops_notify;
            Idno::site()->config()->oops_notify = ['admin@example.com'];
            Idno::site()->config()->save();
        }

        protected function tearDown(): void
        {
            Idno::site()->config()->oops_notify = $this->savedNotify;
            Idno::site()->config()->save();
            $this->sink->stop();
            parent::tearDown();
        }

        private function newPost()
        {
            $post = $this->post(static::$owner);

            return [$post, '/view/' . $post->getID()];
        }

        private function exists($post)
        {
            Idno::site()->db()->setIgnoreAccess(true);
            $found = \Idno\Common\Entity::getByID($post->getID());
            Idno::site()->db()->setIgnoreAccess(false);

            return (bool) $found;
        }

        public function methods(): array
        {
            return [['PUT'], ['DELETE']];
        }

        /**
         * @dataProvider methods
         */
        public function testAnUnauthenticatedRequestWithNoTokenIsRefusedAndNothingIsMailed($method)
        {
            list($post, $path) = $this->newPost();

            foreach ([[], ['X-Requested-With: XMLHttpRequest'], ['Accept: application/json']] as $headers) {
                $answer = $this->request($method, $path, null, null, $headers);
                $this->assertEquals(403, $answer['status'], "A $method with no form token should get the 403 page.");
            }
            $this->assertTrue($this->exists($post), "A $method with no token must not change the post.");
            $this->assertSame([], $this->sink->messages(), "A $method with no token must not mail the administrator.");
        }

        public function testAMemberWithABadTokenIsRefusedToo()
        {
            list($post, $path) = $this->newPost();
            $bad = ['__bTs' => time(), '__bTk' => 'nonsense', '__bTa' => 'x'];

            $answer = $this->request('DELETE', $path . '?' . http_build_query($bad), null, static::$owner);

            $this->assertEquals(403, $answer['status']);
            $this->assertTrue($this->exists($post));
            $this->assertSame([], $this->sink->messages());
        }

        public function testADeleteWithAValidTokenStillDeletes()
        {
            list($post, $path) = $this->newPost();
            $jar = $this->jar(static::$owner);
            $token = $this->tokenFields($jar, $path);

            $this->requestWithJar($jar, 'DELETE', $path . '?' . http_build_query($token));

            $this->assertFalse($this->exists($post));
        }
    }

}
