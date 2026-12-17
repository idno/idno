<?php

    /**
     * Plugin management class
     *
     * @package    idno
     * @subpackage core
     */

namespace Idno\Core {

    use Idno\Common\Plugin;

    class Plugins extends \Idno\Common\Component
    {
        public $plugins = array(); // Property containing instantiated plugin classes

        /// Bundled plugins that have been renamed: the old name, and the name the plugin has now
        const RENAMED = [
            'StandardSiteSync' => 'Atmosphere',
        ];

        /**
         * On initialization, the plugin management class loads plugins from the system
         * configuration and saves an instantiated copy of each one in its local $plugins
         * array property.
         */
        public function init()
        {

            // A plugin the kernel left out because its code does not load or its services cannot be wired is out as a whole: its Main is
            // not built, so it registers no pages, listeners or reserved addresses (the plugins page says why).
            $broken = $this->brokenPlugins();

            // A plugin's code comes from the checkout, then from the boot-only external_plugin_path, then from a folder of the server's
            // directloadplugins, as Idno\Kernel\InstalledPlugins finds it: a direct-load folder never replaces a plugin found earlier.
            if (!empty(\Idno\Core\Idno::site()->config()->directloadplugins)) {
                foreach (\Idno\Core\Idno::site()->config()->directloadplugins as $plugin => $folder) {
                    $plugin = (string) $plugin;
                    if (!preg_match('/\A[a-zA-Z][a-zA-Z0-9]*\z/', $plugin) || isset($broken[$plugin])) {
                        continue;
                    }
                    $this->loadFromExternalPath($plugin);
                    if (!class_exists("IdnoPlugins\\{$plugin}\\Main")) {
                        @include $folder . '/Main.php';
                    }
                }
            }

            if (!empty(\Idno\Core\Idno::site()->config()->prerequisiteplugins)) {
                \Idno\Core\Idno::site()->config()->prerequisiteplugins = array_unique(\Idno\Core\Idno::site()->config()->prerequisiteplugins);
                foreach (\Idno\Core\Idno::site()->config()->prerequisiteplugins as $plugin) {
                    if (isset($broken[(string) $plugin])) {
                        continue;
                    }
                    if (is_subclass_of("IdnoPlugins\\{$plugin}\\Main", 'Idno\\Common\\Plugin')) {
                        $class = "IdnoPlugins\\{$plugin}\\Main";
                        if (empty($this->plugins[$plugin])) {
                            $this->plugins[$plugin] = new $class();
                        }
                    }
                }
            }
            if (!empty(\Idno\Core\Idno::site()->config()->alwaysplugins)) {
                if (empty(\Idno\Core\Idno::site()->config()->plugins)) {
                    \Idno\Core\Idno::site()->config()->plugins = [];
                }
                \Idno\Core\Idno::site()->config()->plugins = array_merge(\Idno\Core\Idno::site()->config()->plugins, \Idno\Core\Idno::site()->config()->alwaysplugins);
            }
            if (!empty(\Idno\Core\Idno::site()->config()->plugins)) {
                \Idno\Core\Idno::site()->config()->plugins = self::currentNames(\Idno\Core\Idno::site()->config()->plugins);
                foreach (\Idno\Core\Idno::site()->config()->plugins as $plugin) {
                    if (!in_array($plugin, \Idno\Core\Idno::site()->config()->antiplugins) && !isset($broken[(string) $plugin])) {
                        $this->loadFromExternalPath((string)$plugin);
                        if (is_subclass_of("IdnoPlugins\\{$plugin}\\Main", 'Idno\\Common\\Plugin')) {
                            $class = "IdnoPlugins\\{$plugin}\\Main";
                            if (empty($this->plugins[$plugin])) {
                                $this->plugins[$plugin] = new $class();
                            }
                        }
                    }
                }
            }

            // The site knows its plugins from here on, so a listener of `plugins/loaded` (a plugin's container listener among them) can ask.
            \Idno\Core\Idno::site()->setPlugins($this);
            \Idno\Core\Idno::site()->events()->triggerEvent('plugins/loaded');
        }

