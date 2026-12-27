<?php

namespace Tests\Core {

    /** A translation of the test's one string into English: "Hello!" stays "Hello!". */
    class EnglishTest extends \Idno\Core\ArrayKeyTranslation
    {

        /**
         * The English strings, keyed by their source text.
         *
         * @return array<string, string> The translation of each source string.
         */
        public function getStrings()
        {
            return [
                'Hello!' => 'Hello!'
            ];
        }

    }

    /** A translation of the test's one string into French: "Hello!" becomes "Bonjour!". */
    class FrenchTest extends \Idno\Core\ArrayKeyTranslation
    {

        /**
         * The French strings, keyed by their source text.
         *
         * @return array<string, string> The translation of each source string.
         */
        public function getStrings()
        {
            return [
                'Hello!' => 'Bonjour!'
            ];
        }

    }

    /** How the site's language service registers translations, picks one by language, and falls back to the source text. */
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

        /** Catches: "0 étoiles" (or a page in a language with one form showing the English plural): the form comes from the language's rule and the catalogue's forms. */
        public function testAPluralStringPicksTheFormForTheCount()
        {
            $french = new \Idno\Core\Language('fr_FR');
            $french->register(new \Idno\Core\GetTextTranslation('langtest', __DIR__ . '/fixtures/languages'));

            $this->assertSame('0 étoile', $french->plural('%d star', '%d stars', 0));
            $this->assertSame('1 étoile', $french->plural('%d star', '%d stars', 1));
            $this->assertSame('2 étoiles', $french->plural('%d star', '%d stars', 2));
            $this->assertSame('Marie a 2 étoiles', $french->plural('%2$s has %1$d star', '%2$s has %1$d stars', 2, [2, 'Marie']), 'given values replace the count');

            $unserved = new \Idno\Core\Language('de_DE');
            $unserved->register(new \Idno\Core\GetTextTranslation('langtest', __DIR__ . '/fixtures/languages'));
            $this->assertSame('5 stars', $unserved->plural('%d star', '%d stars', 5), 'a language the catalogue does not serve follows the English rule');
        }

        /** Catches: a site in a one-form language (Japanese, Korean, ...) showing the English plural or a blank for a count other than one. */
        public function testACatalogueOfALanguageWithOneFormIsUsedForEveryCount()
        {
            $lang = new \Idno\Core\Language('ja_JP');
            $lang->register(new \Idno\Core\GetTextTranslation('langtest', __DIR__ . '/fixtures/languages'));

            foreach ([0, 1, 5] as $count) {
                $this->assertSame($count . ' onlyform', $lang->plural('%d star', '%d stars', $count));
            }
        }

        /** Catches: a counted string with no translation showing "1 stars" or failing, in any language. */
        public function testAPluralStringWithoutATranslationFollowsTheEnglishRule()
        {
            $lang = new \Idno\Core\Language('fr_FR');
            $lang->register(new \Idno\Core\GetTextTranslation('langtest', __DIR__ . '/fixtures/languages'));

            $this->assertSame('1 comment', $lang->plural('%d comment', '%d comments', 1));
            $this->assertSame('0 comments', $lang->plural('%d comment', '%d comments', 0));
            $this->assertSame('5 comments', $lang->plural('%d comment', '%d comments', 5));
            $this->assertSame('-1 comment', $lang->plural('%d comment', '%d comments', -1), 'a negative count is chosen by its size');
        }

        /** Catches: a page answering 500 because a catalogue has one `%s` too many; and a log that names the values shown. */
        public function testATranslationWhosePlaceholdersDoNotFitFallsBackToTheSource()
        {
            $logger = new class () extends \Psr\Log\AbstractLogger {
                public array $lines = [];

                /**
                 * Records each log line as a pair of its level and message.
                 *
                 * @param mixed $level The severity of the line.
                 */
                public function log($level, string|\Stringable $message, array $context = []): void
                {
                    $this->lines[] = [$level, (string) $message];
                }
            };
            $lang = new class ('fr_FR', $logger) extends \Idno\Core\Language {
                /**
                 * Builds a language of the given code that logs to the logger the test gives it.
                 *
                 * @param string $language The language code, such as fr_FR.
                 */
                public function __construct($language, private readonly \Psr\Log\LoggerInterface $recorder)
                {
                    parent::__construct($language);
                }

                /** Gives the language the logger the test records into, instead of the site's logger. */
                protected function logger(): \Psr\Log\LoggerInterface
                {
                    return $this->recorder;
                }
            };
            $lang->register(new \Idno\Core\GetTextTranslation('langtest', __DIR__ . '/fixtures/languages'));

            $this->assertSame('Misfit SECRET', $lang->_('Misfit %s', ['SECRET']));
            $this->assertSame('Misfit SECRET', $lang->_('Misfit %s', ['SECRET']));
            $this->assertSame('1 misfit SECRET', $lang->plural('%d misfit %s', '%d misfits %s', 1, [1, 'SECRET']));
            $this->assertSame('3 misfits SECRET', $lang->plural('%d misfit %s', '%d misfits %s', 3, [3, 'SECRET']));

            $this->assertCount(2, $logger->lines, 'one warning for each string, however often it is asked for');
            foreach ($logger->lines as [$level, $message]) {
                $this->assertSame('warning', $level);
                $this->assertStringNotContainsString('SECRET', $message);
            }
        }

