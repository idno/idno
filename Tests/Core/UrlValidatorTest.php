<?php

namespace Tests\Core {

    use Idno\Core\UrlValidator;

    /**
     * Checks the address validators: which addresses may be fetched, which are public, and which a page may print in a link or a WebSub hub setting.
     */
    class UrlValidatorTest extends \Tests\IdnoTestCase
    {

        /**
         * Addresses (and values that are not addresses) that must never be fetched: wrong scheme, local or private hosts, malformed values.
         */
        public static function unsafeUrlProvider(): array
        {
            return [
                'empty string'          => [''],
                'not a string'          => [null],
                'not a URL'             => ['not a url'],
                'file scheme'           => ['file:///etc/passwd'],
                'gopher scheme'         => ['gopher://127.0.0.1:6379/_INFO'],
                'ftp scheme'            => ['ftp://example.com/file'],
                'loopback IPv4'         => ['http://127.0.0.1/'],
                'loopback with port'    => ['http://127.0.0.1:8080/admin'],
                'localhost'             => ['http://localhost/'],
                'private 10/8'          => ['http://10.0.0.1/'],
                'private 172.16/12'     => ['http://172.16.0.1/'],
                'private 192.168/16'    => ['http://192.168.1.1/'],
                'link-local metadata'   => ['http://169.254.169.254/latest/meta-data/'],
                'unspecified'           => ['http://0.0.0.0/'],
                'carrier-grade NAT'     => ['http://100.64.0.1/'],
                'loopback IPv6'         => ['http://[::1]/'],
                'IPv4-mapped IPv6'      => ['http://[::ffff:127.0.0.1]/'],
                'unique local IPv6'     => ['http://[fd00::1]/'],
                'link-local IPv6'       => ['http://[fe80::1]/'],
                'embedded credentials'  => ['http://user:pass@93.184.216.34/'],
                'unresolvable host'     => ['http://this-host-does-not-exist.invalid/'],
            ];
        }

        /**
         * @dataProvider unsafeUrlProvider
         * @param mixed $url The address or value to refuse
         */
        public function testUnsafeUrlsAreRejected($url)
        {
            $this->assertFalse(UrlValidator::isSafeUrl($url), 'URL should be rejected: ' . json_encode($url));
        }

        public function testPublicIpLiteralsAreAccepted()
        {
            // IP literals, so that the test doesn't depend on DNS
            $this->assertTrue(UrlValidator::isSafeUrl('http://93.184.216.34/'));
            $this->assertTrue(UrlValidator::isSafeUrl('https://93.184.216.34:8443/path?query=1'));
            $this->assertTrue(UrlValidator::isSafeUrl('https://[2606:2800:220:1:248:1893:25c8:1946]/'));
        }

        public function testSafeAddressesAreTheAddressesOfTheHost()
        {
            $this->assertSame(['93.184.216.34'], UrlValidator::safeAddresses('https://93.184.216.34:8443/path'));
            $this->assertSame(['2606:2800:220:1:248:1893:25c8:1946'], UrlValidator::safeAddresses('https://[2606:2800:220:1:248:1893:25c8:1946]/'));
        }

        /**
         * @dataProvider unsafeUrlProvider
         * @param mixed $url The address or value to refuse
         */
        public function testUnsafeUrlsHaveNoSafeAddresses($url)
        {
            $this->assertSame([], UrlValidator::safeAddresses($url));
        }

        public function testIsPublicIp()
        {
            $this->assertTrue(UrlValidator::isPublicIp('93.184.216.34'));
            $this->assertTrue(UrlValidator::isPublicIp('2606:2800:220:1:248:1893:25c8:1946'));

            $this->assertFalse(UrlValidator::isPublicIp('127.0.0.1'));
            $this->assertFalse(UrlValidator::isPublicIp('10.1.2.3'));
            $this->assertFalse(UrlValidator::isPublicIp('192.168.0.10'));
            $this->assertFalse(UrlValidator::isPublicIp('169.254.169.254'));
            $this->assertFalse(UrlValidator::isPublicIp('100.127.255.254'));
            $this->assertFalse(UrlValidator::isPublicIp('::1'));
            $this->assertFalse(UrlValidator::isPublicIp('::ffff:10.0.0.1'));
            $this->assertFalse(UrlValidator::isPublicIp('not an ip'));
        }

