<?php

    /**
     * The base class of everything that plugs into Idno: plugins, themes and console plugins.
     *
     * Constructing a component runs its setup hooks in a fixed order: registerLibraries(), init(),
     * registerEventHooks(), registerPages() and registerTranslations(). Every hook does nothing here, so
     * a subclass overrides only the ones it needs. The helpers below describe the component itself
     * (its class name, file and a camelCase name for use in element ids).
     *
     * @package    idno
     * @subpackage core
     */

namespace Idno\Common {

    /**
     * The base class of plugins, themes and console plugins: setup hooks that a subclass overrides, and helpers that describe the component.
     */
    class Component
    {

        /**
         * Runs the setup hooks in order: registerLibraries(), init(), registerEventHooks(), registerPages(), registerTranslations().
         */
        function __construct()
        {
            $this->registerLibraries();
            $this->init();
            $this->registerEventHooks();
            $this->registerPages();
            $this->registerTranslations();
        }

        /**
         * Setup hook 1 of 5: register any autoloaders the component needs (a bundled `vendor/` folder, say).
         * Runs before init(), so the component's own classes are available to it.
         */
        function registerLibraries()
        {
        }

        /**
         * Setup hook 2 of 5: the place for any other start-up work.
         *
         * Register pages in registerPages() and event listeners in registerEventHooks() instead, so each
         * kind of setup stays in one known place.
         */
        function init()
        {
        }

        /**
         * Setup hook 3 of 5: register the component's event listeners with the event dispatcher.
         *
         * Other start-up work belongs in init(), and routes in registerPages().
         */
        function registerEventHooks()
        {
        }

        /**
         * Setup hook 4 of 5: register the component's pages with the router.
         *
         * A component that does not override this registers no pages.
         */
        function registerPages()
        {
        }

        /**
         * Setup hook 5 of 5: register any translation strings or language files for the current language.
         */
        function registerTranslations()
        {
        }

        /**
         * Gets the full class name of this component, namespace included.
         *
         * @return string The fully qualified class name
         */
        function getClass()
        {
            return get_class($this);
        }

        /**
         * Gets the path of the file that defines this component's class. With inheritance, this is the
         * file of the subclass actually in use, so a plugin can find its own folder from here.
         *
         * @return string|false The absolute path of the class file, or false for a class not defined in a file
         */
        function getFilename()
        {
            $reflector = new \ReflectionClass(get_class($this));

            return $reflector->getFileName();
        }

        /**
         * Returns a camelCase version of the component's title (from getTitle(), which a subclass must
         * provide), suitable for use in element IDs.
         *
         * @return string The camelCase title
         */
        function getIDSelector()
        {
            return $this->camelCase($this->getTitle());
        }

        /**
         * Turns a phrase into camelCase: "Hello big world" becomes "helloBigWorld". The text is lower-cased
         * first, each letter after a space is capitalised, and then all whitespace is removed.
         *
         * @param  string $string The text to convert
         * @return string The text without spaces
         */
        function camelCase($string)
        {
            $string = preg_replace_callback(
                '/\s([a-z])/', function ($matches) {
                    return strtoupper($matches[0]);
                }, strtolower($string)
            );
            $string = preg_replace('/\s/', '', $string);

            return $string;
        }

        /**
         * Returns a camelCase version of the class name (without its namespace), suitable for use in
         * element IDs.
         *
         * @return string The camelCase class name
         */
        function getClassSelector()
        {
            return $this->camelCase($this->getClassName());
        }

        /**
         * Gets the name of this class without its namespace, for example `Main` for
         * `IdnoPlugins\Foo\Main`.
         *
         * @return string The class name with the namespace and its backslashes taken out
         */
        function getClassName()
        {
            return str_replace('\\', '', str_replace($this->getNamespace(), '', get_class($this)));
        }

        /**
         * Gets the namespace of this component's class (with inheritance, the subclass's namespace), for
         * example `IdnoPlugins\Foo`.
         *
         * @return string The namespace, without a leading backslash
         */
        function getNamespace()
        {
            $reflector = new \ReflectionClass(get_class($this));

            return $reflector->getNamespaceName();
        }

        /**
         * Gets the name of this class including its namespace
         *
         * @param  bool $convert_slashes If set to true, converts \ slashes to / (false by default)
         * @return string The fully qualified class name, with slashes if requested
         */
        function getFullClassName($convert_slashes = false)
        {
            $return = get_class($this);
            if ($convert_slashes) {
                $return = str_replace('\\', '/', $return);
            }

            return $return;
        }

    }

}

