<?php

/**
  Bonita static management class file

  @package Bonita
 */

namespace Idno\Core\Bonita {

    /**
     * Holds Bonita's two bits of shared state, the site secret and the base path, and forwards the template search path to the
     * container's template cascade. It is static: there is nothing to construct.
     */
    class Main
    {

        /**
         * Configuration variables *
         */
        static $path = '';      // The path of the Bonita base
        static $secret = '';     // Site secret

        /**
         * Private helper vars *
         */
        private static $templates = array(); // Template overrides

        /**
         * Useful functions *
         */

        /**
         * Sets an additional path to check for (eg) templates: a directory with a templates/ directory in it.
         * The directory is searched before the ones added earlier, and core's own always last. It forwards to
         * the container's Idno\Templating\TemplateCascade.
         *
         * @param string $path A full path
         */
        static function additionalPath($path)
        {
            \Idno\Core\Idno::container()->get(\Idno\Templating\TemplateCascade::class)->addBase((string)$path);
        }

        /**
         * Get the directories templates are looked for in, apart from the main Bonita path: the added ones, the last
         * added first, and core's directory last
         *
         * @return string[] The template directories, in the order they are searched
         */
        static function getAdditionalPaths()
        {
            return \Idno\Core\Idno::container()->get(\Idno\Templating\TemplateCascade::class)->bases();
        }

        /**
         * Gets all saved paths: the directories `getAdditionalPaths()` returns, then the main Bonita path (which is usually empty).
         *
         * @return string[] The template directories followed by the main Bonita path
         */
        static function getPaths()
        {
            $paths = self::getAdditionalPaths();
            $paths[] = self::$path;
            return $paths;
        }

        /**
         * Sets the site secret. The template engine does this when it is built, from the site's configuration.
         *
         * @param string $secret The site's secret, from the `site_secret` setting
         */
        public static function siteSecret($secret)
        {
            self::$secret = $secret;
        }

        /**
         * Retrieves the site secret
         *
         * @return string The site secret
         */
        public static function getSiteSecret()
        {
            return self::$secret;
        }

    }

}
