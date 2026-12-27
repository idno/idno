<?php

namespace Idno\Core {

    use Idno\Common\Component;
    use Idno\Storage\QuoteNormaliser;
    use Idno\Translation\LocaleChoice;
    use Idno\Translation\LocaleNegotiator;
    use Idno\Translation\LocaleTag;
    use Idno\Translation\PluralRules;

    /**
     * The site's translator. Reach it with `site()->language()`.
     *
     * Call `_('Text to translate')` for a sentence, with `sprintf` placeholders when it has values
     * (`_('Hello, %s', [$name])`), and `plural()` for a count. In Twig these are `t()` and `t_plural()`. The language is
     * chosen when the object is built: the member's own, then the site's setting, then the browser's, then English. Strings
     * are looked up in the registered `Translation` objects; a string with no translation is shown in English.
     */
    class Language extends Component
    {

        /**
         * The registered translations that can provide the current language, in the order they were registered.
         *
         * @var Translation[]
         */
        private $translations = [];

        /**
         * Every translation that was registered, whatever its language (`$translations` holds those that can provide the current one),
         * so that work can be done in another language (see inLocale()).
         *
         * @var Translation[]
         */
        private $registered = [];

        /**
         * Current language (a locale such as `fr_FR`)
         *
         * @var string
         */
        private $language;

        /**
         * Construct a language object.
         *
         * @param string|null $language A locale such as `sw_KE`. When empty it is chosen as described in the body: the member's, the
         *                              site's, the browser's, else English (the console uses the environment's).
         */
        public function __construct($language = null)
        {
            // An explicit locale wins. Otherwise a request is in the signed-in member's own language (a `language` attribute, which nothing in
            // Idno sets today), then the site's (the `language` setting), then the browser's first language a catalogue serves, then English;
            // the console's is the environment's (LocaleChoice).
            if (empty($language)) {
                if (defined('IDNO_CONSOLE')) {
                    $language = LocaleChoice::forConsole(['LANGUAGE' => getenv('LANGUAGE'), 'LANG' => getenv('LANG')]);
                } else {
                    $member   = null;
                    $session  = \Idno\Core\Idno::site()->session();
                    if (!empty($session) && ($user = $session->currentUser()) && !empty($user->language) && is_string($user->language)) {
                        $member = $user->language;
                    }
                    $settings = \Idno\Core\Idno::site()->config()->config;
                    $site     = is_array($settings) && is_string($settings['language'] ?? null) ? $settings['language'] : null;
                    $header   = !empty($_SERVER['HTTP_ACCEPT_LANGUAGE']) && is_string($_SERVER['HTTP_ACCEPT_LANGUAGE']) ? $_SERVER['HTTP_ACCEPT_LANGUAGE'] : null;
                    $language = LocaleChoice::forRequest($member, $site, $header, LocaleChoice::servedBy(rtrim((string) \Idno\Core\Idno::site()->config()->getPath(), '/') . '/languages'));
                }
            }

            // The value can come from a request header: only a locale identifier is used, because it builds a path.
            $this->language = LocaleNegotiator::normalise((string) $language, 'en_US');

            // The process locale is left alone: translation reads its own catalogues, not the C library's.
            parent::__construct();
        }

        /**
         * Magic method to get stored language variable: `$language->{'Some text'}` is the translation of the text, as `get()` gives it.
         *
         * @param  string $string The English text to translate
         * @return bool|string The translation, or the English text when there is none
         */
        function __get($string)
        {
            return $this->get($string);
        }

        /**
         * Return a translated string, substituting variables in subs in the format of sprintf. When a translation's
         * placeholders do not fit the values, the English text is used and one warning is logged. In `lang_debug` mode a string
         * with no translation triggers the `language/translation/missing-string` event.
         *
         * @param  string $string String to translate, in English
         * @param  array  $subs   List of substitution variables to be used in the translated string
         * @return string The translated text with the values filled in; the English text when the translation does not fit the values
         */
        public function _($string, array $subs = [])
        {
            $translated = $this->get($string);
            if ($translated === $string) {
                return vsprintf($translated, $subs);
            }
            try {
                return vsprintf($translated, $subs);
            } catch (\ValueError | \ArgumentCountError $e) {
                // A translation whose placeholders do not fit the values: the source string is shown instead.
                $this->misfit((string) $string);

                return vsprintf($string, $subs);
            }
        }

