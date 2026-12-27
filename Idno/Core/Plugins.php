<?php

    /**
     * Plugin management class
     *
     * @package    idno
     * @subpackage core
     */

namespace Idno\Core {

    use Idno\Common\Plugin;

    /**
     * The plugin manager: loads the plugins the site has switched on, and enables, disables and lists them.
     *
     * Loading builds each plugin's `Main` class once, so its pages, listeners and content types are registered. Which
     * plugins load comes from the site settings (`plugins`), the boot configuration (`alwaysplugins`,
     * `prerequisiteplugins`, `directloadplugins`) and the `antiplugins` list, which keeps a plugin out. The loaded plugin
     * is read as a property: `$plugins->Photo` is that plugin's `Main` object, or null when it is not loaded.
     */
    class Plugins extends \Idno\Common\Component
    {
        /** @var array The loaded plugins' `Main` objects, by plugin name */
        public $plugins = array();

        /**
         * Loads the plugins named in the configuration and keeps one instance of each in $plugins.
         *
         * Order: plugins in `directloadplugins`, then `prerequisiteplugins`, then the stored `plugins` list together
         * with `alwaysplugins`, leaving out any in `antiplugins`. A plugin the kernel found broken is skipped. When it has
         * finished it tells the site its plugins and triggers the `plugins/loaded` event.
         */
        public function init()
        {

            // A plugin the kernel left out because its code does not load or its services cannot be wired is out as a whole: its Main is
            // not built, so it registers no pages, listeners or reserved addresses (the plugins page says why).
            $broken = $this->brokenPlugins();

            // A bundled plugin that was renamed is meant by its earlier name too, in every list the server and the settings hold.
            $config = \Idno\Core\Idno::site()->config();
            foreach (['prerequisiteplugins', 'antiplugins', 'alwaysplugins'] as $list) {
                $config->$list = \Idno\Config\RenamedPlugins::current($config->$list);
            }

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
                \Idno\Core\Idno::site()->config()->plugins = \Idno\Config\RenamedPlugins::current(\Idno\Core\Idno::site()->config()->plugins);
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
         * @return array<string, string> The reason each left-out plugin was refused, by plugin name; empty when there is no list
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
         * Loads the code of a plugin that is on the plugin list from the IdnoPlugins directory of the boot-only
         * `external_plugin_path`, when the checkout has no such plugin. The folder is derived here, from the server's
         * configuration and the plugin's name, and is never read from the stored settings.
         *
         * @param string $plugin The plugin's name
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
         * Lets a loaded plugin be read as a property: `$plugins->Photo`.
         *
         * @param  string $name The plugin's name.
         * @return mixed The plugin's object, or null when it is not loaded.
         */
        public function __get($name)
        {
            if (!empty($this->plugins[$name])) {
                return $this->plugins[$name];
            }

            return null;
        }

        /**
         * Whether a plugin is loaded, for `isset($plugins->Photo)`.
         *
         * @param  string $name The plugin's name.
         * @return bool True when a plugin of that name is loaded
         */
        public function __isset($name)
        {
            if (!empty($this->plugins[$name])) {
                return true;
            }

            return false;
        }

        /**
         * The loaded plugins.
         *
         * @return array The plugins' `Main` objects, by plugin name.
         */
        public function getLoaded()
        {
            return $this->plugins;
        }

        /**
         * The object of a loaded plugin.
         *
         * @param  string $plugin Plugin name
         * @return bool|\Idno\Common\Plugin The plugin, or false when it is not loaded.
         */
        public function get($plugin)
        {
            if (!empty($this->plugins[$plugin])) {
                return $this->plugins[$plugin];
            }

            return false;
        }

        /**
         * Whether the plugin may be shown on the plugins page: false only when it is in the `hiddenplugins` setting.
         *
         * @param  string $plugin The plugin's name.
         * @return bool True when the plugin may be listed; false when it is hidden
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
         * Lists the installed plugins (not only the loaded ones): those in the checkout, in `external_plugin_path` and in
         * `directloadplugins`, as Idno\Kernel\InstalledPlugins finds them, apart from any that isAllowed() refuses.
         *
         * @return array Each plugin's description by name, sorted by name: from its `plugin.ini` and, under
         *               `Plugin description`, its `package.json`. A plugin with neither file is left out of the list.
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
         * Whether the plugin may be loaded: not in `antiplugins`, unless it is also in `prerequisiteplugins` or `alwaysplugins`.
         *
         * @param  string $plugin The plugin's name.
         * @return bool True when the plugin may be loaded; false when `antiplugins` bars it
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
         * The number of bytes of files stored by all loaded plugins together.
         *
         * @return int Zero when no plugin reports any.
         */
        public function getTotalFileUsage()
        {
            if ($usage = $this->getFileUsageByPlugin()) {
                return (int)array_sum($usage);
            }

            return 0;
        }

        /**
         * The bytes of files stored by each loaded plugin.
         *
         * @return array<string,int> The usage by plugin class name.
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
         * Switches a plugin on: triggers `plugin/load/<name>`, adds it to the stored `plugins` list and saves the site's settings.
         *
         * The plugin is loaded from the next request on, not in this one.
         *
         * @param  string $plugin The plugin's name.
         * @return boolean False when no such plugin is installed, otherwise true.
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
         * Switches a plugin off: triggers `plugin/unload/<name>`, takes it out of the stored `plugins` list and saves the site's settings.
         *
         * @param  string $plugin The plugin's name.
         * @return boolean|null True when it was switched off. Null (no value) when it was not in the stored list, in which
         *                      case nothing is saved and no event is triggered.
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
         * Whether a plugin of this name is installed, in the checkout, in `external_plugin_path` or among the installed
         * plugins the kernel discovers. A name that is not letters and digits starting with a letter is never a plugin.
         *
         * @param  string $plugin The plugin's name.
         * @return bool True when the plugin is installed; false when it is not or the name is not a plugin name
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
