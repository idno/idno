<?php

namespace Tests\Pages\Webmentions {

    use Idno\Core\Idno;

    /**
     * What the webmention endpoint refuses, and in which order. Over HTTP, so the site must be
     * running (see IDNO_DOMAIN / IDNO_PORT). Every source used here is on the loopback address,
     * which the endpoint never fetches: a mention that gets as far as the source is refused as
     * `source_not_allowed`, so that answer proves the target was accepted, and any other answer
     * proves the source was not looked at.
     */
    class EndpointRefusalTest extends \Tests\BrowserTestCase
    {
        const SOURCE = 'http://127.0.0.1/a-reply';

        protected static $member;

        public static function setUpBeforeClass(): void
        {
            parent::setUpBeforeClass();
            static::$member = static::member('wmrefuse');
        }

        /**
         * The address of a post as the running site writes it. The site takes its own address from
         * its server, which may name itself differently from this process (0.0.0.0 against localhost),
         * and a target must be written the way the site writes its own addresses.
         */
        protected function base()
        {
            $home = $this->get('/');
            if (preg_match('#^Link:\s*<(https?://[^/>]+)/#mi', $home['headers'], $match)) {
                return $match[1];
            }

            return rtrim(Idno::site()->config()->getURL(), '/');
        }

        protected function address($post)
        {
            return $this->base() . parse_url($post->getURL(), PHP_URL_PATH);
        }

        protected function mention($body, $as = null)
        {
            $response = $this->request('POST', '/webmention/', $body, $as);
            $response['json'] = json_decode($response['body'], true);

            return $response;
        }

        protected function error($source, $target, $as = null)
        {
            return $this->mention(['source' => $source, 'target' => $target], $as);
        }

        /**
         * A sender's text is in the answer: it must not be sent as a page a browser would run.
         */
        public function testARefusalIsJsonThatCannotBeRunAsAPage()
        {
            $target = $this->base() . '/<script>alert(1)</script>';
            $response = $this->error(self::SOURCE, $target);
            $this->assertSame(400, $response['status']);
            $this->assertMatchesRegularExpression('#^Content-Type:\s*application/json#mi', $response['headers']);
            $this->assertMatchesRegularExpression('#^X-Content-Type-Options:\s*nosniff#mi', $response['headers']);
            $this->assertStringNotContainsString('<', $response['body']);
            $this->assertSame('target_not_found', $response['json']['error']);
            $this->assertStringContainsString('<script>alert(1)</script>', $response['json']['error_text'], 'The text is there, as text');
        }

        public static function badAddresses()
        {
            return [
                'an array'             => ['source[]=http://127.0.0.1/a&target=http://x/'],
                'a target array'       => ['source=http://127.0.0.1/a&target[]=http://x/'],
                'no source'            => ['source=&target=http://localhost/'],
                'no target'            => ['source=http://127.0.0.1/a&target='],
                'the same address'     => ['source=http://127.0.0.1/a&target=http://127.0.0.1/a'],
                'white space'          => ['source=http://127.0.0.1/a%20b&target=http://localhost/'],
                'a line break'         => ['source=http://127.0.0.1/a%0Ab&target=http://localhost/'],
                'a control character'  => ['source=http://127.0.0.1/a%00b&target=http://localhost/'],
                'an address too long'  => ['source=http://127.0.0.1/' . 'a' . '&target=http://localhost/' . 'LONG'],
            ];
        }

        /**
         * @dataProvider badAddresses
         */
        public function testAnAddressThatIsNoAddressIsRefusedBeforeAnythingIsLookedUp($body)
        {
            $body = str_replace('LONG', str_repeat('a', 2100), $body);
            $response = $this->request('POST', '/webmention/', $this->parse($body));
            if (strpos($body, '%') !== false) {
                // (curl would encode the percent sign again)
                $response = $this->raw($body);
            }
            $this->assertSame(400, $response['status'], substr(strip_tags($response['body']), 0, 300));
            $this->assertSame('unknown_error', json_decode($response['body'], true)['error'] ?? null);
        }

        protected function parse($body)
        {
            parse_str($body, $fields);

            return $fields;
        }

        protected function raw($body)
        {
            $curl = curl_init(rtrim(Idno::site()->config()->getDisplayURL(), '/') . '/webmention/');
            curl_setopt_array($curl, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_POSTFIELDS => $body, CURLOPT_TIMEOUT => 30]);
            $response = (string) curl_exec($curl);
            $size = curl_getinfo($curl, CURLINFO_HEADER_SIZE);
            $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);

            return ['status' => $status, 'headers' => substr($response, 0, $size), 'body' => substr($response, $size)];
        }

        /**
         * A mention of a post that is there gets as far as the source: the control for the tests below.
         */
        public function testAPostThatIsThereIsAcceptedAsATarget()
        {
            $post = $this->post(static::$member);
            $this->assertSame('source_not_allowed', $this->error(self::SOURCE, $this->address($post))['json']['error']);
        }

        public static function strangers()
        {
            return [
                'another site'          => ['https://example.com'],
                'a host that begins like this one' => ['http://localhost.example.com'],
                'a host that ends like this one'   => ['http://notlocalhost'],
                'this host as user information'    => ['http://localhost@example.com'],
                'this host after a dot'            => ['http://example.com#@localhost'],
            ];
        }

        /**
         * A page of another site is no target, even when its path is a post of this one: nothing is fetched for it.
         *
         * @dataProvider strangers
         */
        public function testAHostThatIsNotThisSitesIsNoTarget($host)
        {
            $post = $this->post(static::$member);
            $path = parse_url($post->getURL(), PHP_URL_PATH);
            $this->assertSame('target_not_found', $this->error(self::SOURCE, $host . $path)['json']['error']);
        }

        public function testTheHostIsComparedIgnoringCase()
        {
            $post = $this->post(static::$member);
            $url = preg_replace_callback(
                '#^(https?://)([^/:]+)#',
                function ($m) {
                    return $m[1] . strtoupper($m[2]);
                },
                $this->address($post)
            );
            $this->assertSame('source_not_allowed', $this->error(self::SOURCE, $url)['json']['error']);
        }

        /**
         * A mention of an address that names nothing costs no request to the source.
         */
        public function testATargetThatNamesNothingIsRefusedBeforeTheSource()
        {
            $base = $this->base();
            foreach ([$base . '/view/nothing-here-' . static::marker(), $base . '/session/login', $base . '/nothing/at/all'] as $target) {
                $this->assertSame('target_not_found', $this->error(self::SOURCE, $target)['json']['error'], $target);
            }
        }

        public function testAPostThatOnlyItsOwnerMayReadIsNoTarget()
        {
            $private = $this->post(static::$member, null, 'PRIVATE');
            $this->assertSame('target_not_found', $this->error(self::SOURCE, $this->address($private))['json']['error']);
        }

        /**
         * A mention comes from another server, so a member's cookie on the request gives it no more reach:
         * the member's own private post is still no target.
         */
        public function testAMembersCookieDoesNotMakeAPrivatePostATarget()
        {
            $private = $this->post(static::$member, null, 'PRIVATE');
            $this->assertSame('target_not_found', $this->error(self::SOURCE, $this->address($private), static::$member)['json']['error']);
        }

        public function testAPageCannotMentionItself()
        {
            $post = $this->post(static::$member);
            $this->assertSame('target_not_supported', $this->error($this->address($post) . '/', $this->address($post))['json']['error']);
        }
    }

}
