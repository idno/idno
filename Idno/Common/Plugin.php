<?php

    /**
     * The base class of every plugin, bundled or third-party: a plugin's `Main` class extends it.
     *
     * Loading a plugin constructs its `Main` class, which runs the setup hooks of Component. On top of those, a
     * plugin gets its own `vendor/autoload.php` loaded (if it ships one), its template folder added to the template
     * search path, and any `ContentType` class in its namespace registered. A plugin describes itself in a
     * `plugin.ini` file next to its `Main.php`.
     *
     * @package    idno
     * @subpackage core
     */

namespace Idno\Common {

    /**
     * A plugin: the loader constructs the `Main` class that extends this, and the base class wires up its content types and templates.
     */
    class Plugin extends Component
    {
        private $manifest;

        /**
         * Registers the plugin's content types and adds the plugin's folder to the template search path, so its `templates/` are found.
         * A subclass that overrides this should call the parent first.
         *
         * @return null Nothing useful: the parent's start-up hook returns nothing
         */
        function init()
        {
            $result = parent::init();
            $this->registerContentTypes();
            \Idno\Core\Bonita\Main::additionalPath(dirname($this->getFilename()));

            return $result;
        }

        /**
         * Loads the plugin's own `vendor/autoload.php`, when the plugin folder has one.
         */
        function registerLibraries()
        {

            $plugin = new \ReflectionClass(get_called_class());

            $file = $plugin->getFileName();

            if (file_exists(dirname($file) . '/vendor/autoload.php')) {
                include_once dirname($file) . '/vendor/autoload.php';
            }
        }

        /**
         * Registers the plugin's content type, when the plugin's namespace has a class called `ContentType` that extends
         * Idno\Common\ContentType (for example `IdnoPlugins\Photo\ContentType`). Nothing happens when it has none.
         */
        function registerContentTypes()
        {
            $namespace = $this->getNamespace();
            if (class_exists($namespace . '\\ContentType')) {
                if (is_subclass_of($namespace . '\\ContentType', 'Idno\\Common\\ContentType')) {
                    \Idno\Common\ContentType::register($namespace . '\\ContentType');
                }
            }
        }

        /**
         * Returns the bytes of stored files this plugin accounts for. A plugin that stores files overrides this;
         * the default is 0.
         *
         * @param  string|bool $user A member's record id to count only that member's files, or false for everyone
         *
         * @return int The number of bytes of files the plugin stores; 0 for a plugin that stores none
         */
        function getFileUsage($user = false)
        {
            return 0;
        }

        /**
         * Reads and returns the plugin's `plugin.ini` (the `plugin.ini` file next to the plugin's `Main.php`) as an array. The result is
         * kept after the first read.
         *
         * @return array|false The settings in the file, or false when it cannot be parsed
         */
        public function getManifest()
        {
            if (!empty($this->manifest)) {
                return $this->manifest;
            }

            $reflection = new \ReflectionClass(get_called_class());

            $definitionPath = $reflection->getFileName();

            $this->manifest = parse_ini_file(dirname($definitionPath) . '/plugin.ini');

            return $this->manifest;
        }

        /**
         * Returns the plugin's version, the `version` entry of its `plugin.ini`.
         *
         * @return string The version text from `plugin.ini`
         * @throws \Idno\Exceptions\ConfigurationException When `plugin.ini` has no version
         */
        public function getVersion()
        {
            $manifest = $this->getManifest();

            if (empty($manifest['version'])) {
                throw new \Idno\Exceptions\ConfigurationException(\Idno\Core\Idno::site()->language()->_('Plugin %s doesn\'t have a version', [get_class($this)]));
            }

            return $manifest['version'];
        }

        /**
         * Returns a Lucide icon name for the admin navigation sidebar.
         * Override in plugin subclasses to provide a custom icon.
         *
         * @return string The Lucide icon name; `box` unless a subclass overrides it
         */
        function getAdminIcon()
        {
            return 'box';
        }
    }

}

