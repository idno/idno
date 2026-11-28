<?php

namespace Tests\Core {

    class EnglishTest extends \Idno\Core\ArrayKeyTranslation
    {

        public function getStrings()
        {
            return [
                'Hello!' => 'Hello!'
            ];
        }

    }

    class FrenchTest extends \Idno\Core\ArrayKeyTranslation
    {

        public function getStrings()
        {
            return [
                'Hello!' => 'Bonjour!'
            ];
        }

    }

    class LanguageTest extends \Tests\IdnoTestCase
    {

        public function testLanguageString()
        {

            $english = new \Idno\Core\Language('en_GB');
            $french = new \Idno\Core\Language('fr_FR');

            $english->register(new EnglishTest('en_GB'));
            $english->register(new FrenchTest('fr_FR'));

            $french->register(new EnglishTest('en_GB'));
            $french->register(new FrenchTest('fr_FR'));

            $txt = $english->_('Hello!');
            $this->assertNotEmpty($txt, 'A translation for "Hello!" should have been found in the English language.');
            $txt2 = $french->_('Hello!');
            $this->assertNotEmpty($txt2, 'A translation for "Hello!" should have been found in the French language.');
            $this->assertNotEquals($french->_('Hello!'), $english->_('Hello!'), 'The English translation should not have been the same as the French translation of "Hello!".');
        }

        public function testTranslationFallback()
        {
            $lang = new \Idno\Core\Language('en_US');

            // With no translations registered, should return the original string
            $result = $lang->_('Untranslated string');
            $this->assertEquals('Untranslated string', $result);
        }

        public function testTranslationFallbackReturnsFalse()
        {
            $lang = new \Idno\Core\Language('en_US');

            // With failover=false, should return false for missing translation
            $result = $lang->getTranslation('Missing string', false);
            $this->assertFalse($result);
        }

        public function testSubstitution()
        {
            $lang = new \Idno\Core\Language('en_US');

            $result = $lang->_('Hello %s, you have %d messages', ['World', 5]);
            $this->assertEquals('Hello World, you have 5 messages', $result);
        }

        public function testHtmlEscaping()
        {
            $lang = new \Idno\Core\Language('en_US');

            $result = $lang->esc_('Hello <b>%s</b>', ['<script>alert("xss")</script>']);
            $this->assertStringNotContainsString('<script>', $result);
            $this->assertStringContainsString('&lt;script&gt;', $result);
        }

        public function testGetLanguage()
        {
            $lang = new \Idno\Core\Language('fr_FR');
            $this->assertEquals('fr_FR', $lang->getLanguage());
        }

        public function testRegisterOnlyAcceptsMatchingLanguage()
        {
            $english = new \Idno\Core\Language('en_GB');

            // Register French translation for English language - should be ignored
            $english->register(new FrenchTest('fr_FR'));

            // Should return fallback since French translation was rejected
            $result = $english->_('Hello!');
            $this->assertEquals('Hello!', $result);
        }

        public function testMagicGet()
        {
            $lang = new \Idno\Core\Language('en_GB');
            $lang->register(new EnglishTest('en_GB'));

            // __get should work like get()
            $result = $lang->{'Hello!'};
            $this->assertEquals('Hello!', $result);
        }

        public function testUncurlQuotes()
        {
            $lang = new \Idno\Core\Language('en_US');

            // Test that curly quotes are converted to straight quotes
            $result = $lang->uncurlQuotes("\xE2\x80\x9CHello\xE2\x80\x9D");
            $this->assertEquals('"Hello"', $result);

            $result2 = $lang->uncurlQuotes("\xE2\x80\x98it\xE2\x80\x99s\xE2\x80\x99");
            $this->assertStringContainsString("'", $result2);
        }

        /**
         * What a browser's Accept-Language header says, and the language the site takes from it.
         */
        public static function acceptLanguageHeaders(): array
        {
            return [
                'one language and nothing else' => ['fr-FR', 'fr_FR'],
                'one language with a quality value' => ['fr-FR;q=0.9', 'fr_FR'],
                'a list' => ['fr-FR,fr;q=0.9,en-US;q=0.8', 'fr_FR'],
                'a list whose first entry has a quality value' => ['fr-FR;q=0.8,en', 'fr_FR'],
                'spaces in the list' => ['de-DE , de ; q=0.9', 'de_DE'],
                'a language without a country' => ['fr', 'fr'],
                'a language without a country, in a list' => ['fr,en-US;q=0.8', 'fr'],
                'lower case throughout' => ['en-gb,en;q=0.5', 'en_GB'],
                'a script between language and country' => ['zh-Hans-CN,zh;q=0.9', 'zh_CN'],
                'a region that is a number' => ['es-419,es;q=0.9', 'es'],
                'any language, then one' => ['*,pt-BR;q=0.5', 'pt_BR'],
                'a first language that is refused' => ['fr-FR;q=0,de-DE', 'de_DE'],
                'nothing that is a language' => ['*', ''],
                'an empty header' => ['', ''],
            ];
        }

        /**
         * A visitor whose browser asks for one language (no comma in the header), or whose first
         * language carries a quality value, gets that language: it was English, or a language
         * nobody has ("fr_FRq").
         *
         * @dataProvider acceptLanguageHeaders
         */
        public function testTheBrowsersFirstLanguageIsDetected($header, $expected)
        {
            $_SERVER['HTTP_ACCEPT_LANGUAGE'] = $header;
            try {
                $this->assertSame($expected, \Idno\Core\Language::detectBrowserLanguage());
            } finally {
                unset($_SERVER['HTTP_ACCEPT_LANGUAGE']);
            }
        }

