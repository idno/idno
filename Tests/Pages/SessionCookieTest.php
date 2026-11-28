<?php

namespace Tests\Pages {

    use Idno\Core\Idno;

    /**
     * The session cookie is not sent by a browser with a POST or a script's request made by another
     * site (SameSite=Lax), is not readable by scripts, and says the same when logging out expires it.
     * Signing in and out still work, and so does a return from another site by a link.
     *
     * The requests are made over HTTP, so these tests need the site to be running (see
     * IDNO_DOMAIN / IDNO_PORT).
     */
    class SessionCookieTest extends \Tests\BrowserTestCase
    {

        private static $member;

        public static function setUpBeforeClass(): void
        {
            parent::setUpBeforeClass();
            static::$member = static::member('cookie');
        }

        /// The Set-Cookie lines of an answer that are for the session
        private function sessionCookies(array $answer): array
        {
            $name = preg_quote(Idno::site()->config()->sessionname, '/');
            preg_match_all('/^Set-Cookie:\s*(' . $name . '=.*)$/mi', $answer['headers'], $found);

            return array_map('trim', $found[1]);
        }

        // Catches: a session cookie a browser sends with another site's POST (login or account CSRF)
        public function testTheSessionCookieIsSameSiteLaxAndHttpOnly()
        {
            $jar = tempnam(sys_get_temp_dir(), 'idno-cookie-test-');
            static::$jars[] = $jar;
            $answer = $this->requestWithJar($jar, 'GET', '/session/login');
            $cookies = $this->sessionCookies($answer);

            $this->assertNotEmpty($cookies, 'The login page should start a session.');
            foreach ($cookies as $cookie) {
                $this->assertMatchesRegularExpression('/;\s*SameSite=Lax/i', $cookie);
                $this->assertMatchesRegularExpression('/;\s*HttpOnly/i', $cookie);
            }
        }

        // Catches: a logout whose expiring cookie has other attributes than the cookie it replaces,
        // which a browser may treat as another cookie and keep the old one
        public function testLoggingOutExpiresTheCookieWithTheSameAttributes()
        {
            $leaving = static::member('cookieout');
            $jar = $this->jar($leaving);
            $tokens = $this->tokenFields($jar, '/session/logout');
            $answer = $this->requestWithJar($jar, 'POST', '/session/logout', $tokens);
            $cookies = $this->sessionCookies($answer);

            $this->assertNotEmpty($cookies, 'Logging out should expire the session cookie.');
            foreach ($cookies as $cookie) {
                $this->assertMatchesRegularExpression('/;\s*SameSite=Lax/i', $cookie);
                $this->assertMatchesRegularExpression('/;\s*HttpOnly/i', $cookie);
            }
            $after = $this->requestWithJar($jar, 'GET', '/currentUser/?_t=json');
            $this->assertNull(json_decode($after['body'], true)['user']['uuid'] ?? null, 'The member is logged out.');
        }

        // Catches: signing in failing for a browser that kept the cookie it got before, and a
        // followed link from another site (a top-level GET) losing the member
        public function testSigningInWorksAndALinkFromAnotherSiteKeepsTheMember()
        {
            $jar = $this->jar(static::$member); // Signs in
            $answer = $this->requestWithJar($jar, 'GET', '/currentUser/?_t=json', null, ['Referer: https://other.example.org/']);

            $this->assertSame(static::$member->getUUID(), json_decode($answer['body'], true)['user']['uuid'] ?? null);
        }
    }

}
