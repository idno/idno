<?php

namespace Idno\Core {

    use Idno\Common\Component;

    class Language extends Component
    {

        /**
         * Language associated array of translation objects.
         *
         * @var type
         */
        private $translations = [];

        /**
         * Current language
         *
         * @var type
         */
        private $language;

        /**
         * The form of a language the site works with: a language of two or three letters, alone
         * ("fr") or with a country ("fr_FR"). Nothing else reaches the environment or the locale.
         */
        const LOCALE_PATTERN = <<<'PATTERN'
/^([a-z]{2,3})(?:[-_][a-z]{4})?(?:[-_](?:([a-z]{2})|[0-9]{3}))?(?:[-_.@][a-z0-9\-_.@]*)?$/Di
PATTERN;

        /**
         * Construct a language object.
         *
         * The language is the one asked for; without one, the language stored on the member who is
         * signed in (their `language` property), then the first language the browser asks for,
         * then en_US. A value that is not a language (see normalise()) is passed over.
         *
         * @param string|null $language A language to use whoever is asking, as "fr_FR" or "fr-FR"
         */
        public function __construct($language = null)
        {
            $language = self::normalise($language);

            if ($language === '') {
                $session = \Idno\Core\Idno::site()->session();
                if (!empty($session) && ($user = $session->currentUser())) {
                    $language = self::normalise($user->language);
                }
            }

            if ($language === '') {
                $language = self::detectBrowserLanguage();
            }

            if ($language === '') {
                $language = 'en_US';
            }

            $this->language = $language;

            // Set locale, now we have one.
            putenv("LANG=" . $language);
            putenv("LANGUAGE=" . $language);
            putenv("LC_ALL=" . $language . '.UTF-8');
            setlocale(LC_ALL, $language . '.UTF-8');

            parent::__construct();
        }

        /**
         * Make a language tag ("fr-FR", "fr_fr", "zh-Hans-CN", "fr_FR.UTF-8") the name the site
         * uses for a language: "fr_FR", or "fr" when the tag names no country. A script, a
         * numbered region, a character set and anything else after the country are left out.
         *
         * The result goes into the environment and the locale of the process, and the value may
         * be a visitor's or a member's, so anything that is not such a tag gives an empty string.
         *
         * @param  mixed $tag
         * @return string "xx", "xx_YY" (the language may have three letters), or ''
         */
        public static function normalise($tag)
        {
            if (!is_string($tag) || strlen($tag) > 64) {
                return '';
            }
            if (!preg_match(self::LOCALE_PATTERN, trim($tag), $matches)) {
                return '';
            }
            $language = strtolower($matches[1]);
            if (!empty($matches[2])) {
                $language .= '_' . strtoupper($matches[2]);
            }

            return $language;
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
            return vsprintf($this->get($string), $subs);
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
            if ($translation->canProvide($this->getLanguage())) {
                //$this->addTranslations($translation->getStrings());
                $this->translations[] = $translation;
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
            $chr_map = array(
                // Windows codepage 1252
                "\xC2\x82" => "'", // U+0082⇒U+201A single low-9 quotation mark
                "\xC2\x84" => '"', // U+0084⇒U+201E double low-9 quotation mark
                "\xC2\x8B" => "'", // U+008B⇒U+2039 single left-pointing angle quotation mark
                "\xC2\x91" => "'", // U+0091⇒U+2018 left single quotation mark
                "\xC2\x92" => "'", // U+0092⇒U+2019 right single quotation mark
                "\xC2\x93" => '"', // U+0093⇒U+201C left double quotation mark
                "\xC2\x94" => '"', // U+0094⇒U+201D right double quotation mark
                "\xC2\x9B" => "'", // U+009B⇒U+203A single right-pointing angle quotation mark
                // Regular Unicode     // U+0022 quotation mark (")
                // U+0027 apostrophe     (')
                "\xC2\xAB" => '"', // U+00AB left-pointing double angle quotation mark
                "\xC2\xBB" => '"', // U+00BB right-pointing double angle quotation mark
                "\xE2\x80\x98" => "'", // U+2018 left single quotation mark
                "\xE2\x80\x99" => "'", // U+2019 right single quotation mark
                "\xE2\x80\x9A" => "'", // U+201A single low-9 quotation mark
                "\xE2\x80\x9B" => "'", // U+201B single high-reversed-9 quotation mark
                "\xE2\x80\x9C" => '"', // U+201C left double quotation mark
                "\xE2\x80\x9D" => '"', // U+201D right double quotation mark
                "\xE2\x80\x9E" => '"', // U+201E double low-9 quotation mark
                "\xE2\x80\x9F" => '"', // U+201F double high-reversed-9 quotation mark
                "\xE2\x80\xB9" => "'", // U+2039 single left-pointing angle quotation mark
                "\xE2\x80\xBA" => "'", // U+203A single right-pointing angle quotation mark
            );
            $chr = array_keys($chr_map); // but: for efficiency you should
            $rpl = array_values($chr_map); // pre-calculate these two arrays
            $string = str_replace($chr, $rpl, html_entity_decode($string, ENT_QUOTES, "UTF-8"));

            return $string;
        }

        /**
         * The language the browser asks for first: the first entry of the Accept-Language header
         * that names a language and is not refused (q=0), whether the header lists one language
         * or several. It is not compared with the translations that are installed. From the
         * command line, the LANGUAGE or LANG environment variable is used instead.
         *
         * @param  bool $full if true the country is included when the browser gave one, e.g. en_GB;
         *                    otherwise the language alone, e.g. en
         * @return string "xx_YY" or "xx", or '' when no language is named
         */
        public static function detectBrowserLanguage($full = true)
        {
            $lang = '';

            $header = $_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? '';
            if (is_string($header) && $header !== '') {
                foreach (explode(',', $header, 20) as $entry) {
                    $parts = explode(';', $entry);
                    $refused = false;
                    foreach (array_slice($parts, 1) as $parameter) {
                        if (preg_match('/^\s*q\s*=\s*0(\.0*)?\s*$/i', $parameter)) {
                            $refused = true;
                        }
                    }
                    if (!$refused && ($lang = self::normalise($parts[0])) !== '') {
                        break;
                    }
                }
            }

            // If running as console app, detect via environment
            if (defined('IDNO_CONSOLE')) {
                $lang = '';
                foreach ([getenv('LANGUAGE'), getenv('LANG')] as $value) {
                    // LANGUAGE may list several, with colons between them
                    foreach (explode(':', (string) $value) as $candidate) {
                        if ($lang === '') {
                            $lang = self::normalise($candidate);
                        }
                    }
                }
            }

            if (!$full) {
                $lang = explode('_', $lang)[0];
            }

            return $lang;
        }

    }

}
