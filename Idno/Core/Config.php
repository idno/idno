<?php

    /**
     * Configuration management class
     *
     * @package    idno
     * @subpackage core
     */

namespace Idno\Core {

    class Config extends \Idno\Common\Component
    {

        public $config = array(
            'database'               => 'mysql',
            'dbstring'               => 'mongodb://localhost:27017',
            'dbname'                 => 'idno', // Default MongoDB database
            'sessionname'            => 'idno', // Default session name
            'boolean_search'         => true, // Should search be boolean?
            'open_registration'      => true, // Can anyone register for this system?
            'initial_plugins'        => array('Status', 'Text', 'Photo', 'IndiePub', 'ActivityPub', 'Portfolios'),
            'plugins'                => array(), // Default plugins
            'assets'                 => [      // Assets to be included
                                               'mediaelementplayer' => true,
                                               'fitvids'            => true,
            ],
            'themes'                 => array(),
            'antiplugins'            => array(),
            'alwaysplugins'          => array(),
            'prerequisiteplugins'    => array(),
            'directloadplugins'      => array(),
            'hiddenthemes'           => array(),
            'hiddenplugins'          => array(),
            'items_per_page'         => 10, // Default items per page
            'experimental'           => false, // A common way to enable experimental functions still in development
            'multitenant'            => false,
            'default_config'         => true, // This is a trip-switch - changed to false if configuration is loaded from an ini file / the db
            'loglevel'               => 5,
            'multi_syndication'      => true,
            'static_url'             => false,
            'user_avatar_favicons'   => true,
            'form_token_expiry'      => 3600,
            'show_privacy'           => true,
            'bypass_fulltext_search' => false,
            'permalink_structure'    => '/:year/:slug',
            'single_user'            => true,
            'pedantic_mode'          => false, // When true, PHP errors (including notices) will throw exceptions.
        );

        public $ini_config = array();

        /// What a secret is replaced with when the configuration is shown or exported
        const REDACTED = '** REDACTED **';

        /**
         * A copy of some settings with the secrets among them replaced by self::REDACTED, for
         * showing or exporting the configuration (the diagnostics report, the site export).
         *
         * A setting is taken to be a secret when its name says so: see isSecretSetting().
         * A secret that is empty is left as it is, so that it can be seen that it is not set.
         * Any other text has the user name and password taken out of every address in it
         * (scheme://user:password@host): see redactAddresses(). Lists of settings are gone
         * through at every depth.
         *
         * @param  array $settings Settings by name
         * @return array
         */
        static function redactSecrets(array $settings)
        {
            foreach ($settings as $name => $value) {
                if (is_string($name) && static::isSecretSetting($name)) {
                    if (!empty($value)) {
                        $settings[$name] = static::REDACTED;
                    }
                } else if (is_array($value)) {
                    $settings[$name] = static::redactSecrets($value);
                } else if (is_string($value)) {
                    $settings[$name] = static::redactAddresses($value);
                }
            }

            return $settings;
        }

        /// What follows "scheme://" in an address that holds a password: a colon, and an @ after it
        const ADDRESS_WITH_PASSWORD = <<<'PATTERN'
#([a-z][a-z0-9+.\-]*://)\S*:\S*@#i
PATTERN;

        /**
         * A text with the user name and password taken out of every address in it
         * (scheme://user:password@host), wherever in the text the address is.
         *
         * A password can hold any character, "/", "?", "#" and "@" included, and a user name can
         * be an email address, so nothing is read out of the part between "//" and the host: when
         * there is a colon after "//" and an @ after that colon, before any white space,
         * everything from "//" to the LAST @ is replaced. That removes more than the password
         * from an address such as https://host:8080/@name, which is the side to err on. An
         * address with no colon before an @ (https://host/@name) holds no password and is left
         * as it is.
         *
         * @param  string $text
         * @return string
         */
        static function redactAddresses($text)
        {
            return (string) preg_replace(static::ADDRESS_WITH_PASSWORD, '$1' . static::REDACTED . '@', (string) $text);
        }

