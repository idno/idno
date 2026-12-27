<?php

    /**
     * The base class of a theme's `Main` class (the one in a `Themes/<Name>/` folder).
     *
     * A theme is a Component: it can register event hooks and translations like a plugin can. Unlike a plugin, it
     * registers no content types.
     *
     * @package    idno
     * @subpackage core
     */

namespace Idno\Common {

    /**
     * A theme's `Main` class: a Component that registers no content types.
     */
    class Theme extends Component
    {

        /**
         * Runs the Component setup. There is nothing theme-specific to add.
         *
         * @return null Nothing: it passes on what Component::init() returns, which is nothing
         */
        function init()
        {
            $result = parent::init();

            return $result;
        }

        /**
         * Loads the theme's own `vendor/autoload.php`, when the theme folder has one.
         */
        function registerLibraries()
        {

            $plugin = new \ReflectionClass(get_called_class());

            $file = $plugin->getFileName();

            if (file_exists(dirname($file) . '/vendor/autoload.php')) {
                include_once dirname($file) . '/vendor/autoload.php';
            }
        }
    }

}

