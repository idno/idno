<?php

    /**
     * Configuration management class
     *
     * @package    idno
     * @subpackage core
     */

namespace Idno\Core {

    /**
     * The site's settings: one object that holds every setting, from the defaults, the boot files, the environment and the
     * database.
     *
     * Read a setting as a property, `$config->title`, and set it the same way. Setting a value changes it for this request
     * only: call save() to keep it. A setting that does not exist reads as null. Which source wins:
     *
     *  - the defaults in `$config`, then the settings the administrator saved in the database (load()),
     *  - then the boot configuration (`config.ini`, `config.json` and environment variables), which always wins and is never
     *    written to the database, so a value pinned there cannot be changed from the settings page.
     *
     * Secrets such as database credentials, and settings that name where code or files live, are never saved to the
     * database and never read back from it.
     */
    class Config extends \Idno\Common\Component
    {

        /** The plugins a site runs on while its settings hold no list of plugins (the boot configuration's `initial_plugins` replaces them entry by entry) */
        public const INITIAL_PLUGINS = array('Status', 'Text', 'Photo', 'IndiePub', 'ActivityPub', 'Portfolios');

        public $config = array(
            'database'               => 'mysql',
            'dbname'                 => 'idno', // Default database name
            'sessionname'            => 'idno', // Default session name
            'boolean_search'         => true, // Should search be boolean?
            'open_registration'      => true, // Can anyone register for this system?
            'initial_plugins'        => self::INITIAL_PLUGINS,
            'plugins'                => array(), // Default plugins
            'assets'                 => [],    // Assets to be included: the names of templates under assets/ (none ships)
            'themes'                 => array(),
            'antiplugins'            => array(),
            'alwaysplugins'          => array(),
            'prerequisiteplugins'    => array(),
            'directloadplugins'      => array(),
            'hiddenthemes'           => array(),
            'hiddenplugins'          => array(),
            'items_per_page'         => 10, // Default items per page
            'experimental'           => false, // A common way to enable experimental functions still in development
            'default_config'         => true, // This is a trip-switch - changed to false if configuration is loaded from an ini file / the db
            'loglevel'               => 5,
            'multi_syndication'      => true,
            'static_url'             => false,
            'user_avatar_favicons'   => true,
            'form_token_expiry'      => 3600,
            'show_privacy'           => true,
            'bypass_fulltext_search' => false,
            'single_user'            => true,
            'pedantic_mode'          => false, // When true, PHP errors (including notices) will throw exceptions.
        );

        /** @var array The settings the boot configuration supplied, as read by loadIniFiles() */
        public $ini_config = array();

        /**
         * Configuration pinned by config.ini, config.json and the environment.
         *
         * @var \Idno\Config\BootConfig
         */
        protected $bootConfig;

        /** @var string|null the folder of the files, once found (see filesFolderOfThisAddress()) */
        private $files_folder = null;

        /** @var string|null what the lookup found (a FilesFolderChoice kind) */
        private $files_folder_kind = null;

        /** @var bool the site has been served at other addresses */
        private $files_folder_moved = false;

        /** @var bool the folder is the kept setting, not an answer for this process only */
        private $files_folder_final = false;

        /** @var bool the folder is being read for a caller that must write nothing (see getFileBaseDirNameWithoutSettling()) */
        private $files_folder_readonly = false;

        /**
         * Builds the settings: reads the boot configuration, then runs the component start-up (init()).
         *
         * @param \Idno\Config\BootConfig|null $bootConfig Boot configuration; when null it is read from the
         *                                                  project directory and the process's server and environment variables.
         */
        function __construct(?\Idno\Config\BootConfig $bootConfig = null)
        {
            // Must be set before the parent constructor, which calls init() and so loadIniFiles().
            $this->bootConfig = $bootConfig ?? (new \Idno\Config\LegacyConfigLoader())->load(
                dirname(dirname(dirname(__FILE__))),
                $_SERVER,
                $_ENV
            );
            parent::__construct();
        }

        /**
         * Lets a setting be read as a property: `$config->title`.
         *
         * Reading a setting that has no value gives null. The name `config` gives the whole array of settings.
         *
         * @param  string $name The setting's name.
         * @return mixed The setting's value, by reference.
         */

        function &__get($name)
        {
            if ($name == 'config') {
                return $this->config;
            }

            return $this->config[$name];
        }

        /**
         * Lets a setting be changed as a property: `$config->title = 'My site'`. The change lasts for this request until
         * save() is called.
         *
         * @param string $name  The setting's name.
         * @param mixed  $value The new value.
         *
         * @return mixed The value that was set.
         */

        function __set($name, $value)
        {
            if ($name == 'config') {
                $this->config = $value;
            }

            return $this->config[$name] = $value;
        }