        /**
         * A copy of PHP's server variables ($_SERVER, which holds the environment of the
         * process and the headers of the request) for showing them, as the diagnostics report
         * does. The names are all kept, so that it can be seen what is set; a value is replaced
         * by self::REDACTED when the variable is a secret (see isSecretServerVariable()), and
         * everything else goes through redactSecrets().
         *
         * @param  array $server Server variables by name
         * @return array
         */
        static function redactServerVariables(array $server)
        {
            foreach ($server as $name => $value) {
                if (static::isSecretServerVariable($name) && $value !== '' && $value !== null) {
                    $server[$name] = static::REDACTED;
                } elseif (is_string($value)) {
                    // What the request asked for and came from: a token or code in the query is a credential
                    $plain = strtoupper(preg_replace('/^(REDIRECT_)+/i', '', (string) $name));
                    if ($plain === 'QUERY_STRING') {
                        $server[$name] = QueryRedactor::query($value);
                    } elseif (in_array($plain, ['REQUEST_URI', 'UNENCODED_URL', 'HTTP_REFERER', 'HTTP_REFERRER'], true)) {
                        $server[$name] = QueryRedactor::uri($value);
                    }
                }
            }

            return static::redactSecrets($server);
        }

        /**
         * Is a server variable one whose value must not be shown? True for
         *  - a variable that sets a setting of the site (IDNO_<SETTING>, and KNOWN_<SETTING> as
         *    it was called before: see loadIniFiles()) when that setting is a secret by
         *    isSecretSetting(): IDNO_DBPASS and IDNO_SITE_SECRET, not IDNO_TITLE;
         *  - what a request carries to say who sent it: the Cookie, Authorization and
         *    Proxy-Authorization headers, the password and digest of HTTP authentication, and
         *    the signature of an API request (X-IDNO-SIGNATURE, X-KNOWN-SIGNATURE);
         *  - a name that ends in a word for a password (MYSQL_PWD, PGPASSWD; not PWD and OLDPWD
         *    themselves, which are the working folders of the process).
         * Apache puts REDIRECT_ before the name of a variable after an internal redirect, once
         * for each redirect, so the name is read without it. (Any other name that
         * isSecretSetting() knows, and an address with a password in it, such as
         * IDNO_DATABASE_URL, are left to redactSecrets().)
         *
         * @param  string $name
         * @return bool
         */
        static function isSecretServerVariable($name)
        {
            $name = preg_replace('/^(REDIRECT_)+/i', '', (string) $name);

            if (preg_match('/^(?:IDNO|KNOWN)_(.+)$/i', $name, $setting)) {
                return static::isSecretSetting(strtolower($setting[1]));
            }

            // PWD and OLDPWD are the shell's working folders; MYSQL_PWD is a password
            return (bool) preg_match('/(^|_)(COOKIE|AUTHORIZATION|SIGNATURE|PW|PASSWD)$|_PWD$|^PHP_AUTH_DIGEST$/i', $name);
        }

        /**
         * Does the name of a setting say that its value is a secret? True for a name that
         * contains "pass", "secret", "token", "key", "salt", "credential", "private" or
         * "signature", and for the database connection string and the proxy string, which
         * can hold a password. A name that ends in "expiry" or "lifetime" says how long a
         * secret lasts, and is not one. A plugin that stores a secret in the configuration
         * should give the setting such a name.
         *
         * @param  string $name
         * @return bool
         */
        static function isSecretSetting($name)
        {
            if (preg_match('/(expiry|lifetime)$/i', (string) $name)) {
                return false;
            }

            return (bool) preg_match('/pass|secret|token|key|salt|credential|private|signature|^dbstring$|^proxy_string$/i', (string) $name);
        }

        /// Settings that describe the server the site runs on (its database, paths, sessions,
        /// outbound proxy) and not the site. They belong to the configuration file or the
        /// environment, though save() can leave a copy of some of them in the database.
        const SERVER_SETTINGS = [
            'database', 'dbname', 'dbuser', 'dbpass', 'dbhost', 'dbport', 'dbstring', 'dbauthsrc',
            'path', 'url', 'host', 'feed', 'uploadpath', 'upload_tmp_dir',
            'session_path', 'session_hash_function', 'sessions_database', 'sessions_storage',
            'cookie_jar', 'proxy_string', 'proxy_type', 'disable_ssl_verify',
            'antiplugins', 'alwaysplugins', 'bypass_fulltext_search', 'external_plugin_path', 'directloadplugins',
        ];

