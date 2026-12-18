<?php

namespace Idno\Core {

    /**
     * Reads the installed version of Idno from the `version.idno` file in the site's root directory.
     *
     * The file has a human readable `version` (such as `2.0.0-dev`) and a machine `build` number that only
     * grows. Example: `Version::version()` gives `2.0.0-dev`. `RemoteVersion` answers the same questions about
     * the latest published release.
     */
    class Version extends \Idno\Common\Component
    {

        private static $details = [];

        /**
         * Reads the version file once and keeps the result for the rest of the request.
         *
         * @return array The file's settings by name.
         * @throws \Idno\Exceptions\TechnicalConfigurationException When the file does not exist.
         */
        protected static function parse()
        {

            if (!empty(static::$details)) {
                return static::$details;
            }

            $versionfile = dirname(dirname(dirname(__FILE__))) . '/version.idno';

            if (!file_exists($versionfile)) {
                throw new \Idno\Exceptions\TechnicalConfigurationException("The version file (version.idno) could not be found, Idno doesn't appear to be installed correctly.");
            }

            static::$details = @parse_ini_file($versionfile);

            return static::$details;
        }

        /**
         * Reads one field of the version file.
         *
         * @param  string $field The field's name, such as `version` or `build`.
         * @return boolean|string The field's value, or false when the file has no such field.
         */
        public static function get($field)
        {

            $version = static::parse();

            if (isset($version[$field])) {
                return $version[$field];
            }

            return false;
        }

        /**
         * The human readable version, such as `2.0.0-dev`.
         *
         * @return boolean|string False when the file has no version.
         */
        public static function version()
        {
            return static::get('version');
        }

        /**
         * The machine version, a number that grows with every build and is what version comparisons use.
         *
         * @return boolean|string False when the file has no build.
         */
        public static function build()
        {
            return static::get('build');
        }

        /**
         * A fingerprint of this site and this build that does not reveal the version number.
         *
         * It is an HMAC keyed with the site's secret, so two sites running the same build get different values,
         * and a changed value tells you the site has been upgraded.
         *
         * @return string A hex string.
         */
        public static function fingerprint()
        {
            $hmac = hash_hmac('sha256', static::build(), \Idno\Core\Idno::site()->config()->site_secret, true);
            $hmac = hash_hmac('sha256', static::version(), $hmac);

            return $hmac;
        }

    }

}