        /**
         * Lets `isset($config->name)` and `empty($config->name)` work on settings.
         *
         * @param  string $name The setting's name.
         * @return bool True only when the setting has a value that is not empty (so a setting set to false, 0 or the empty
         *              string is not "set").
         */

        function __isset($name)
        {
            if (!empty($this->config[$name])) {
                return true;
            }

            return false;
        }

        /**
         * Reads the stored settings from the database over the defaults, then puts the boot configuration back over them.
         *
         * Settings that must come only from the boot configuration (database credentials, paths, the site's address, the
         * plugin lists a server pins, proxies and the storage service's keys) are dropped from the stored record, so the
         * database cannot set them. A site with no stored settings is new: it gets the default plugins. A site secret is made
         * and saved the first time it is missing.
         */
        function load()
        {
            if (empty($config)) {
                $config = \Idno\Core\Idno::site()->db()->getAnyRecord('config');
            }
            if ($config) {
                $this->default_config = false;
                unset($config['dbname']); // Ensure we don't accidentally load protected data from db
                unset($config['dbpass']);
                unset($config['dbhost']);
                unset($config['dbstring']);
                unset($config['path']);
                unset($config['url']);
                unset($config['host']);
                unset($config['feed']);
                unset($config['uploadpath']);
                unset($config['antiplugins']);
                unset($config['alwaysplugins']);
                unset($config['prerequisiteplugins']);
                unset($config['session_path']);
                unset($config['session_hash_function']);
                unset($config['sessions_database']);
                unset($config['sessions_storage']);
                unset($config['cookie_jar']);
                unset($config['proxy_string']);
                unset($config['proxy_type']);
                unset($config['http_allow_private']);
                unset($config['external_plugin_path']);
                unset($config['directloadplugins']);
                unset($config['trusted_proxies']);
                unset($config['previous_addresses']);
                unset($config['disable_ssl_verify']);
                unset($config['upload_tmp_dir']);
                unset($config['bypass_fulltext_search']);
                // The storage service's settings are the boot configuration's, whatever they are called (the pattern save() refuses)
                foreach (array_keys($config) as $key) {
                    if (is_string($key) && preg_match('/^(?:target_)?aws_|^cloudcube_/i', $key) === 1) {
                        unset($config[$key]);
                    }
                }
                $this->config = array_replace_recursive($this->config, $config);

                // Crufty hack to allow plugins to be toggled - loaded plugins ALWAYS take precidence (#1427)
                if (!empty($config['plugins'])) {
                    $this->config['plugins'] = $config['plugins'];
                }
            } else {
                // If we don't have a saved config, this is a new site. Set some plugin defaults
                if (!is_array($this->config)) {
                    $this->config = [];
                }
                if (!is_array($this->config['plugins'])) {
                    $this->config['plugins'] = [];
                }
                $this->config['plugins'][] = 'Status';
                $this->config['plugins'][] = 'Text';
                $this->config['plugins'][] = 'Photo';
                $this->config['plugins'][] = 'IndiePub';
            }

            $this->loadIniFiles();

            $this->config['plugins'] = array_unique($this->config['plugins']);

            // If we don't have a site secret, create it
            if (!isset($this->site_secret)) {
                $token_generator   = new TokenProvider();
                $this->site_secret = bin2hex($token_generator->generateToken(64));
                $this->save();
            }
        }

        /**
         * Applies the boot configuration (config.ini, config.json and environment variables, read by
         * \Idno\Config\LegacyConfigLoader) over the current settings.
         *
         * The site's `host` is always the host of its configured `url`, without a leading `www.`, whatever the request says: it
         * names the site's record and the folder its files are kept in, so a visitor must not be able to choose it.
         */
        function loadIniFiles()
        {
            $this->ini_config = $this->bootConfig->all();

            if (!$this->bootConfig->isDefault()) {
                $this->default_config = false;
            }

            if (!empty($this->ini_config)) {
                $this->config = array_replace_recursive($this->config, $this->ini_config);
            }

            // The site's host is the host of its configured address (`url`), whatever the request says: a web server may name the site
            // after the request's Host header (Apache does by default), and a console process has no request at all. The host names
            // the site's record and the folder its files are kept in, so a visitor must not be able to choose it.
            if (!empty($this->ini_config['url'])) {
                $host = parse_url((string)$this->ini_config['url'], PHP_URL_HOST);
                if (is_string($host) && $host !== '') {
                    $this->config['host'] = substr($host, 0, 4) == 'www.' ? substr($host, 4) : $host;
                }
            }
        }