        /**
         * Return the form of a counted phrase for a count: `plural('%d star', '%d stars', 3)`. The form comes from the
         * first registered translation that has forms for the pair, chosen by the rule of the current language
         * (`PluralRules`); with none, the English rule. `$subs` is the count alone when empty.
         *
         * @param  string $singular The English singular, with the count's placeholder
         * @param  string $plural   The English plural
         * @param  int    $count    The count that chooses the form
         * @param  array  $subs     Values for the placeholders, as sprintf takes them
         * @return string The form for the count with the values filled in; English text when no translation has forms or the form does not fit
         */
        public function plural($singular, $plural, $count, array $subs = [])
        {
            $count = (int) $count;
            $subs  = $subs === [] ? [$count] : $subs;
            $form  = null;
            foreach ($this->translations as $translation) {
                $forms = $translation->getPluralForms((string) $singular, (string) $plural);
                if ($forms !== null) {
                    $candidate = $forms[PluralRules::index($this->language, $count)] ?? '';
                    if ($candidate !== '') {
                        $form = $candidate;
                        break;
                    }
                }
            }
            $english = $count === 1 || $count === -1 ? $singular : $plural;
            if ($form === null) {
                if (!empty(\Idno\Core\Idno::site()->config()->lang_debug)) {
                    \Idno\Core\Idno::site()->events()->triggerEvent(
                        'language/translation/missing-string', [
                        'string' => $singular,
                        'language' => $this->language
                        ]
                    );
                }

                return vsprintf($english, $subs);
            }
            try {
                return vsprintf($form, $subs);
            } catch (\ValueError | \ArgumentCountError $e) {
                $this->misfit($singular . ' | ' . $plural);

                return vsprintf($english, $subs);
            }
        }

        /**
         * A date written for a person to read, in the language of the page: the `.tpl.php` templates' twin of the `local_date` filter
         * (`Idno\Translation\LocalDates`; English, and a format that has no skeleton there, are exactly what `date()` writes). A
         * `datetime` attribute, a feed or anything a program reads is still `date('c', ...)`.
         *
         * @param  \DateTimeInterface|int|string|null $when   A timestamp (as `date()` takes it, in the server's time zone), a date, or null for now; anything else (`false` from a failed `strtotime()`, text that is no number) prints nothing
         * @param  string                             $format A PHP date format that is a key of `LocalDates::SKELETONS`
         * @return string The date written in the page's language; an empty string when `$when` is not a usable date
         */
        public function localDate($when, $format)
        {
            if ($when instanceof \DateTimeInterface) {
                $date = $when;
            } elseif ($when === null || is_int($when) || (is_string($when) && is_numeric($when))) {
                $date = (new \DateTimeImmutable('@' . ($when === null ? time() : (int) $when)))->setTimezone(new \DateTimeZone(date_default_timezone_get()));
            } else {
                return '';
            }
            static $dates = null;
            $dates ??= new \Idno\Translation\LocalDates();

            return $dates->format($date, (string) $format, $this->servedLocale());
        }

        /**
         * The locale whose core catalogue serves the current language: the current locale when the core catalogue
         * (domain `idno`) provides it, else en_US.
         *
         * @return string A locale identifier such as `sw_KE`
         */
        public function servedLocale()
        {
            foreach ($this->translations as $translation) {
                if ($translation instanceof GetTextTranslation && $translation->domain() === 'idno') {
                    return $this->language;
                }
            }

            return 'en_US';
        }

        /**
         * What `<html lang>` and a feed's `<language>` say: `en` for an English locale and for a locale the core catalogue does not serve (the page is
         * English, even when a plugin ships strings for the locale), else the served locale as a BCP 47 tag (`sw_KE` is `sw-KE`).
         *
         * @return string The language tag, such as `en` or `sw-KE`
         */
        public function htmlTag()
        {
            $locale = $this->servedLocale();

            return str_starts_with($locale, 'en') ? 'en' : LocaleTag::bcp47($locale);
        }

        /**
         * Every locale any registered translation has strings for.
         *
         * @return string[] The locale identifiers, sorted and without repeats; empty when no translation is registered
         */
        public function knownLocales()
        {
            $locales = [];
            foreach ($this->registered as $translation) {
                foreach ($translation->locales() as $locale) {
                    $locales[$locale] = true;
                }
            }
            $locales = array_keys($locales);
            sort($locales, SORT_STRING);

            return $locales;
        }

        /**
         * A digest of every registered catalogue: it changes when a catalogue, in any language, is added, removed or edited. Null when a
         * registered translation cannot tell, so that nothing built from the catalogues is kept.
         *
         * @return string|null The digest, or null when a registered translation cannot give its own
         */
        public function catalogueFingerprint(): ?string
        {
            $parts = [];
            foreach ($this->registered as $translation) {
                $part = $translation->fingerprint();
                if ($part === null) {
                    return null;
                }
                $parts[] = $part;
            }

            return sha1(implode("\n", $parts));
        }

        /**
         * One warning for each translated string that does not fit the values it is given, for the life of the process.
         * Names the start of the source string with control characters replaced; no value and nothing of the request.
         *
         * @param string $source The English text whose translation did not fit; only its first 60 bytes are logged
         */
        private function misfit(string $source): void
        {
            static $warned = [];
            if (isset($warned[$source])) {
                return;
            }
            $warned[$source] = true;
            $name = preg_replace('/[\x00-\x1f\x7f]/', ' ', mb_strcut($source, 0, 60, 'UTF-8'));
            $this->logger()->warning('A translation does not fit its placeholders and the English text is shown: ' . $name);
        }

        /**
         * The logger a warning goes to.
         *
         * @return \Psr\Log\LoggerInterface The site's logger, or one that discards messages when logging is not available
         */
        protected function logger()
        {
            return \Idno\Core\Idno::site()->logging() ?? new \Psr\Log\NullLogger();
        }

