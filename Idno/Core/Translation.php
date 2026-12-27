<?php


namespace Idno\Core {

    use Idno\Common\Component;

    /**
     * A source of translated strings for one language. `Language::register()` takes these; each one says whether it can
     * provide the site's current language (`canProvide()`) and answers lookups of an English string (`getString()`).
     *
     * Extend `GetTextTranslation` for a catalogue of `.po` files or `ArrayKeyTranslation` for a plain PHP array. A plugin
     * registers its own from `registerTranslations()`.
     */
    abstract class Translation
        extends Component
    {

        /**
         * Language this translation is for.
         *
         * @var string
         */
        protected $language;

        /**
         * Create this translation, for the defined language.
         *
         * @param string $language Which language is this for? Default 'en_US'
         */
        public function __construct($language = 'en_US')
        {
            $this->language = $language;
        }

        /**
         * Can this object provide the given language. Here that means it is exactly the language it was created for.
         *
         * @param  string $language A locale such as `fr_FR`
         * @return bool True when the language is the one this object was created for
         */
        public function canProvide($language)
        {
            return $this->language == $language;
        }

        /**
         * Return the translation of a string. The key is the English source text. Implementations differ in what they return when
         * they have no translation: the key itself, or nothing. `Language` treats both as "not translated".
         *
         * @param  string $key The English source text
         * @return string|null The translation, or null (or the key itself) when there is none
         */
        abstract public function getString($key);

        /**
         * The forms of a counted string (one for each form of the language, in the order of its rule), or null when this
         * translation has none: a translation that does not override this is asked for no plural and the English rule applies.
         *
         * @param  string $singular The English text for one
         * @param  string $plural   The English text for more than one
         * @return string[]|null The forms, or null when this translation has none
         */
        public function getPluralForms(string $singular, string $plural): ?array
        {
            return null;
        }

        /**
         * The locales this translation has strings for. Empty when it cannot tell.
         *
         * @return string[] The locale codes this translation has strings for
         */
        public function locales(): array
        {
            return [];
        }

        /**
         * A digest that changes when what this translation holds changes, or null when it cannot tell (what is built from it is then not kept).
         *
         * @return string|null The digest, or null when it cannot tell
         */
        public function fingerprint(): ?string
        {
            return null;
        }

    }

}