        /**
         * Saves the settings to the database, then reloads them so what is in memory is what the next request will see.
         *
         * Settings that belong to the boot configuration or to the server (credentials, paths, the address, proxies, the
         * storage service's keys) are left out, and a setting that still holds its boot value is not stored as the
         * administrator's choice (see withoutBootSettings()).
         *
         * @return true|false False when the database refused the record.
         */
        function save()
        {
            $array = $this->config;
            unset($array['dbname']); // Don't save database name
            unset($array['dbpass']);
            unset($array['dbhost']);
            unset($array['dbstring']);
            unset($array['path']); // Don't save the file path to the database
            unset($array['url']); // Don't save the URL to the database
            unset($array['host']); // Don't save the host to the database
            unset($array['feed']); // Don't save the feed URL to the database
            unset($array['uploadpath']); // Don't save the upload path to the database
            unset($array['session_path']); // Don't save the session path in the database
            unset($array['session_hash_function']); // Don't save the session hash to database, we want the ability to upgrade
            unset($array['sessions_database']); // Don't want to save sessions in database
            unset($array['sessions_storage']); // Don't want to save sessions storage in db
            unset($array['cookie_jar']); // Don't save the cookie path in the database
            unset($array['proxy_string']);
            unset($array['proxy_type']);
            unset($array['http_allow_private']);
            unset($array['external_plugin_path']);
            unset($array['prerequisiteplugins']);
            unset($array['trusted_proxies']);
            unset($array['previous_addresses']);
            unset($array['disable_ssl_verify']);
            unset($array['directloadplugins']);
            unset($array['bypass_fulltext_search']);
            unset($array['filter_shell']);
            $array = $this->withoutBootSettings($array);

            /* $array['_id'] = 'config'; // Hardcode configuration ID */ // MP: Removed as it is not compatible with every backend. If hard coded IDs are absolutely necessary, another way needs to be found.

            if (\Idno\Core\Idno::site()->db()->saveRecord('config', $array)) {
                $this->init();
                $this->load();

                return true;
            }

            $this->init();
            $this->load();

            return false;
        }

        /**
         * The settings to store: what the boot configuration (config.ini, config.json, the environment) gave is not the administrator's to keep. A
         * boot setting still holding its boot value is dropped, or, when the stored settings already hold that key, keeps its own stored value (the
         * boot value wins whenever the site runs, so nothing is lost). A setting the code changed since boot is kept. The storage service's
         * settings and credentials are never stored, whatever put them in the configuration (the old environment group, a shared `.env`).
         *
         * @param array<string, mixed> $array The settings about to be saved
         * @return array<string, mixed> The settings without the storage service's settings and without those still holding their boot value
         */
        private function withoutBootSettings(array $array): array
        {
            foreach (array_keys($array) as $key) {
                if (is_string($key) && preg_match('/^(?:target_)?aws_|^cloudcube_/i', $key) === 1) {
                    unset($array[$key]);
                }
            }
            if (empty($this->ini_config)) {
                return $array;
            }
            $record = \Idno\Core\Idno::site()->db()->getAnyRecord('config');
            $record = is_array($record) ? $record : [];
            foreach ($this->ini_config as $key => $bootValue) {
                if (!array_key_exists($key, $array) || $array[$key] !== $bootValue) {
                    continue;
                }
                if (array_key_exists($key, $record)) {
                    $array[$key] = $record[$key];
                } else {
                    unset($array[$key]);
                }
            }

            return $array;
        }

        /**
         * Sets every setting to its default: the site's path and address (worked out from the web server's name for the
         * site, or from `IDNO_DOMAIN` and `IDNO_PORT` on the console), title, time zone, session handling and the default
         * plugin list. Then applies the boot configuration over them and sets PHP's default time zone.
         *
         * Runs when the object is built and again by save(), which is what puts the defaults back under the stored settings.
         */
        function init()
        {
            // Load the config.ini file in the root folder, if it exists.
            // If not, we'll use default values. No skin off our nose.
            $this->path                      = dirname(dirname(dirname(__FILE__))); // Base path
            $this->url                       = $this->detectBaseURL();
            $this->static_url                = false;
            $this->title                     = 'New Idno site'; // A default name for the site
            $this->description               = 'A social website powered by Idno'; // Default description
            $this->timezone                  = 'UTC';
            $this->host                      = parse_url($this->url, PHP_URL_HOST); // The site hostname, without parameters etc
            $this->feed                      = $this->getDisplayURL() . 'content/all/?_t=rss';
            $this->indieweb_citation         = false;
            $this->indieweb_reference        = false;
            $this->hub                       = ''; // No WebSub hub unless the site's owner chooses one
            $this->session_path              = ini_get('session.save_path'); // Session path when not storing sessions in the database
            $this->sessions_database         = true; // Let the database handle the session
            $this->disable_cleartext_warning = false; // Set to true to disable warning when access credentials are sent in the clear
            $this->multi_syndication         = true; // Do we allow multiple accounts per syndication endpoint?

            $this->loadIniFiles();
            $this->sanitizeValues();

            if (substr($this->host, 0, 4) == 'www.') {
                $this->host = substr($this->host, 4);
            }

            if (!empty($this->initial_plugins)) {
                if (!empty($this->default_plugins)) {
                    $this->default_plugins = array_merge($this->default_plugins, $this->initial_plugins);
                } else {
                    $this->default_plugins = $this->initial_plugins;
                }
            }
            $this->default_plugins = array_unique($this->default_plugins);
            if (!empty($this->default_plugins)) {
                $this->plugins = $this->default_plugins;
            }

            date_default_timezone_set($this->timezone);
        }