        /**
         * The settings that were saved in the database by the site itself: the stored
         * configuration record, without the settings that describe the server
         * (self::SERVER_SETTINGS) and without anything that the site's configuration file or
         * environment sets. (The record holds a copy of most of those values too, because
         * save() writes the loaded configuration back.)
         *
         * @return array
         */
        function getStoredSettings()
        {
            $stored = \Idno\Core\Idno::site()->db()->getAnyRecord('config');
            if (!is_array($stored)) {
                return [];
            }

            return array_diff_key($stored, (array) $this->ini_config, array_flip(static::SERVER_SETTINGS));
        }

        /**
         * We're overloading the "get" method for the configuration
         * class, so you can simply check $config->property to get
         * a configuration value.
         */

        function &__get($name)
        {
            if ($name == 'config') {
                return $this->config;
            }

            return $this->config[$name];
        }

        /**
         * Overloading the "set" method for the configuration class,
         * so you can simply set $configuration->property = $value to
         * overwrite configuration values.
         */

        function __set($name, $value)
        {
            if ($name == 'config') {
                $this->config = $value;
            }

            return $this->config[$name] = $value;
        }

        /**
         * Overloading the entity property isset check, so that
         * isset($entity->property) and empty($entity->property)
         * work as expected.
         */

        function __isset($name)
        {
            if (!empty($this->config[$name])) {
                return true;
            }

            return false;
        }

        /**
         * Retrieves configuration information from the database, if possible - while
         * ensuring that config.ini overwrites db fields.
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
                unset($config['session_path']);
                unset($config['session_hash_function']);
                unset($config['sessions_database']);
                unset($config['sessions_storage']);
                unset($config['cookie_jar']);
                unset($config['proxy_string']);
                unset($config['proxy_type']);
                unset($config['disable_ssl_verify']);
                unset($config['upload_tmp_dir']);
                unset($config['bypass_fulltext_search']);
                unset($config['external_plugin_path']); // Boot-only: decides which code the site loads
                unset($config['directloadplugins']);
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
                $this->config['plugins'][] = 'Portfolios';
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
         * The folders configuration files are read from, in the order they are read.
         *
         * @return string[]
         */
        protected function configurationPaths()
        {
            return [
                $this->path,                    // Check old location (Warning: @deprecated and will be removed in future installs)
                $this->path . '/configuration'  // Check for configuration in the new location
            ];
        }

        /**
         * The names a per-domain configuration file may have, without ".ini", in the order they are
         * tried: the host as it is in the site's address, and then, for a host that begins with
         * "www.", the host without it. That second name is what the host goes by everywhere else:
         * `host` once init() has finished, the `hosts/<host>/` folders of plugins and themes, the
         * database of a multitenant site and its folder of uploads. Only the first file found is
         * read, so a site that has a file named with "www." is configured by that file alone.
         *
         * @return string[]
         */
        protected function hostConfigurationNames()
        {
            $host  = (string) $this->host;
            $names = [$host];
            if (substr($host, 0, 4) == 'www.') {
                $names[] = substr($host, 4);
            }

            return $names;
        }

        /// The words that config.ini reads as on and as off; an environment variable means the same by them
        const ENVIRONMENT_WORDS = [
            'true' => true, 'on' => true, 'yes' => true,
            'false' => false, 'off' => false, 'no' => false, 'none' => false, 'null' => false,
        ];

        /// Settings that hold a name or other words of the operator's own, and are never a switch
        const TEXT_SETTINGS = ['title', 'description', 'dbname', 'dbuser', 'sessionname', 'from_name', 'smtp_username'];

        /**
         * What the value of an IDNO_ or KNOWN_ environment variable is as a setting. A variable is
         * always text, so "false" would be a text that is not empty, and a setting that code tests
         * with empty() or as a condition (`debug`, say) would be on. A value that is exactly one of
         * self::ENVIRONMENT_WORDS, in any letter case, is that boolean; any other value, "0", "1"
         * and the empty text included, is returned as it is.
         *
         * A setting that is text by its nature (isTextSetting(): a password, a key, the site's
         * name) is never read as a switch: config.ini can say dbpass = "no" in quotes, and the
         * environment has no quotes to say it with.
         *
         * @param  mixed       $value
         * @param  string|null $setting The name of the setting the value is for, when known
         * @return mixed
         */
        static function environmentValue($value, $setting = null)
        {
            if (is_string($value) && !static::isTextSetting($setting)) {
                $word = strtolower($value);
                if (array_key_exists($word, static::ENVIRONMENT_WORDS)) {
                    return static::ENVIRONMENT_WORDS[$word];
                }
            }

            return $value;
        }

