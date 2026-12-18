<?php

namespace IdnoPlugins\Styles {

    /**
     * Lets an administrator add their own CSS to every page of the site.
     *
     * The CSS is edited on an admin page and stored with the site's settings. It is served as one cached
     * stylesheet at `/styles/site`, and linked from the end of every page's `<head>` so that it comes after
     * the theme's own styles. Nothing is linked while there is no CSS.
     */
    class Main extends \Idno\Common\Plugin
    {
        /**
         * Reserves the admin and stylesheet addresses for this plugin's controllers, adds the plugin to the admin menu, and links the stylesheet from the page head when there is CSS.
         */
        function registerPages()
        {
            \Idno\Core\Idno::site()->routes()->reserveForController('/admin/styles/?');
            \Idno\Core\Idno::site()->routes()->reserveForController('/styles/site/?');

            \Idno\Core\Idno::site()->template()->extendTemplate('admin/menu/items', 'styles/admin/menu');
            //\Idno\Core\Idno::site()->template()->extendTemplate('settings/menu/items', 'styles/settings/menu');

            if (!empty(\Idno\Core\Idno::site()->config()->styles['css'])) {
                \Idno\Core\Idno::site()->template()->extendTemplate('shell/head/final', 'styles/shell/head');
            }
        }

        /**
         * Loads the plugin's translations from its `languages/` folder.
         */
        function registerTranslations()
        {

            \Idno\Core\Idno::site()->language()->register(
                new \Idno\Core\GetTextTranslation(
                    'styles', dirname(__FILE__) . '/languages/'
                )
            );
        }

        /**
         * The icon next to the plugin in the admin sidebar (a Lucide icon name).
         */
        function getAdminIcon()
        {
            return 'palette';
        }
    }

}