        /**
         * Works out the site's base address when no `url` is configured: the web server's own name for the site (with a
         * port that is not 80 or 443, and the subdirectory the site is in), or the environment's `IDNO_DOMAIN` on the
         * console. The visitor's Host header is never used.
         *
         * @return string The address with a trailing slash, or `/` when nothing names the site.
         */
        protected function detectBaseURL()
        {

            // Otherwise, use the standard server name header
            if (!empty($_SERVER['SERVER_NAME'])) {

                // Servername specified, so we can construct things in the normal way.
                $url = (\Idno\Common\Page::isSSL() ? 'https://' : 'http://') . $_SERVER['SERVER_NAME'];
                if (!empty($_SERVER['HTTP_X_FORWARDED_PORT']) && \Idno\Http\TrustedProxies::believesForwardedPort(\Idno\Http\TrustedProxies::requestFor($_SERVER))) {
                    if ($_SERVER['HTTP_X_FORWARDED_PORT'] != 80 && $_SERVER['HTTP_X_FORWARDED_PORT'] != 443) {
                        $url .= ':' . $_SERVER['HTTP_X_FORWARDED_PORT'];
                    }
                } else if (!empty($_SERVER['SERVER_PORT'])) {
                    if ($_SERVER['SERVER_PORT'] != 80 && $_SERVER['SERVER_PORT'] != 443) {
                        $url .= ':' . $_SERVER['SERVER_PORT'];
                    }
                }
                if (defined('IDNO_SUBDIRECTORY')) {
                    $url .= '/' . IDNO_SUBDIRECTORY;
                }
                $url .= '/'; // A naive default base URL
                return $url;
            }

            $domain = getenv('IDNO_DOMAIN') ?: getenv('KNOWN_DOMAIN');
            if (!empty($domain)) {
                // Server domain specified in environment variable, for cases when SERVER_NAME isn't specified.
                // This allows things like the console plugins to access the correct site when using domain
                // specific configurations.

                $url = (\Idno\Common\Page::isSSL() ? 'https://' : 'http://') . $domain;
                $port = getenv('IDNO_PORT') ?: getenv('KNOWN_PORT');
                if (!$port) {
                    $port = 80;
                }

                if ($port != 80 && $port != 443) {
                    $url .= ':' . $port;
                }

                if (defined('IDNO_SUBDIRECTORY')) {
                    $url .= '/' . IDNO_SUBDIRECTORY;
                }
                $url .= '/'; // A naive default base URL
                return $url;
            }

            // No servername set, try something else
            // TODO: Detect servername using other methods (but don't use HTTP_HOST)

            // Default to root relative urls
            return '/';
        }

        /**
         * The site's address with the scheme of the current request: `https:` when the request is secure, `http:` when it is
         * not, so the pages never mix schemes.
         *
         * @return string The site's address with `http:` or `https:` as its scheme.
         */
        function getDisplayURL()
        {
            $url       = $this->getURL();
            $urischeme = parse_url($url, PHP_URL_SCHEME);
            if (\Idno\Common\Page::isSSL()) {
                $newuri = 'https:';
            } else {
                $newuri = 'http:';
            }

            $url = str_replace($urischeme . ':', $newuri, $url);
            if (substr($url, 0, 1) == ':') {
                $url = substr($url, 1);
            }

            return $url;
            //return str_replace($urischeme . ':', '', $url);
        }

        /**
         * The canonical address of the site, with a trailing slash: `https://example.com/`.
         *
         * @return string `/` when the site has no address configured.
         */
        function getURL()
        {
            if (!empty($this->url)) {
                return $this->url;
            } else {
                return '/';
            }
        }

        /**
         * The folder uploads are written to (the `uploadpath` setting).
         *
         * @return string The upload folder's path.
         */
        function getUploadPath()
        {
            return $this->uploadpath;
        }

        /**
         * The folder Idno is installed in.
         *
         * @return string The installation folder's path.
         */
        function getPath()
        {
            return $this->path;
        }

