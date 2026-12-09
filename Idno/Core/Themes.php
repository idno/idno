<?php

    /**
     * Theme management class
     *
     * @package    idno
     * @subpackage core
     */

namespace Idno\Core {

    class Themes extends \Idno\Common\Component
    {

        public $theme = ''; // Property containing the current theme (blank if none)
        public $themes = array(); // Array containing instantiated theme controllers

        /**
         * The name the look that is built into Idno 2026 had when it was a theme. A site whose stored `theme` setting is
         * this name renders the built-in look and loads no theme.
         */
        public const BUILT_IN = 'Twenty26';

        /**
         * Themes that are no longer bundled; a site configured to use one uses the built-in look instead.
         */
        public const RETIRED = ['Black', 'Cherwell', 'ElkinsPark', 'Fauvists', 'Green', 'Kandinsky', 'MarketStreet', 'Solo'];

        /**
         * The theme to load for a configured theme name: the empty string (no theme: the built-in look) for the built-in
         * look's old name and for a retired theme, otherwise the name unchanged (including the name of a theme that is
         * merely missing).
         *
         * @param  string $configured
         * @return string
         */
        public static function resolve(string $configured): string
        {
            return $configured === self::BUILT_IN || in_array($configured, self::RETIRED, true) ? '' : $configured;
        }

        /**
         * On initialization, the theme management class loads the current theme and sets it as
         * a template directory
         */
        public function init()
        {

            if (!empty(site()->config()->theme)) {
                $this->theme = self::resolve(site()->config()->theme);
                if ($this->theme !== '' && $this->requestHasHostHeader()) {
                    if (file_exists(\Idno\Core\Idno::site()->config()->path . '/Themes/' . $this->theme . '/theme.ini')) {
                        \Idno\Core\Bonita\Main::additionalPath(site()->config()->path . '/Themes/' . $this->theme);
                        $config = parse_ini_file(\Idno\Core\Idno::site()->config()->path . '/Themes/' . $this->theme . '/theme.ini', true);
                    }
                }
                if (!empty($config)) {
                    if (!empty($config['extensions'])) {
                        $extensions = $config['extensions'];
                    } else if (!empty($config['Extensions'])) {
                        $extensions = $config['Extensions'];
                    }
                    if (!empty($extensions)) {
                        foreach ($extensions as $template => $extension) {
                            site()->template()->extendTemplate($template, $extension);
                        }
                    }
                    if (!empty($config['prepend extensions'])) {
                        $prep_extensions = $config['prepend extensions'];
                    } else if (!empty($config['Prepend Extensions'])) {
                        $prep_extensions = $config['Prepend Extensions'];
                    }
                    if (!empty($prep_extensions)) {
                        foreach ($prep_extensions as $template => $extension) {
                            //site()->template()->extendTemplate($template, $extension, true);
                            site()->template()->prependTemplate($template, $extension, true);
                        }
                    }
                    if (is_subclass_of("Themes\\{$this->theme}\\Controller", 'Idno\\Common\\Theme')) {
                        $class                      = "Themes\\{$this->theme}\\Controller";
                        $this->themes[$this->theme] = new $class();
                    }
                }
            }

        }

        /**
         * If the configured theme is a retired one, saves the replacement (no theme: the built-in
         * look) in the site configuration and tells the administrator, once. The built-in look's old
         * name is resolved on load and never saved or announced: it renders the same. Does nothing unless the current
         * user is an admin on a web request, so visitors never write the configuration and
         * see no message. It runs after the user is authenticated (Idno::__construct), which
         * is after init(): the session user is not known when this class is built.
         *
         * @return void
         */
        public function announceRetiredTheme()
        {
            $configured = (string)site()->config()->theme;
            // A theme pinned in config.ini or the environment would override the saved value on
            // every load, so saving and announcing would repeat forever: leave it alone.
            // (Same data as SiteSettings::isOverridden('theme'): ini_config is the boot config.)
            if (array_key_exists('theme', site()->config()->ini_config)) {
                return;
            }
            if (!$this->requestHasHostHeader() || !in_array($configured, self::RETIRED, true) || !site()->session()->isAdmin()) {
                return;
            }
            // For an admin authenticated by API token the setting is saved but the session notice may never be seen.
            $theme = self::resolve($configured);
            site()->config()->config['theme'] = $theme;
            site()->config()->theme           = $theme;
            site()->config()->save();
            site()->session()->addMessage(site()->language()->_('The %s theme has been retired. Your site now uses Idno 2026.', [$configured]));
        }

        /**
         * Whether this process is serving a request that carries a Host header.
         *
         * Preserved legacy condition: the configured theme is loaded only in that case, so a
         * theme is loaded for web requests but not on the console, which has no Host header.
         * (It used to be tested by whether a multi-tenant host constant, defined from the Host
         * header, existed.)
         *
         * @return bool
         */
        private function requestHasHostHeader()
        {
            return !empty($_SERVER['HTTP_HOST']);
        }

        /**
         * Retrieves the array of loaded theme objects
         *
         * @return array
         */
        public function get()
        {
            return $this->theme;
        }

        /**
         * Retrieves a list of stored themes (but not necessarily loaded ones)
         *
         * @return array
         */
        public function getStored()
        {
            $themes = array();
            if ($folders = scandir(\Idno\Core\Idno::site()->config()->path . '/Themes')) {
                foreach ($folders as $folder) {
                    if ($folder != '.' && $folder != '..') {
                        if (file_exists(\Idno\Core\Idno::site()->config()->path . '/Themes/' . $folder . '/theme.ini')) {
                            if (!in_array($folder, site()->config()->hiddenthemes)) {
                                $themes[$folder]                              = parse_ini_file(\Idno\Core\Idno::site()->config()->path . '/Themes/' . $folder . '/theme.ini', true);
                                $themes[$folder]['Theme description']['path'] = \Idno\Core\Idno::site()->config()->path . '/Themes/' . $folder . '/';
                                $themes[$folder]['Theme description']['url']  = \Idno\Core\Idno::site()->config()->getURL() . 'Themes/' . $folder . '/';
                            }
                        }
                    }
                }
            }

            $themes[''] = array(
                'Theme description' => array(
                    'name'         => \Idno\Core\Idno::site()->language()->_('Idno 2026 (built in)'),
                    'version'      => '0.1',
                    'author'       => "Idno",
                    'author_email' => "hello@idno.co",
                    'author_url'   => "https://idno.co",
                    'description'  => \Idno\Core\Idno::site()->language()->_('The look Idno comes with. An installed theme overrides its templates.')
                )
            );

            ksort($themes);

            return $themes;
        }

    }

}

