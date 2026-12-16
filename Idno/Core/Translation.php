<?php


namespace Idno\Core {

    use Idno\Common\Component;

    /**
     * Register translation strings for a specific language.
     */
    abstract class Translation
        extends Component
    {

        /**
         * Language this translation is for.
         *
         * @var type
         */
        protected $language;

        /**
         * Create this translation, for the defined language.
         *
         * @param type $language Which language is this for? Default 'en_US'
         */
        public function __construct($language = 'en_US')
        {
            $this->language = $language;
        }

        /**
         * Can this object provide the given language.
         *
         * @param  type $language
         * @return bool
         */
        public function canProvide($language)
        {
            return $this->language == $language;
        }

        /**
         * Return a specific string.
         */
        abstract public function getString($key);

        /**
         * The forms of a counted string (one for each form of the language, in the order of its rule), or null when this
         * translation has none: a translation that does not override this is asked for no plural and the English rule applies.
         *
         * @param  string $singular
         * @param  string $plural
         * @return string[]|null
         */
        public function getPluralForms(string $singular, string $plural): ?array
        {
            return null;
        }

        /**
         * The locales this translation has strings for. Empty when it cannot tell.
         *
         * @return string[]
         */
        public function locales(): array
        {
            return [];
        }

        /**
         * A digest that changes when what this translation holds changes, or null when it cannot tell (what is built from it is then not kept).
         */
        public function fingerprint(): ?string
        {
            return null;
        }

    }

}