        /**
         * Gives the `url` and `static_url` settings a trailing slash, or false when they are empty or not addresses.
         */
        protected function sanitizeValues()
        {
            $this->url        = $this->sanitizeURL($this->url);
            $this->static_url = $this->sanitizeURL($this->static_url);
        }

        /**
         * Gives an address a trailing slash.
         *
         * @param  string $url The address to give a trailing slash
         * @return string|false The address with its trailing slash, or false when it is empty or cannot be read as an address.
         */
        function sanitizeURL($url)
        {
            if (!empty($url)) {
                if ($url_pieces = parse_url($url)) {
                    if (substr($url, -1, 1) != '/') {
                        $url .= '/';
                    }

                    return $url;
                }
            }

            return false;
        }

        /**
         * Swaps the host of an attachment's address for the `attachment_base_host` setting, when the site has one (a
         * different host that serves the files). With no such setting the address is returned unchanged.
         *
         * @param  string $url The address of an attachment
         * @return string The address with the host swapped, or the same address when the site has no such setting
         */
        function sanitizeAttachmentURL($url)
        {
            if (!empty(\Idno\Core\Idno::site()->config()->attachment_base_host)) {
                $host = parse_url($url, PHP_URL_HOST);

                return str_replace($host, \Idno\Core\Idno::site()->config()->attachment_base_host, $url);
            }

            return $url;
        }

        /**
         * The site's address without the scheme or the trailing slash: `example.com`.
         *
         * @param  bool $preceding_slashes True to keep the leading `//` instead (`//example.com`).
         *
         * @return string The address without its scheme and trailing slash (with a leading `//` when `$preceding_slashes` is true).
         */
        function getSchemelessURL($preceding_slashes = false)
        {
            $url       = $this->getURL();
            $urischeme = parse_url($url, PHP_URL_SCHEME);
            if ($preceding_slashes) {
                $url = str_replace($urischeme . ':', '', $url);
            } else {
                $url = str_replace($urischeme . '://', '', $url);
            }
            if (substr($url, -1, 1) == '/') {
                $url = substr($url, 0, strlen($url) - 1);
            }

            return $url;
        }

        /**
         * The address that static files (scripts, styles, images) are served from: the `static_url` setting, or the site's own
         * address when there is none.
         *
         * @return string The address static files are served from.
         */
        function getStaticURL()
        {
            if (!empty($this->static_url)) {
                return $this->static_url;
            }

            return $this->getDisplayURL();
        }

        /**
         * Adds an email address to the list that may not register, in lower case. Call save() to keep the change.
         *
         * @param  string $email The address to block
         * @return array|bool The new list, or false when it is not an email address.
         */
        function addBlockedEmail($email)
        {
            if (filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $emails   = $this->getBlockedEmails();
                $emails[] = trim(strtolower($email));

                return $this->blocked_emails = $emails;
            }

            return false;
        }

        /**
         * The email addresses that are blocked from registering on this site.
         *
         * @return array An empty array when there are none.
         */
        function getBlockedEmails()
        {
            $emails = [];
            if (!empty($this->blocked_emails)) {
                $emails = $this->blocked_emails;
            }

            return $emails;
        }

        /**
         * Takes an email address off the blocklist. Call save() to keep the change.
         *
         * @param  string $email The address to take off
         * @return int|false How many entries were removed, or false when the blocklist is empty.
         */
        function removeBlockedEmail($email)
        {
            $count = 0;
            $email = trim(strtolower($email));
            if ($emails = $this->getBlockedEmails()) {
                foreach (array_keys($emails, $email, true) as $key) {
                    $count++;
                    unset($emails[$key]);
                }
                site()->config()->blocked_emails = $emails;

                return $count;
            }

            return false;
        }

        /**
         * Whether the email address is on the blocklist. Case does not matter. Something that is not an email address is not blocked.
         *
         * @param  string $email The address to look for
         * @return bool True when the address is on the blocklist
         */
        function emailIsBlocked($email)
        {
            $email = trim(strtolower($email));
            if (filter_var($email, FILTER_VALIDATE_EMAIL)) {
                if ($emails = $this->getBlockedEmails()) {
                    if (in_array($email, $emails)) {
                        return true;
                    }
                }
            }

            return false;
        }

        /**
         * The name of the site, or the empty string when it has none.
         *
         * @return string The site's title; empty when none is set.
         */
        function getTitle()
        {
            if (!empty($this->title)) {
                return $this->title;
            }

            return '';
        }

        /**
         * The description of the site, or the empty string when it has none.
         *
         * @return string The site's description; empty when none is set.
         */
        function getDescription()
        {
            if (!empty($this->description)) {
                return $this->description;
            }

            return '';
        }