        /**
         * Is a setting text by its nature, so that no word given for it turns it on or off? True
         * for the names in self::TEXT_SETTINGS and for a name that ends in a word for a secret
         * (dbpass, smtp_password, site_secret, api_key, some_token, salt). The word must end the
         * name: bypass_fulltext_search and show_api_keys are switches.
         *
         * @param  string|null $name
         * @return bool
         */
        static function isTextSetting($name)
        {
            $name = strtolower((string) $name);

            return in_array($name, static::TEXT_SETTINGS, true)
                || (bool) preg_match('/(^|_)(db)?(pass|password|passwd|secret|key|token|salt)$/', $name);
        }

        /**
         * Load configuration from ini files
         */
        function loadIniFiles()
        {
            if (empty($this->ini_config)) {

                $this->ini_config = array();

                foreach ($this->configurationPaths() as $path) {

                    if ($config = @parse_ini_file($path . '/config.ini', true)) {
                        if (!empty($config)) {
                            $this->default_config = false;
                            $this->ini_config     = array_replace_recursive($config, $this->ini_config);
                        }
                    }
                    if (file_exists($path . '/config.json')) {
                        if ($json = file_get_contents($path . '/config.json')) {
                            if ($json = json_decode($json, true)) {
                                if (!empty($json)) {
                                    $this->default_config = false;
                                    $this->ini_config     = array_replace_recursive($this->ini_config, $json);
                                }
                            }
                        }
                    }
                    $dbUrl = $_ENV['IDNO_DATABASE_URL'] ?? $_ENV['KNOWN_DATABASE_URL'] ?? null;
                    if ($dbUrl) {
                        $parsed = parse_url($dbUrl);
                        $this->ini_config['database'] = $parsed['scheme'];
                        $this->ini_config['dbname'] = basename($parsed['path']);
                        $this->ini_config['dbuser'] = $parsed['user'];
                        $this->ini_config['dbpass'] = $parsed['pass'];
                        $this->ini_config['dbhost'] = $parsed['host'];
                        $this->ini_config['dbport'] = $parsed['port'];
                    }

                    $uploadPath = $_ENV['IDNO_UPLOAD_PATH'] ?? $_ENV['KNOWN_UPLOAD_PATH'] ?? null;
                    if ($uploadPath) {
                        $this->ini_config['uploadpath'] = $uploadPath;
                    }

                    // Per domain configuration: one file, the first of the host's names that has one
                    foreach ($this->hostConfigurationNames() as $name) {
                        if ($config = @parse_ini_file($path . '/' . $name . '.ini', true)) {
                            unset($this->ini_config['initial_plugins']);  // Don't let plugin settings be merged
                            unset($this->ini_config['alwaysplugins']);
                            unset($this->ini_config['antiplugins']);
                            $this->ini_config = array_replace_recursive($this->ini_config, $config);
                            break;
                        }
                    }
                }

                // Check environment variables and set as appropriate
                // IDNO_ prefixed variables take precedence over KNOWN_ prefixed ones
                foreach ($_SERVER as $name => $val) {
                    if (substr($name, 0, 5) == 'IDNO_') {
                        $configName = strtolower(str_replace('IDNO_', '', $name));
                        $this->ini_config[$configName] = static::environmentValue($val, $configName);
                    }
                }
                // Backwards compat: also process KNOWN_ but don't override IDNO_ values
                foreach ($_SERVER as $name => $val) {
                    if (substr($name, 0, 6) == 'KNOWN_') {
                        $configName = strtolower(str_replace('KNOWN_', '', $name));
                        if (!isset($this->ini_config[$configName])) {
                            $this->ini_config[$configName] = static::environmentValue($val, $configName);
                        }
                    }
                }

                // Perform some sanity checks on some user contributed settings
                if (isset($this->ini_config['uploadpath'])) {
                    $this->ini_config['uploadpath'] = rtrim($this->ini_config['uploadpath'], ' /') . '/'; // End trailing slash insanity once and for all
                }
                unset($this->ini_config['path']); // Path should always be derived
                unset($this->ini_config['host']); // Host should always come from URL
            }

            if (!empty($this->ini_config)) {
                $this->config = array_replace_recursive($this->config, $this->ini_config);
            }
        }