        /**
         * The plugins the kernel left out (name => reason): none when the site runs without the kernel's container, or with one that
         * does not have the list.
         *
         * @return array<string, string>
         */
        private function brokenPlugins(): array
        {
            try {
                $container = \Idno\Core\Idno::container();
            } catch (\LogicException) {
                return [];
            }

            return $container->has(\Idno\Kernel\BrokenPlugins::class) ? $container->get(\Idno\Kernel\BrokenPlugins::class)->all() : [];
        }

        /**
         * A list of plugin names with every renamed plugin under the name it has now, once each: a site that enabled a plugin under its old
         * name still has it enabled, and its administration page shows the plugin as on.
         *
         * @param  mixed $plugins
         * @return string[]
         */
        public static function currentNames($plugins): array
        {
            $names = [];
            foreach ((array) $plugins as $plugin) {
                if (is_string($plugin) && $plugin !== '') {
                    $names[] = self::RENAMED[$plugin] ?? $plugin;
                }
            }

            return array_values(array_unique($names));
        }

        /**
         * Loads the code of a plugin that is on the plugin list from the IdnoPlugins directory of the boot-only
         * `external_plugin_path`, when the checkout has no such plugin. The folder is derived here, from the server's
         * configuration and the plugin's name, and is never read from the stored settings.
         *
         * @param string $plugin
         */
        private function loadFromExternalPath(string $plugin): void
        {
            $path = \Idno\Core\Idno::site()->config()->external_plugin_path;
            if (empty($path) || !is_string($path) || !preg_match('/\A[a-zA-Z][a-zA-Z0-9]*\z/', $plugin)) {
                return;
            }
            if (class_exists("IdnoPlugins\\{$plugin}\\Main")) {
                return;
            }
            @include_once $path . '/IdnoPlugins/' . $plugin . '/Main.php';
        }

        /**
         * Magic method to return the instantiated plugin object when
         * $Plugins->plugin_name is accessed
         *
         * @param  $name
         * @return mixed
         */
        public function __get($name)
        {
            if (!empty($this->plugins[$name])) {
                return $this->plugins[$name];
            }

            return null;
        }

        /**
         * Magic method to check for the existence of plugin objects as properties
         * on the plugin handler object
         *
         * @param  $name
         * @return bool
         */
        public function __isset($name)
        {
            if (!empty($this->plugins[$name])) {
                return true;
            }

            return false;
        }

        /**
         * Retrieves the array of loaded plugin objects
         *
         * @return array
         */
        public function getLoaded()
        {
            return $this->plugins;
        }

        /**
         * Retrieve the Plugin object associated with a loaded plugin
         *
         * @param  string $plugin Plugin name
         * @return bool|\Idno\Common\Plugin
         */
        public function get($plugin)
        {
            if (!empty($this->plugins[$plugin])) {
                return $this->plugins[$plugin];
            }

            return false;
        }

        /**
         * Is the specified plugin allowed to be displayed?
         *
         * @param  $plugin
         * @return bool
         */
        public function isVisible($plugin)
        {
            if (empty(\Idno\Core\Idno::site()->config()->hiddenplugins)) {
                return true;
            }
            if (!in_array($plugin, \Idno\Core\Idno::site()->config()->hiddenplugins)) {
                return true;
            }

            return false;
        }

        /**
         * Retrieves a list of stored plugins (but not necessarily loaded ones): every installed plugin, from the checkout,
         * external_plugin_path and directloadplugins, as Idno\Kernel\InstalledPlugins finds them
         *
         * @return array
         */
        public function getStored()
        {
            $plugins = array();
            foreach (\Idno\Kernel\InstalledPlugins::discover(\Idno\Core\Idno::site()->config()->path) as $installed) {
                $folder = $installed->name;
                if ($this->isAllowed($folder)) {

                    // See if we can load some values from a package.json
                    if (file_exists($installed->directory . '/package.json')) {
                        $plugins[$folder]= [];
                        $plugins[$folder]['Plugin description'] = array_replace_recursive($plugins[$folder], json_decode(file_get_contents($installed->directory . '/package.json'), true));
                    }

                    // Get stuff from plugin.ini
                    if (file_exists($installed->directory . '/plugin.ini')) {
                        $plugins[$folder]= [];
                        $plugins[$folder] = array_replace_recursive($plugins[$folder], parse_ini_file($installed->directory . '/plugin.ini', true));
                    }
                }
            }
            ksort($plugins);

            return $plugins;
        }

