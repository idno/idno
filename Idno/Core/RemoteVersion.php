<?php


namespace Idno\Core {

    /**
     * The version of the latest published release, read from the version file the project keeps on GitHub.
     *
     * It has the same methods as `Version`: `RemoteVersion::build()` is the newest build, to compare with
     * `Version::build()`. When the file cannot be fetched, every field reads as false.
     */
    class RemoteVersion extends \Idno\Core\Version
    {

        private static $remoteDetails = [];
        private static $remoteVersion = 'https://raw.githubusercontent.com/idno/idno/stable/version.idno';

        /**
         * Fetches and reads the remote version file once per request.
         *
         * A failed fetch is logged and answered with an empty array, so callers see missing fields rather
         * than an error.
         *
         * @return array The remote file's settings by name, or an empty array.
         */
        protected static function parse()
        {

            if (!empty(static::$remoteDetails)) {
                return static::$remoteDetails;
            }

            try {
                $versionfile = Webservice::get(static::$remoteVersion);

                if (!empty($versionfile)) {

                    static::$remoteDetails = @parse_ini_string($versionfile['content']);

                    return static::$remoteDetails;
                }
            } catch (\Exception $e) {
                \Idno\Core\Idno::site()->logging()->error($e->getMessage());
            }

            return [];
        }

    }
}
