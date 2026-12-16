<?php

namespace Idno\Core {

    use Idno\Translation\CatalogueLoader;

    /**
     * Translate from gettext catalogues (`<path>/<locale>/LC_MESSAGES/<domain>.po`, else `.mo`).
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
         * Create a catalogue translation.
         *
         * @param  type $domain 'idno' for core, 'mypluginname' for plugins
         * @param  type $path   Full path to where to find the translations.
         * @throws \RuntimeException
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
         * Nothing is read here; the catalogue is read when a string is first looked up.
         *
         * @param string $language
         * @return bool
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

        public function getString($key)
        {
            $this->read();

            return $this->strings[$key] ?? $key;
        }

        public function getPluralForms(string $singular, string $plural): ?array
        {
            $this->read();

            return $this->plurals[$singular . "\0" . $plural] ?? null;
        }

        /**
         * The locale directories this catalogue holds (`fr_FR`, `sw_KE`, ...).
         *
         * @return string[]
         */
        public function locales(): array
        {
            return (new CatalogueLoader())->locales($this->path, $this->domain);
        }

        /**
         * A digest of this catalogue's files (see CatalogueLoader::fingerprint()).
         */
        public function fingerprint(): ?string
        {
            return sha1($this->path . '|' . $this->domain . '|' . (new CatalogueLoader())->fingerprint($this->path, $this->domain));
        }

        /**
         * The domain of this catalogue: 'idno' for core.
         */
        public function domain()
        {
            return $this->domain;
        }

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