        /**
         * Is the specified plugin allowed to be loaded?
         *
         * @param  $plugin
         * @return bool
         */
        public function isAllowed($plugin)
        {
            if (empty(\Idno\Core\Idno::site()->config()->antiplugins)) {
                return true;
            }
            if (!in_array($plugin, \Idno\Core\Idno::site()->config()->antiplugins)) {
                return true;
            }
            if (!empty(\Idno\Core\Idno::site()->config()->prerequisiteplugins)) {
                if (in_array($plugin, \Idno\Core\Idno::site()->config()->prerequisiteplugins)) {
                    return true;
                }
            }
            if (!empty(\Idno\Core\Idno::site()->config()->alwaysplugins)) {
                if (in_array($plugin, \Idno\Core\Idno::site()->config()->alwaysplugins)) {
                    return true;
                }
            }

            return false;
        }

        /**
         * Retrieves the number of bytes stored by all plugins in the system.
         *
         * @return int
         */
        public function getTotalFileUsage()
        {
            if ($usage = $this->getFileUsageByPlugin()) {
                return (int)array_sum($usage);
            }

            return 0;
        }

        /**
         * Retrieves the file bytes stored by each plugin
         *
         * @return array
         */
        public function getFileUsageByPlugin()
        {
            $usage = [];
            if (!empty($this->plugins)) {
                foreach ($this->plugins as $plugin) {
                    if ($plugin instanceof Plugin) {
                        $usage[$plugin->getClass()] = (int)$plugin->getFileUsage();
                    }
                }
            }

            return $usage;
        }

        /**
         * Enable a specific plugin
         *
         * @param  string $plugin
         * @return boolean
         */
        public function enable($plugin)
        {

            if (!$this->exists($plugin)) {
                return false;
            }

            \Idno\Core\Idno::site()->events()->triggerEvent('plugin/load/' . $plugin);

            \Idno\Core\Idno::site()->config()->config['plugins'][] = $plugin;

            \Idno\Core\Idno::site()->config()->config['plugins'] = array_unique(\Idno\Core\Idno::site()->config()->config['plugins']);
            \Idno\Core\Idno::site()->config()->save();

            return true;
        }

        /**
         * Disable a plugin
         *
         * @param  string $plugin The plugin
         * @return boolean
         */
        public function disable($plugin)
        {
            $key = false;
            foreach ((array) (\Idno\Core\Idno::site()->config()->config['plugins'] ?? []) as $index => $stored) {
                if (is_scalar($stored) && (string) $stored === (string) $plugin) {
                    $key = $index;
                    break;
                }
            }
            if ($key !== false) {
                \Idno\Core\Idno::site()->events()->triggerEvent('plugin/unload/' . $plugin);
                unset(\Idno\Core\Idno::site()->config()->config['plugins'][$key]);

                \Idno\Core\Idno::site()->config()->config['plugins'] = array_unique(\Idno\Core\Idno::site()->config()->config['plugins']);
                \Idno\Core\Idno::site()->config()->save();

                return true;
            }
        }

        /**
         * Returns whether the selected plugin exists.
         *
         * @param  string $plugin
         * @return boolean
         */
        public function exists($plugin)
        {

            if (!preg_match('/\A[a-zA-Z][a-zA-Z0-9]*\z/', $plugin)) {
                return false;
            }
            if ((file_exists(\Idno\Core\Idno::site()->config()->path . '/IdnoPlugins/' . $plugin))
                || (!empty(\Idno\Core\Idno::site()->config()->external_plugin_path) && file_exists(\Idno\Core\Idno::site()->config()->external_plugin_path . '/IdnoPlugins/' . $plugin))
            ) {
                 return true;
            }
            foreach (\Idno\Kernel\InstalledPlugins::discover(\Idno\Core\Idno::site()->config()->path) as $installed) {
                if ($installed->name === $plugin) {
                    return true;
                }
            }

            return false;
        }
    }
}