        /**
         * A request with no Accept-Language header names no language (and the site then uses en_US).
         */
        public function testNoLanguageIsDetectedWithoutAHeader()
        {
            unset($_SERVER['HTTP_ACCEPT_LANGUAGE']);
            $this->assertSame('', \Idno\Core\Language::detectBrowserLanguage());

            $language = $this->withLocaleRestored(function () {
                return new \Idno\Core\Language();
            });
            $this->assertSame('en_US', $language->getLanguage());
        }

        /**
         * The short form is the language alone, for a header with or without a list.
         */
        public function testTheShortFormIsTheLanguageWithoutItsCountry()
        {
            try {
                foreach (['de-DE,de;q=0.9' => 'de', 'de-DE' => 'de', 'de' => 'de', 'fil-PH' => 'fil'] as $header => $expected) {
                    $_SERVER['HTTP_ACCEPT_LANGUAGE'] = $header;
                    $this->assertSame($expected, \Idno\Core\Language::detectBrowserLanguage(false), $header);
                }
            } finally {
                unset($_SERVER['HTTP_ACCEPT_LANGUAGE']);
            }
        }

        /**
         * The header is the visitor's text and ends up in the environment and the locale of the
         * process: whatever it holds, the language is letters and one underscore, or nothing.
         */
        public function testAHeaderNeverGivesALanguageWithOtherCharacters()
        {
            $headers = [
                "fr-FR\nLD_PRELOAD=/tmp/x",
                'fr_FR.UTF-8/../../etc',
                'en=US',
                '../../../etc/passwd',
                'fr-FR-x-' . str_repeat('a', 500),
                "en\0US",
                'English',
                ';q=1',
                ',,,',
            ];
            try {
                foreach ($headers as $header) {
                    $_SERVER['HTTP_ACCEPT_LANGUAGE'] = $header;
                    $detected = \Idno\Core\Language::detectBrowserLanguage();
                    $this->assertMatchesRegularExpression('/^([a-z]{2,3}(_[A-Z]{2})?)?$/D', $detected, json_encode($header));
                }
            } finally {
                unset($_SERVER['HTTP_ACCEPT_LANGUAGE']);
            }
        }

        /**
         * A language object made while a member who has a language stored is signed in reports
         * that language and sets it for the process. It came out with no language at all.
         */
        public function testASignedInMembersLanguageIsUsed()
        {
            $_SERVER['HTTP_ACCEPT_LANGUAGE'] = 'de-DE,de;q=0.9';
            $user = $this->user();
            $user->language = 'fr-FR';
            $user->save(true);
            $previous = $this->swapUser($user);

            try {
                [$language, $environment] = $this->withLocaleRestored(function () {
                    $language = new \Idno\Core\Language();

                    return [$language, [getenv('LANG'), getenv('LANGUAGE'), getenv('LC_ALL')]];
                });
                $this->assertSame('fr_FR', $language->getLanguage());
                $this->assertSame(['fr_FR', 'fr_FR', 'fr_FR.UTF-8'], $environment);

                // A caller that names a language (to write to somebody else, say) gets that one
                $named = $this->withLocaleRestored(function () {
                    return new \Idno\Core\Language('es_ES');
                });
                $this->assertSame('es_ES', $named->getLanguage());
            } finally {
                unset($_SERVER['HTTP_ACCEPT_LANGUAGE']);
                $user->language = '';
                $user->save(true);
                $this->swapUser($previous);
            }
        }

        /**
         * A stored language that is no language is passed over, and never reaches the environment.
         */
        public function testAMembersLanguageThatIsNoLanguageIsPassedOver()
        {
            $_SERVER['HTTP_ACCEPT_LANGUAGE'] = 'de-DE,de;q=0.9';
            $user = $this->user();
            $previous = $this->swapUser($user);

            try {
                foreach (["fr_FR\nLC_ALL=C", 'French', ['fr_FR'], '../fr'] as $stored) {
                    $user->language = $stored;
                    $user->save(true);
                    $this->swapUser($user);
                    [$language, $environment] = $this->withLocaleRestored(function () {
                        $language = new \Idno\Core\Language();

                        return [$language, getenv('LANG')];
                    });
                    $this->assertSame('de_DE', $language->getLanguage(), json_encode($stored));
                    $this->assertSame('de_DE', $environment, json_encode($stored));
                }
            } finally {
                unset($_SERVER['HTTP_ACCEPT_LANGUAGE']);
                $user->language = '';
                $user->save(true);
                $this->swapUser($previous);
            }
        }

        /**
         * Run something that makes a language object, and put the locale of the test process back.
         */
        private function withLocaleRestored(callable $callback)
        {
            $names = ['LANG', 'LANGUAGE', 'LC_ALL'];
            $environment = [];
            foreach ($names as $name) {
                $environment[$name] = getenv($name);
            }
            $locale = setlocale(LC_ALL, 0);

            try {
                return $callback();
            } finally {
                foreach ($environment as $name => $value) {
                    putenv($value === false ? $name : $name . '=' . $value);
                }
                setlocale(LC_ALL, $locale);
            }
        }

    }

}