        /**
         * Saves configuration information to the database, if possible.
         *
         * @return true|false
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
            unset($array['disable_ssl_verify']);
            unset($array['idno_hub']);
            unset($array['idno_hubs']);
            unset($array['known_hub']);
            unset($array['known_hubs']);
            unset($array['directloadplugins']);
            unset($array['external_plugin_path']);
            unset($array['bypass_fulltext_search']);
            unset($array['filter_shell']);

            /* $array['_id'] = 'config'; // Hardcode configuration ID */ // MP: Removed as not compatible with Mongo. If hard coded IDs are absolutely necessary, another way needs to be found.

            if (\Idno\Core\Idno::site()->db()->saveRecord('config', $array)) {
                $this->init();
                $this->load();

                return true;
            }

            $this->init();
            $this->load();

            return false;
        }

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
            $this->idno_hub                  = false;
            $this->idno_hubs                 = [];
            $this->known_hub                 = false;
            $this->known_hubs                = [];
            $this->hub                       = 'https://withknown.superfeedr.com/';
            $this->session_path              = session_save_path(); // Session path when not storing sessions in the database
            $this->session_hash_function     = 'sha256'; // Default hash function
            $this->sessions_database         = true; // Let the database handle the session
            $this->disable_cleartext_warning = false; // Set to true to disable warning when access credentials are sent in the clear
            $this->cookie_jar                = rtrim(sys_get_temp_dir(), '/\\') . DIRECTORY_SEPARATOR; // Cookie jar for API requests, default location isn't terribly secure on shared hosts!
            $this->multi_syndication         = true; // Do we allow multiple accounts per syndication endpoint?

            $this->loadIniFiles();
            $this->sanitizeValues();

            if (substr($this->host, 0, 4) == 'www.') {
                $this->host = substr($this->host, 4);
            }