        /** Catches: a page in English announcing itself as French (`<html lang>`) because a plugin, not the core catalogue, has French strings. */
        public function testTheServedLocaleIsTheCurrentOneOnlyWhenTheCoreCatalogueProvidesIt()
        {
            $directory = __DIR__ . '/fixtures/languages';

            $plugin = new \Idno\Core\Language('fr_FR');
            $plugin->register(new \Idno\Core\GetTextTranslation('langtest', $directory));
            $this->assertSame('en_US', $plugin->servedLocale());

            $core = new \Idno\Core\Language('fr_FR');
            $core->register(new \Idno\Core\GetTextTranslation('idno', $directory));
            $this->assertSame('fr_FR', $core->servedLocale());

            $other = new \Idno\Core\Language('de_DE');
            $other->register(new \Idno\Core\GetTextTranslation('idno', $directory));
            $this->assertSame('en_US', $other->servedLocale());
        }

        /** Catches: a page in English announcing itself as French or Japanese in `<html lang>` (reading tools switch voice and hyphenation by it), and a translated page not saying what it is. */
        public function testTheHtmlTagIsEnglishWhenTheCoreCatalogueDoesNotServeTheLocale()
        {
            $directory = __DIR__ . '/fixtures/languages';

            $plugin = new \Idno\Core\Language('fr_FR');
            $plugin->register(new \Idno\Core\GetTextTranslation('langtest', $directory));
            $this->assertSame('en', $plugin->htmlTag(), 'a plugin has French strings, the page is English');

            $core = new \Idno\Core\Language('fr_FR');
            $core->register(new \Idno\Core\GetTextTranslation('idno', $directory));
            $this->assertSame('fr-FR', $core->htmlTag());

            $other = new \Idno\Core\Language('de_DE');
            $other->register(new \Idno\Core\GetTextTranslation('idno', $directory));
            $this->assertSame('en', $other->htmlTag());

            $this->assertSame('en', (new \Idno\Core\Language('en_GB'))->htmlTag());
            $this->assertSame('en', (new \Idno\Core\Language('en_US'))->htmlTag());
        }

        /** Catches: the classic look's dates (printed by PHP's `date()`) staying in English, month names and order, on a site in another language. */
        public function testALocalDateFollowsTheLanguageOfThePage()
        {
            if (!extension_loaded('intl')) {
                $this->markTestSkipped('Local dates need the intl extension.');
            }
            $when = new \DateTimeImmutable('2026-01-05 14:07:00', new \DateTimeZone('UTC'));

            $english = new \Idno\Core\Language('en_US');
            $this->assertSame('05 January 2026', $english->localDate($when, 'd F Y'));
            $zone = date_default_timezone_get();
            date_default_timezone_set('Pacific/Auckland');
            try {
                $late = new \DateTimeImmutable('2026-01-05 23:30:00', new \DateTimeZone('UTC'));
                $this->assertSame('Jan 6, 2026', $english->localDate($late->getTimestamp(), 'M j, Y'), 'a timestamp is read in the server\'s time zone, as date() reads it');
            } finally {
                date_default_timezone_set($zone);
            }
            $this->assertSame('', $english->localDate(false, 'M j, Y'), 'a failed strtotime() prints nothing, not today\'s date');
            $this->assertSame('', $english->localDate('not a date', 'M j, Y'));

            $french = new \Idno\Core\Language('fr_FR');
            $french->register(new \Idno\Core\GetTextTranslation('idno', __DIR__ . '/fixtures/languages'));
            $this->assertSame('5 janvier 2026', $french->localDate($when, 'd F Y'));
        }

        /** Catches: a language offered to a site owner that no catalogue has, or one a plugin ships left out (the union of every registered translation's locales). */
        public function testKnownLocalesAreTheUnionOfEveryRegisteredTranslation()
        {
            $lang = new \Idno\Core\Language('de_DE');
            $lang->register(new \Idno\Core\GetTextTranslation('langtest', __DIR__ . '/fixtures/languages'));
            $lang->register(new \Idno\Core\GetTextTranslation('idno', __DIR__ . '/fixtures/languages'));
            $lang->register(new EnglishTest('en_GB'));

            $this->assertSame(['fr_FR', 'ja_JP'], $lang->knownLocales());
        }

        public function testDetectBrowserLanguage()
        {
            // Test with no browser language set
            unset($_SERVER['HTTP_ACCEPT_LANGUAGE']);
            $lang = \Idno\Core\Language::detectBrowserLanguage();
            $this->assertIsString($lang);
        }

        public function testDetectBrowserLanguageWithHeader()
        {
            $_SERVER['HTTP_ACCEPT_LANGUAGE'] = 'fr-FR,fr;q=0.9,en-US;q=0.8';
            $lang = \Idno\Core\Language::detectBrowserLanguage();
            $this->assertEquals('fr_FR', $lang);

            // Restore
            unset($_SERVER['HTTP_ACCEPT_LANGUAGE']);
        }

        public function testDetectBrowserLanguageShort()
        {
            $_SERVER['HTTP_ACCEPT_LANGUAGE'] = 'de-DE,de;q=0.9';
            $lang = \Idno\Core\Language::detectBrowserLanguage(false);
            $this->assertEquals('de', $lang);

            // Restore
            unset($_SERVER['HTTP_ACCEPT_LANGUAGE']);
        }

        /** Catches: "1 hours behind" for a zone one hour behind, and the double space of a zone a whole number of hours away, in the timezone picker. */
        public function testATimezoneDifferenceIsWrittenWithTheRightPluralsAndOneSpace()
        {
            $this->assertSame('1 hour behind', \Idno\Core\Time::printTimezoneDiff(-3600));
            $this->assertSame('2 hours ahead', \Idno\Core\Time::printTimezoneDiff(7200));
        }

    }

}