        /**
         * Addresses `httpUrl()` keeps unchanged, each with what it returns.
         */
        public static function printableUrlProvider(): array
        {
            return [
                ['http://example.com/', 'http://example.com/'],
                ['https://example.com/a?b=1&c=2#d', 'https://example.com/a?b=1&c=2#d'],
                ['HTTPS://Example.com/O\'Brien.jpg', 'HTTPS://Example.com/O\'Brien.jpg'],
                ['//cdn.example.com/a.png', '//cdn.example.com/a.png'],
                // a host or a first letter of any kind: none is refused for its spelling
                ['https://shoreline.example/ana', 'https://shoreline.example/ana'],
                ['http://s.example/', 'http://s.example/'],
                ['https://xn--caf-dma.example/', 'https://xn--caf-dma.example/'],
                ["  http://example.com/ \n", 'http://example.com/'],
                // Hosts that begin with "s" were once refused (see hostFirstCharacterProvider())
                ['https://substack.com/@someone', 'https://substack.com/@someone'],
                ['https://stackoverflow.com/questions/1', 'https://stackoverflow.com/questions/1'],
                ['https://social.example/@user', 'https://social.example/@user'],
                ['//s.example/x', '//s.example/x'],
                ['HTTPS://Sx.example/', 'HTTPS://Sx.example/'],
                ['HTTPS://Social.Example/@User', 'HTTPS://Social.Example/@User'],
                ['//static.example.com/a.png', '//static.example.com/a.png'],
                'the letter s alone' => ['https://s', 'https://s'],
                'user name'          => ['https://sam@example.com/', 'https://sam@example.com/'],
                'user and password'  => ['https://sam:secret@example.com/', 'https://sam:secret@example.com/'],
                'port'               => ['http://example.com:8080/a', 'http://example.com:8080/a'],
                'IPv4'               => ['http://203.0.113.7/a', 'http://203.0.113.7/a'],
                'IPv6'               => ['http://[2001:db8::1]/a', 'http://[2001:db8::1]/a'],
                'IPv6 and port'      => ['https://[2001:db8::5]:8443/', 'https://[2001:db8::5]:8443/'],
                'IDN host'           => ['https://straße.example/', 'https://straße.example/'],
                'IDN host, Cyrillic' => ['https://сайт.example/', 'https://сайт.example/'],
                'punycode host'      => ['https://xn--strae-oqa.example/', 'https://xn--strae-oqa.example/'],
                'backslash later'    => ['https://example.com/a\\b', 'https://example.com/a\\b'],
                's in the path'      => ['https://example.com/s/s?s=s#s', 'https://example.com/s/s?s=s#s'],
            ];
        }

        /**
         * A host may begin with any letter or digit. The pattern in httpUrl() once
         * refused the letter "s": the white space class reached the regular expression
         * engine as an escaped backslash followed by the letter s.
         */
        public static function hostFirstCharacterProvider(): array
        {
            $cases = [];
            foreach (array_merge(range('a', 'z'), range('A', 'Z'), range('0', '9')) as $character) {
                $character = (string) $character;
                foreach (['http://', 'https://', 'HTTPS://', '//'] as $start) {
                    $cases[$start . $character] = [$start . $character . 'ite.example/' . $character . '?' . $character . '=1'];
                }
            }

            return $cases;
        }

        /**
         * @dataProvider hostFirstCharacterProvider
         * @param string $url An address whose host begins with the character under test
         */
        public function testHttpUrlAcceptsAHostThatBeginsWithAnyLetterOrDigit($url)
        {
            $this->assertSame($url, UrlValidator::httpUrl($url));
        }

        /**
         * Every character of printable ASCII, as the first character of the host and
         * later in the address: only the ones a URL cannot contain are refused, and at
         * the start of the host a slash or a backslash, which leave no host.
         */
        public static function asciiCharacterProvider(): array
        {
            $cases = [];
            for ($code = 0x21; $code <= 0x7e; $code++) {
                $character = chr($code);
                $never = in_array($character, ['"', '<', '>', '`'], true);
                $cases['first, 0x' . dechex($code)] = [
                    'https://' . $character . 'ite.example/',
                    !$never && $character !== '/' && $character !== '\\',
                ];
                $cases['later, 0x' . dechex($code)] = ['https://example.com/a' . $character . 'b', !$never];
            }

            return $cases;
        }

        /**
         * @dataProvider asciiCharacterProvider
         * @param string $url An address holding the character under test
         * @param bool $accepted Whether `httpUrl()` should keep the address
         */
        public function testHttpUrlRefusesOnlyTheCharactersItNames($url, $accepted)
        {
            $this->assertSame($accepted ? $url : '', UrlValidator::httpUrl($url));
        }

        /**
         * White space and control characters are refused anywhere inside the address.
         */
        public static function controlCharacterProvider(): array
        {
            $cases = [];
            foreach (array_merge(range(0x00, 0x20), [0x7f]) as $code) {
                $cases['first, 0x' . dechex($code)] = ['https://' . chr($code) . 'ite.example/'];
                $cases['later, 0x' . dechex($code)] = ['https://example.com/a' . chr($code) . 'b'];
            }

            return $cases;
        }

        /**
         * @dataProvider controlCharacterProvider
         * @param string $url An address holding a white space or control character
         */
        public function testHttpUrlRefusesWhiteSpaceAndControlCharacters($url)
        {
            $this->assertSame('', UrlValidator::httpUrl($url));
        }