        /**
         * Return an ESCAPED translated string (HTML entities, quotes included), substituting variables in subs in the format of
         * sprintf. The values are escaped too, as part of the whole.
         *
         * @param  string $string String to translate
         * @param  array $subs   List of substitution variables to be used in the translated string
         * @return string The translated text with the values filled in, with HTML entities escaped
         */
        public function esc_($string, array $subs = [])
        {
            return htmlentities($this->_($string, $subs), ENT_QUOTES, 'UTF-8');
        }

        /**
         * Registers a translation. It is safe to provide Translation objects for multiple languages: only those that can provide
         * `getLanguage()` are used for lookups, and the rest are kept for `inLocale()`. Translations registered first are asked first.
         *
         * @param Translation $translation The translation to add to the registered ones
         */
        public function register(Translation $translation)
        {
            $this->registered[] = $translation;
            if ($translation->canProvide($this->getLanguage())) {
                //$this->addTranslations($translation->getStrings());
                $this->translations[] = $translation;
            }
        }

        /**
         * Runs a piece of work with another language and puts the current one back afterwards, also when the work throws. For what is
         * written for somebody else than whoever is asking: a mail is in the site's language, not in the language of the request that caused it.
         *
         * @param  string   $locale A locale such as `sw_KE`; text that is not a locale identifier gives en_US
         * @param  callable $work   The work to run in that language
         * @return mixed What the work returned
         */
        public function inLocale($locale, callable $work)
        {
            $locale = LocaleNegotiator::normalise((string) $locale, 'en_US');
            if ($locale === $this->language) {
                return $work();
            }
            $saved              = [$this->language, $this->translations];
            $this->language     = $locale;
            $this->translations = [];
            foreach ($this->registered as $translation) {
                if ($translation->canProvide($locale)) {
                    $this->translations[] = $translation;
                }
            }
            try {
                return $work();
            } finally {
                [$this->language, $this->translations] = $saved;
                // A catalogue remembers the language it was last asked about: ask it about the current one again
                foreach ($this->translations as $translation) {
                    $translation->canProvide($this->language);
                }
            }
        }

        /**
         * Shortcut for getTranslation.
         *
         * @param  string $string   The English text to translate
         * @param  bool   $failover Return the original string when there is no translation (default); otherwise false
         * @return bool|string The translation; when there is none, the original string or false (see $failover)
         */
        function get($string, $failover = true)
        {
            return $this->getTranslation($string, $failover);
        }

        /**
         * Retrieves a translation for a given string. If $failover is true (as set by default), the function will
         * return the original string if no translation exists. Otherwise it will return false. The first registered translation
         * that gives a different, non-empty string wins.
         *
         * @param  string $string   The English text to translate
         * @param  bool   $failover Whether to return the original string when there is no translation
         * @return string|bool The translation; when there is none, the original string or false
         */
        function getTranslation($string, $failover = true)
        {

            // Look through translation objects
            foreach ($this->translations as $translation) {
                $value = $translation->getString($string);
                if (!empty($value) && ($value != $string)) {
                    return $value;
                }
            }

            // If we're in lang_debug mode, lets flag untranslated strings
            if (!empty(\Idno\Core\Idno::site()->config()->lang_debug)) {
                \Idno\Core\Idno::site()->events()->triggerEvent(
                    'language/translation/missing-string', [
                    'string' => $string,
                    'language' => $this->language
                    ]
                );
            }

            if ($failover) {
                return $string;
            }

            return false;
        }

        /**
         * Return the current language code for this object.
         *
         * @return string a locale such as `en_US`
         */
        public function getLanguage()
        {
            return $this->language;
        }

        /**
         * Replace curly quotes with uncurly quotes
         *
         * @param  string $string The text that may hold curly quotes
         * @return string The text with HTML entities decoded and curly quotes replaced by straight ones
         */
        function uncurlQuotes($string)
        {
            return QuoteNormaliser::normalise((string) $string);
        }

        /**
         * Detect the language the visitor's browser asks for (the Accept-Language header), or the environment's on the command
         * line. This does not look at the site's or the member's setting: the constructor does that.
         *
         * @param  bool $full if true, the full locale is returned, e.g. en_GB
         * @return string a locale, or an empty string when none could be found
         */
        public static function detectBrowserLanguage($full = true)
        {
            $lang = '';

            if (!empty($_SERVER['HTTP_ACCEPT_LANGUAGE']) && is_string($_SERVER['HTTP_ACCEPT_LANGUAGE'])) {
                $lang = LocaleNegotiator::fromAcceptLanguage($_SERVER['HTTP_ACCEPT_LANGUAGE'], '');
            }

            // If running as console app, detect via environment
            if (defined('IDNO_CONSOLE')) {
                $lang = LocaleNegotiator::fromEnvironment(['LANGUAGE' => getenv('LANGUAGE'), 'LANG' => getenv('LANG')], '');
            }

            if (!$full && $lang !== '') {
                $lang = explode('_', $lang)[0];
            }

            return $lang;
        }

    }

}
