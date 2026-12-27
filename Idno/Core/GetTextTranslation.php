<?php

namespace Idno\Core {

    use Idno\Translation\CatalogueLoader;

    /**
     * Translates from gettext catalogues (`<path>/<locale>/LC_MESSAGES/<domain>.po`, else `.mo`). Core registers one with the domain
     * `idno` and a plugin registers one with its own domain and its `languages` directory:
     *
     *     $site->language()->register(new \Idno\Core\GetTextTranslation('myplugin', __DIR__ . '/languages'));
     *
     * The files are read by Idno itself: the gettext extension is not needed and is never called. A
     * catalogue is read the first time a string is looked up in it, and only for the current locale.
     */
    class GetTextTranslation extends Translation
    {

        private $domain;
        private $path;
        private $locale  = null;
        private $strings = null;
        private $plurals = null;

        /**
         * Create a catalogue translation. Nothing is read yet.
         *
         * @param  string $domain 'idno' for core, 'mypluginname' for plugins. Characters other than letters, digits, `-` and `_` are dropped.
         * @param  string $path   Full path to where to find the translations; the site's `languages` directory when empty.
         * @throws \Idno\Exceptions\TechnicalException when the domain is empty
         */
        public function __construct(
            $domain = 'idno',
            $path = ''
        )
        {
            // We can't provide translations with no specified translation domain.
            if (empty($domain)) {
                throw new \Idno\Exceptions\TechnicalException('You must specify a language domain: "idno" for core translations, or "yourpluginname", for a plugin');
            }

            // If the path for translations is empty, set a standard base path
            if (empty($path)) {
                $path = \Idno\Core\Idno::site()->config()->getPath() . '/languages/';
            }

            // Normalize path
            $this->path = rtrim($path, '/') . '/';

            // Normalize domain
            $this->domain = preg_replace("/[^a-zA-Z0-9\-\_]/", "", $domain);
        }

        /**
         * Whether a catalogue exists for the locale (or for its language: fr for fr_CA).
         * Nothing is read here; the catalogue is read when a string is first looked up. When it answers true the locale is
         * remembered as the one strings are looked up in.
         *
         * @param  string $language A locale such as fr_FR or a language such as fr
         * @return bool True when a catalogue exists and is now the one in use, false when there is none (or $language is not text)
         */
        public function canProvide($language)
        {
            if (!is_string($language) || !(new CatalogueLoader())->has($this->path, $this->domain, $language)) {
                return false;
            }
            if ($this->locale !== $language) {
                $this->locale  = $language;
                $this->strings = null;
                $this->plurals = null;
            }

            return true;
        }

        /**
         * The translation of $key (the English text), or $key itself when the catalogue has none. Reads the catalogue the
         * first time.
         *
         * @param  string $key The English text
         * @return string The translation, or $key when the catalogue has none
         */
        public function getString($key)
        {
            $this->read();

            return $this->strings[$key] ?? $key;
        }

        /**
         * The forms of a counted string, in the order of the language's plural rule, or null when the catalogue has no entry
         * for the pair.
         *
         * @param  string $singular The English text for one
         * @param  string $plural   The English text for a count other than one
         * @return string[]|null The translated forms, or null when the catalogue has no entry for the pair
         */
        public function getPluralForms(string $singular, string $plural): ?array
        {
            $this->read();

            return $this->plurals[$singular . "\0" . $plural] ?? null;
        }

        /**
         * The locale directories this catalogue holds (`fr_FR`, `sw_KE`, ...).
         *
         * @return string[] The locale names, one per directory
         */
        public function locales(): array
        {
            return (new CatalogueLoader())->locales($this->path, $this->domain);
        }

        /**
         * A digest of this catalogue's files (see CatalogueLoader::fingerprint()).
         *
         * @return string|null A digest that changes when a catalogue file changes
         */
        public function fingerprint(): ?string
        {
            return sha1($this->path . '|' . $this->domain . '|' . (new CatalogueLoader())->fingerprint($this->path, $this->domain));
        }

        /**
         * The domain of this catalogue: 'idno' for core.
         *
         * @return string The domain name
         */
        public function domain()
        {
            return $this->domain;
        }

        /**
         * Loads the strings and plural forms of the current locale, once. With no locale chosen yet (`canProvide()` not
         * called, or answered false) the catalogue is empty.
         */
        private function read()
        {
            if ($this->strings === null) {
                $logger        = \Idno\Core\Idno::site()->logging();
                $loader        = new CatalogueLoader($logger ?? new \Psr\Log\NullLogger());
                $this->strings = $this->locale === null ? [] : $loader->load($this->path, $this->domain, $this->locale);
                $this->plurals = $this->locale === null ? [] : $loader->loadPlurals($this->path, $this->domain, $this->locale);
            }
        }

    }

}
