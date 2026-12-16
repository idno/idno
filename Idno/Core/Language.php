<?php

namespace Idno\Core {

    use Idno\Common\Component;
    use Idno\Storage\QuoteNormaliser;
    use Idno\Translation\LocaleChoice;
    use Idno\Translation\LocaleNegotiator;
    use Idno\Translation\LocaleTag;
    use Idno\Translation\PluralRules;

    class Language extends Component
    {

        /**
         * Language associated array of translation objects.
         *
         * @var type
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
         * Current language
         *
         * @var type
         */
        private $language;

        /**
         * Whether the browser's header chose the language (see choosesFromBrowser())
         *
         * @var bool
         */
        private $fromBrowser = false;

        /**
         * Construct a language object
         *
         * @param type $language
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
                    $this->fromBrowser = LocaleChoice::leavesItToTheBrowser($member, $site);
                    $language = LocaleChoice::forRequest($member, $site, $header, LocaleChoice::servedBy(rtrim((string) \Idno\Core\Idno::site()->config()->getPath(), '/') . '/languages'));
                }
            }

            // The value can come from a request header: only a locale identifier is used, because it builds a path.
            $this->language = LocaleNegotiator::normalise((string) $language, 'en_US');

            // The process locale is left alone: translation reads its own catalogues, not the C library's.
            parent::__construct();
        }

        /**
         * Whether the browser's `Accept-Language` chose this request's language: no explicit locale, no member's and no site's.
         */
        public function choosesFromBrowser(): bool
        {
            return $this->fromBrowser;
        }

        /**
         * Magic method to get stored language variable
         */
        function __get($string)
        {
            return $this->get($string);
        }

        /**
         * Return a translated string, substituting variables in subs in the format of sprintf.
         *
         * @param  type  $string String to translate
         * @param  array $subs   List of substitution variables to be used in the translated string
         * @return string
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
         * @param  int    $count
         * @param  array  $subs     Values for the placeholders, as sprintf takes them
         * @return string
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
         * @return string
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
         * @return string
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
         * @return string
         */
        public function htmlTag()
        {
            $locale = $this->servedLocale();

            return str_starts_with($locale, 'en') ? 'en' : LocaleTag::bcp47($locale);
        }

        /**
         * Every locale any registered translation has strings for.
         *
         * @return string[]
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
         * @return \Psr\Log\LoggerInterface
         */
        protected function logger()
        {
            return \Idno\Core\Idno::site()->logging() ?? new \Psr\Log\NullLogger();
        }

        /**
         * Return an ESCAPED translated string, substituting variables in subs in the format of sprintf.
         *
         * @param  type  $string String to translate
         * @param  array $subs   List of substitution variables to be used in the translated string
         * @return string
         */
        public function esc_($string, array $subs = [])
        {
            return htmlentities($this->_($string, $subs), ENT_QUOTES, 'UTF-8');
        }

        /**
         * Register a translation.
         * Register translation strings. It is safe to provide Translation objects for multiple languages, only translations for
         * $this->getLanguage() will be loaded.
         *
         * @param \Idno\Core\Translation $translation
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
         * @param  string   $locale
         * @param  callable $work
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
         * @param  $string
         * @param  bool|true $failover
         * @return bool|string
         */
        function get($string, $failover = true)
        {
            return $this->getTranslation($string, $failover);
        }

        /**
         * Retrieves a translation for a given string. If $failover is true (as set by default), the function will
         * return the original string if no translation exists. Otherwise it will return false.
         *
         * @param  $string
         * @param  bool|true $failover
         * @return string|bool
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
         */
        public function getLanguage()
        {
            return $this->language;
        }

        /**
         * Replace curly quotes with uncurly quotes
         *
         * @param  $string
         * @return mixed
         */
        function uncurlQuotes($string)
        {
            return QuoteNormaliser::normalise((string) $string);
        }

        /**
         * Detect current language from browser string.
         *
         * TODO: Put more logic here, with better fallbacks.
         *
         * @param bool $full if true, the full locale is returned, e.g. en_GB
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