        /**
         * @dataProvider printableUrlProvider
         * @param string $url The address to clean
         * @param string $expected What `httpUrl()` returns for it
         */
        public function testHttpUrlKeepsHttpAndHttpsAddresses($url, $expected)
        {
            $this->assertSame($expected, UrlValidator::httpUrl($url));
        }

        /**
         * Addresses `httpUrl()` refuses, such as scripts and other schemes.
         */
        public static function unprintableUrlProvider(): array
        {
            return [
                'javascript'        => ['javascript:alert(1)'],
                'mixed case'        => ['JaVaScRiPt:alert(1)'],
                'data'              => ['data:text/html,<script>alert(1)</script>'],
                'vbscript'          => ['vbscript:msgbox(1)'],
                'file'              => ['file:///etc/passwd'],
                'ftp'               => ['ftp://example.com/'],
                'relative'          => ['/a/b'],
                'no host'           => ['http:///a'],
                'scheme only'       => ['https://'],
                'one slash'         => ['http:/example.com'],
                'backslashes'       => ['http:\\\\example.com'],
                'backslash first'   => ['http://\\example.com/'],
                'backslash, no scheme' => ['//\\example.com/'],
                'three slashes'     => ['///example.com/'],
                'slash, backslash'  => ['/\\example.com/'],
                'space first'       => ['http:// example.com/'],
                'tab first'         => ["http://\texample.com/"],
                'quote first'       => ['http://"example.com/'],
                'bracket first'     => ['http://<example.com/'],
                'backtick first'    => ['http://`example.com/'],
                'no host, no scheme' => ['//'],
                'javascript, slashes' => ['javascript://example.com/%0aalert(1)'],
                'javascript, s host' => ['javascript://s.example/%0aalert(1)'],
                'data, s host'      => ['data://s.example/'],
                'https twice'       => ['httpss://s.example/'],
                'line after'        => ["javascript:alert(1)\nhttps://s.example/"],
                'double quote'      => ['http://example.com/"onmouseover="alert(1)'],
                'angle brackets'    => ['http://example.com/<script>'],
                'backtick'          => ['http://example.com/`a`'],
                'space'             => ['http://example.com/a b'],
                'line break'        => ["http://example.com/a\nb"],
                'tab in the scheme' => ["java\tscript:alert(1)"],
                'leading control'   => ["\x01javascript:alert(1)"],
                'null byte'         => ["http://example.com/\0a"],
                'text before'       => ['x http://example.com/'],
                'empty'             => [''],
                'null'              => [null],
                'array'             => [['http://example.com/']],
                'number'            => [0],
            ];
        }

        /**
         * @dataProvider unprintableUrlProvider
         * @param string $url An address `httpUrl()` must not return
         */
        public function testHttpUrlRefusesEverythingElse($url)
        {
            $this->assertSame('', UrlValidator::httpUrl($url));
        }

        /**
         * WebSub hub values, each with what `hubUrl()` returns: the address itself when it is acceptable, an empty string when it is not.
         */
        public static function hubs(): array
        {
            return [
                'an https address'                      => ['https://hub.example/websub', 'https://hub.example/websub'],
                'an http address with a port'           => ['http://hub.example:8080/', 'http://hub.example:8080/'],
                'a local address, on purpose'           => ['http://127.0.0.1:8000/hub', 'http://127.0.0.1:8000/hub'],
                'a private address, on purpose'         => ['https://192.168.1.10/hub', 'https://192.168.1.10/hub'],
                'user information'                      => ['https://user:secret@hub.example/', ''],
                'a user name alone'                     => ['https://user@hub.example/', ''],
                'an @ later in the address'             => ['https://hub.example/a@b', 'https://hub.example/a@b'],
                'a scheme-relative address'             => ['//hub.example/', ''],
                'a script'                              => ['javascript:alert(1)', ''],
                'a bracket'                             => ['https://hub.example/>x', ''],
                'a quote'                               => ['https://hub.example/"x', ''],
                'a line break'                          => ["https://hub.example/\r\nX: y", ''],
                'white space around it'                 => [' https://hub.example/', ''],
                'not a string'                          => [['https://hub.example/'], ''],
                'exactly 2000 bytes'                    => ['https://hub.example/' . str_repeat('a', 1980), 'https://hub.example/' . str_repeat('a', 1980)],
                'over 2000 bytes'                       => ['https://hub.example/' . str_repeat('a', 1981), ''],
            ];
        }

        /**
         * A hub is written into a `Link` header on every page and printed in the page, so it must hold nothing that ends a header or an attribute, no
         * user name or password (they would be public), and nothing absurdly long. A private or local address IS accepted on purpose: the hub is an address
         * the administrator configured, which the site's own client pings.
         *
         * @dataProvider hubs
         * @param mixed $url The value given as the hub
         */
        public function testHubUrlAcceptsAPlainWebAddressOnly($url, string $expected)
        {
            $this->assertSame($expected, UrlValidator::hubUrl($url));
        }
    }

}