        /**
         * The name of the folder the site's files are stored in (usually the site's host).
         *
         * The `file_path_host` setting wins when it is set. Otherwise the folder is found once and then kept as that setting.
         * A listener of `file/path/host` can change the answer.
         *
         * @return mixed|string The folder's name, as a listener leaves it
         */
        function getFileBaseDirName()
        {
            if (!empty($this->file_path_host)) {
                $host = $this->file_path_host;
            } else {
                $host = $this->filesFolderOfThisAddress();
            }
            $host = site()->events()->triggerEvent('file/path/host', ['host' => $host], $host);

            return $host;
        }

        /**
         * The folder of the site's files, as getFileBaseDirName() says, without keeping the decision: no setting is stored and no cache item is
         * written, so a caller that promised to write nothing (a dry run) keeps it. The folder is looked for as usual (it only reads).
         *
         * @return mixed|string The folder's name
         */
        function getFileBaseDirNameWithoutSettling()
        {
            $this->files_folder_readonly = true;
            try {
                return $this->getFileBaseDirName();
            } finally {
                $this->files_folder_readonly = false;
            }
        }

        /**
         * The folder of the site's files when no `file_path_host` names it: the one that holds them, found once a process
         * (`FilesFolderChoice`: the address's own folder or one of an old address that holds files, else the one folder in which a
         * file that the site's posts attach is found; never a folder that cannot be shown to be the site's) and then kept as the
         * setting, so it is decided once and no later request, process or folder can change it. Nothing from the request takes part.
         *
         * @param bool $forWrite a file is about to be written
         *
         * @return string The folder's name
         * @throws \Idno\Storage\Files\FileStoreException
         */
        protected function filesFolderOfThisAddress($forWrite = false)
        {
            $own = $this->pathHost();
            if ($this->files_folder === null) {
                $candidates = [$own];
                foreach (\Idno\Identity\SiteAddresses::previousFromConfig($this->bootConfig->all()) as $address) {
                    $previous = str_replace('www.', '', (string)parse_url($address, PHP_URL_HOST));
                    if ($previous !== '' && !in_array($previous, $candidates, true)) {
                        $candidates[] = $previous;
                    }
                }
                // "nothing to find" is remembered for a few minutes in the cache pool (not as a setting), so that processes that touch the
                // file store do not read the records each time; an upload settles the folder and forgets it
                $pool = \Idno\Core\Idno::container()->get(\Psr\Cache\CacheItemPoolInterface::class);
                $none = $pool->getItem('idno_files_folder_none_' . md5($own));
                if ($none->isHit()) {
                    $result = new \Idno\Storage\Files\FilesFolderResult(null, \Idno\Storage\Files\FilesFolderChoice::NONE, []);
                } else {
                    $result = \Idno\Core\Idno::container()->get(\Idno\Storage\Files\FilesFolderSettler::class)
                        ->settle($candidates, count($candidates) > 1, fn () => $this->attachedFileIds());
                    if ($result->kind === \Idno\Storage\Files\FilesFolderChoice::NONE) {
                        if (!$this->files_folder_readonly) {
                            $pool->save($none->set(true)->expiresAfter(300));
                        }
                    }
                }
                $this->files_folder_kind = $result->kind;
                $this->files_folder_moved = count($candidates) > 1;
                $this->files_folder = $own;
                if ($result->kind === \Idno\Storage\Files\FilesFolderChoice::HELD || $result->kind === \Idno\Storage\Files\FilesFolderChoice::ADOPTED) {
                    $this->files_folder = (string)$result->folder;
                    if ($this->files_folder_readonly) {
                        $this->files_folder_kind = null;
                    } else {
                        $this->rememberFilesFolder($this->files_folder);
                    }
                }
            }

            if ($forWrite && !in_array($this->files_folder_kind, [\Idno\Storage\Files\FilesFolderChoice::HELD, \Idno\Storage\Files\FilesFolderChoice::ADOPTED], true)) {
                if ($this->files_folder_kind === \Idno\Storage\Files\FilesFolderChoice::NONE && !$this->files_folder_final) {
                    // a site with no files: its first file settles the folder it makes
                    $this->rememberFilesFolder($own);
                    \Idno\Core\Idno::container()->get(\Psr\Cache\CacheItemPoolInterface::class)->deleteItem('idno_files_folder_none_' . md5($own));
                } elseif ($this->files_folder_kind === \Idno\Storage\Files\FilesFolderChoice::AMBIGUOUS || ($this->files_folder_kind === \Idno\Storage\Files\FilesFolderChoice::FAILED && $this->files_folder_moved)) {
                    // a site that has moved must not write where it cannot see its files, and one whose files are in several folders must not
                    // make one of them the winner: that is how a site splits
                    throw new \Idno\Storage\Files\FileStoreException('Uploads are unavailable: the folder of the site\'s files could not be found or told apart.');
                }
            }

            return $this->files_folder;
        }

