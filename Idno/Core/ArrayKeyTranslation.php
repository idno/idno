<?php


namespace Idno\Core {

    /**
     * Translations for one language held in a PHP array. Extend it, pass the language to the constructor and return the
     * English text => translated text pairs from `getStrings()`.
     *
     * This is the simplest way to register translations, but the array is built on every lookup, so for more than a few
     * strings use `GetTextTranslation` and a catalogue file.
     */
    abstract class ArrayKeyTranslation
        extends Translation
    {

        /**
         * The translation of $key, or null when `getStrings()` has none for it.
         *
         * @param  string $key The English text to look up
         * @return string|null The translated text, or null when `getStrings()` has none for the key
         */
        public function getString($key)
        {
            $keys = $this->getStrings();

            if (array_key_exists($key, $keys)) {
                return $keys[$key];
            }

        }

        /**
         * Return all of the strings.
         *
         * @return array<string, string> English text => translated text
         */
        abstract public function getStrings();

    }

}