            if ($this->multitenant) {
                $dbname       = $this->dbname;
                $host         = $this->host;
                $this->dbname = preg_replace('/[^0-9a-z\.\-\_]/i', '', $host);

                // Idno now defaults to not including periods in database names for multitenant installs. Add
                // 'multitenant_periods = true' to config.ini if you wish to override this.
                if (empty($this->multitenant_periods)) {
                    $this->dbname = str_replace('.', '_', $this->dbname);
                }

                if (empty($this->dbname)) {
                    $this->dbname = $dbname;
                }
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
         * Attempt to detect your idno configuration's server name.
         */
        protected function detectBaseURL()
        {

            // Otherwise, use the standard server name header
            if (!empty($_SERVER['SERVER_NAME'])) {

                // Servername specified, so we can construct things in the normal way.
                $url = (\Idno\Common\Page::isSSL() ? 'https://' : 'http://') . $_SERVER['SERVER_NAME'];
                if (!empty($_SERVER['HTTP_X_FORWARDED_PORT'])) {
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
         * Return a version of the URL suitable for displaying in templates etc
         *
         * @return string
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
         * Retrieve the canonical URL of the site
         *
         * @return string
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
         * Returns the upload path for Idno.
         *
         * @return string
         */
        function getUploadPath()
        {
            return $this->uploadpath;
        }

        /**
         * Returns the installation path for Idno.
         *
         * @return string
         */
        function getPath()
        {
            return $this->path;
        }

        /**
         * Make sure configuration values are what you'd expect
         */
        protected function sanitizeValues()
        {
            $this->url        = $this->sanitizeURL($this->url);
            $this->static_url = $this->sanitizeURL($this->static_url);
        }

        /**
         * Given a URL, ensure it fits the content standards we need
         *
         * @param  $url
         * @return bool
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
         * Make sure attachment URL is pointing to the right place
         *
         * @param  $url
         * @return mixed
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
         * Get a version of the URL without URI scheme or trailing slash
         *
         * @return string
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
         * Retrieves the URL for static assets
         *
         * @return string
         */
        function getStaticURL()
        {
            if (!empty($this->static_url)) {
                return $this->static_url;
            }

            return $this->getDisplayURL();
        }

        /**
         * Adds an email address to the blocked list
         *
         * @param  $email
         * @return array|bool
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
         * Retrieve an array of email addresses that are blocked from registering on this site.
         *
         * @return array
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
         * Remove an email address from the blocklist
         *
         * @param  $email
         * @return array|bool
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
         * Is the specified email address blocked from registering?
         *
         * @param  $email
         * @return bool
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
         * Does this site have SSL?
         *
         * @return bool
         */
        function hasSSL()
        {
            if (substr_count(site()->config()->getURL(), 'https://') || !empty($this->config()->force_ssl)) {
                return true;
            }

            return false;
        }

        /**
         * Retrieve the name of this site
         *
         * @return string
         */
        function getTitle()
        {
            if (!empty($this->title)) {
                return $this->title;
            }

            return '';
        }

        /**
         * Retrieve the description of this site
         *
         * @return string
         */
        function getDescription()
        {
            if (!empty($this->description)) {
                return $this->description;
            }

            return '';
        }

        /**
         * Returns the base folder name to use when storing files (usually the site host)
         *
         * @return mixed|string
         */
        function getFileBaseDirName()
        {
            $host = $this->pathHost();
            if (!empty($this->file_path_host)) {
                $host = $this->file_path_host;
            }
            $host = site()->events()->triggerEvent('file/path/host', ['host' => $host], $host);

            return $host;
        }

        /**
         * Return a normalized version of the host, for use in file paths etc
         *
         * @return string
         */
        function pathHost()
        {
            return str_replace('www.', '', $this->host);
        }

        /**
         * Is this site's content available to non-members?
         *
         * @return bool
         */
        function isPublicSite()
        {
            if (empty($this->walled_garden)) {
                return true;
            }

            return false;
        }

        /**
         * Does this site allow users to have multiple syndication accounts?
         *
         * @return bool
         */
        function multipleSyndicationAccounts()
        {
            if (isset($this->multi_syndication)) {
                return $this->multi_syndication;
            }

            return false;
        }

        /**
         * Can new users be added to the site? Defaults to true; uses a hook to determine.
         *
         * @return bool
         */
        function canAddUsers()
        {
            $event = new Event();
            $event->setResponse(true);
            $event = site()->events()->dispatch('users/add/check', $event);

            return $event->response();
        }

        /**
         * Can the site administrator make this site private? Defaults to true; uses a hook to determine.
         *
         * @return bool
         */
        function canMakeSitePrivate()
        {
            $event = new Event();
            $event->setResponse(true);
            $event = site()->events()->dispatch('site/walledgarden/check', $event);

            return $event->response();
        }

        /**
         * Is this the default site configuration?
         *
         * @return bool
         */
        function isDefaultConfig()
        {
            if ($this->default_config) {
                return true;
            }

            return false;
        }

        /**
         * Get the content types that this site should display on its homepage.
         *
         * @return array
         */
        function getHomepageContentTypes()
        {
            $friendly_types = array();
            if ($temp_types = $this->default_feed_content) {
                if (is_array($temp_types)) {
                    foreach ($temp_types as $temp_type) {
                        if ($content_type_class = \Idno\Common\ContentType::categoryTitleToClass($temp_type)) {
                            $friendly_types[] = $content_type_class;
                        }
                    }
                }
            }

            return $friendly_types;
        }

        /**
         * Attempt to get a temporary folder suitable for writing in.
         *
         * @return string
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
         * Add a trailing slash to the ends of paths
         *
         * @todo   Further sanitization tasks
         * @param  $path
         * @return string
         */
        function sanitizePath($path)
        {
            if (substr($path, -1) != DIRECTORY_SEPARATOR) {
                $path .= DIRECTORY_SEPARATOR;
            }

            return $path;
        }

        /**
         * Get the configured permalink structure for posts in the
         * format /:tag1/:tag2
         *
         * @return string
         */
        function getPermalinkStructure()
        {
            if (empty($this->permalink_structure)) {
                return '/:year/:slug';
            }

            return $this->permalink_structure;
        }

    }

}