        /**
         * Ids of files that the site's own records hold: what a folder must contain to be the site's. The records are read newest first, a
         * hundred at a time, and the ids are taken from the files a record attaches (`attachments`) and from a member's picture (`icon`),
         * until twenty are found or 2,000 records have been read: one query of a hundred records for each page, the same on every database.
         *
         * @return array The ids found (at most twenty); empty when no record attaches a file
         * @throws \Idno\Storage\Files\FileStoreException when the records cannot be read (that is not "no files")
         */
        protected function attachedFileIds()
        {
            $ids = [];
            try {
                $store    = \Idno\Core\Idno::container()->get(\Idno\Storage\RecordStore::class);
                $criteria = \Idno\Storage\Criteria::fromLegacyArray([]);
                for ($offset = 0; $offset < 2000 && count($ids) < 20; $offset += 100) {
                    $records = $store->find('entities', $criteria, 100, $offset);
                    foreach ($records as $record) {
                        $found = [];
                        foreach ((is_array($record['attachments'] ?? null) ? $record['attachments'] : []) as $attachment) {
                            if (is_array($attachment) && is_string($attachment['_id'] ?? null)) {
                                $found[] = $attachment['_id'];
                            }
                        }
                        if (is_string($record['icon'] ?? null) && preg_match('/^([a-f0-9]{32}|[a-f0-9]{24})(?:\/|$)/i', $record['icon'], $match)) {
                            $found[] = $match[1];
                        }
                        foreach ($found as $id) {
                            $ids[$id] = $id;
                        }
                    }
                    if (count($records) < 100) {
                        break;
                    }
                }
            } catch (\Throwable $e) {
                throw new \Idno\Storage\Files\FileStoreException('The site\'s records could not be read.', 0, $e);
            }

            return array_slice(array_values($ids), 0, 20);
        }

        /**
         * Settles the folder of the site's files before a first file is written to it (called by the file store). Does
         * nothing when `file_path_host` is already set.
         *
         * @throws \Idno\Storage\Files\FileStoreException when a site that has moved cannot find the folder of its files: nothing is written
         */
        function settleFilesFolderForWrite()
        {
            if (empty($this->file_path_host)) {
                $this->filesFolderOfThisAddress(true);
            }
        }

        /**
         * Keeps the folder as the site setting `file_path_host`, changing nothing else of the stored settings. A site with no stored settings
         * keeps it for this process only (no settings are made from nothing).
         *
         * @param string $folder The folder's name
         */
        protected function rememberFilesFolder($folder)
        {
            $this->config['file_path_host'] = $folder;
            $this->files_folder_final       = true;
            try {
                $stored = \Idno\Core\Idno::site()->db()->getAnyRecord('config');
                if (is_array($stored) && empty($stored['file_path_host'])) {
                    $stored['file_path_host'] = $folder;
                    if (!\Idno\Core\Idno::site()->db()->saveRecord('config', $stored)) {
                        \Idno\Core\Idno::site()->logging()->warning('The folder of the site\'s files could not be kept as the setting file_path_host.');
                    }
                }
            } catch (\Throwable $e) {
                \Idno\Core\Idno::site()->logging()->warning('The folder of the site\'s files could not be kept as the setting file_path_host: ' . get_class($e));
            }
        }

        /**
         * The site's host without a `www.`, for use in file paths and the like.
         *
         * @return string The host name with every `www.` removed.
         */
        function pathHost()
        {
            return str_replace('www.', '', $this->host);
        }

        /**
         * Whether the site's content is open to visitors who are not members. False for a site that is a walled garden
         * (the `walled_garden` setting).
         *
         * @return bool True when the site is open to visitors; false when it is a walled garden.
         */
        function isPublicSite()
        {
            if (empty($this->walled_garden)) {
                return true;
            }

            return false;
        }

        /**
         * Whether a member can connect several accounts of one syndication service (the `multi_syndication` setting).
         *
         * @return mixed The `multi_syndication` setting as stored, or false when it is not set.
         */
        function multipleSyndicationAccounts()
        {
            if (isset($this->multi_syndication)) {
                return $this->multi_syndication;
            }

            return false;
        }

        /**
         * Can new users be added to the site? Yes unless a listener of `users/add/check` says no.
         *
         * @return mixed The event's answer: true unless a listener changed it.
         */
        function canAddUsers()
        {
            $event = new Event();
            $event->setResponse(true);
            $event = site()->events()->dispatch('users/add/check', $event);

            return $event->response();
        }

        /**
         * Can the site administrator make this site private? Yes unless a listener of `site/walledgarden/check` says no.
         *
         * @return mixed The event's answer: true unless a listener changed it.
         */
        function canMakeSitePrivate()
        {
            $event = new Event();
            $event->setResponse(true);
            $event = site()->events()->dispatch('site/walledgarden/check', $event);

            return $event->response();
        }

        /**
         * Whether the site has no configuration yet: neither a boot configuration nor stored settings were found. That
         * is what sends a visitor to the installer.
         *
         * @return bool True when the site is still on its default configuration; false when it has one.
         */
        function isDefaultConfig()
        {
            if ($this->default_config) {
                return true;
            }

            return false;
        }

        /**
         * The content types the site's home page lists: every registered content type, unless a listener of the event `homepage/types` narrows
         * the list. The event's value is the list of registered classes; a listener leaves a list of them (fewer, or in another order). Only
         * registered content type classes are kept, each once; an answer that is not a list, or leaves none, is ignored and every type is listed.
         *
         * @return array<int, string> entity classes
         */
        function getHomepageContentTypes()
        {
            $registered = \Idno\Common\ContentType::getRegisteredClasses();
            $answer     = \Idno\Core\Idno::site()->events()->triggerEvent('homepage/types', ['registered' => $registered], $registered);
            if (!is_array($answer)) {
                return $registered;
            }
            $types = array();
            foreach ($answer as $class) {
                if (is_string($class) && in_array($class, $registered, true) && !in_array($class, $types, true)) {
                    $types[] = $class;
                }
            }

            return $types === array() ? $registered : $types;
        }

        /** @var bool whether this process has said that the stored hub is not used */
        private static $hubRefusalLogged = false;

        /**
         * The WebSub hub the site advertises (in the `Link` header, the head of every page, the feeds) and pings: the `hub` setting when it is a plain web
         * address (`UrlValidator::hubUrl()`), else ''. A value stored before the settings checked it is not used, and one warning a process says so
         * (it names the setting, never the value).
         *
         * @return string The hub's address, or the empty string when none is usable.
         */
        function getHub()
        {
            $stored = $this->hub;
            if (!is_string($stored) || $stored === '') {
                return '';
            }
            $hub = UrlValidator::hubUrl($stored);
            if ($hub === '' && !self::$hubRefusalLogged) {
                self::$hubRefusalLogged = true;
                \Idno\Core\Idno::site()->logging()->warning('The hub setting is not a plain web address, so no WebSub hub is advertised or pinged: change it on the site settings page');
            }

            return $hub;
        }

        /**
         * The most posts a page lists at once: a larger `items_per_page` (a setting stored before it was limited) is read as this.
         */
        const MAX_ITEMS_PER_PAGE = 100;

        /**
         * How many posts a page lists: the `items_per_page` setting, from 1 to MAX_ITEMS_PER_PAGE (a setting that is no number above zero is the default, 10).
         *
         * @return int The number of posts per page, from 1 to MAX_ITEMS_PER_PAGE.
         */
        function getItemsPerPage()
        {
            $items = (int)$this->items_per_page;

            return $items < 1 ? 10 : min($items, self::MAX_ITEMS_PER_PAGE);
        }

        /**
         * A folder that can be written to for temporary files: PHP's upload temporary folder, else the system's, else the
         * upload path, else `/tmp/`.
         *
         * @return string Usually with a trailing slash.
         */
        function getTempDir()
        {
            static $temp;

            $temp = ini_get('upload_tmp_dir');
            if (@is_dir($temp)) {
                return $this->sanitizePath($temp);
            }

            if (function_exists('sys_get_temp_dir')) {
                $temp = sys_get_temp_dir();
                if (is_dir($temp)) {
                    return $this->sanitizePath($temp);
                }
            }

            if (!empty($this->uploadpath)) {
                $temp = $this->uploadpath;
                if (is_dir($temp)) {
                    return $temp;
                }
            }

            $temp = '/tmp/';

            return $temp;
        }

        /**
         * Adds a trailing directory separator to a path when it has none.
         *
         * @param  string $path A folder path
         * @return string The path with a trailing separator
         */
        function sanitizePath($path)
        {
            if (substr($path, -1) != DIRECTORY_SEPARATOR) {
                $path .= DIRECTORY_SEPARATOR;
            }

            return $path;
        }

        /**
         * The layout of a post's address, `/:year/:slug`. It is fixed: a site no longer chooses one, and a
         * `permalink_structure` setting stored by a site that did is ignored.
         *
         * @return string Always `/:year/:slug`
         * @deprecated A post's address has one layout; use \Idno\Common\Entity::getURL() and getPermalinkRoute().
         */
        function getPermalinkStructure()
        {
            return '/:year/:slug';
        }

    }

}
