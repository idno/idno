<?php

namespace IdnoPlugins\Checkin {

    /**
     * Adds check-ins to a site: a post that says where you are, with a position, a place name, or both.
     *
     * A check-in can keep its exact location from visitors for 24 hours (see `Checkin::isLocationProtected()`).
     * This plugin is a small example of a content type: it registers the form and delete routes, and the
     * `ContentType` and `Checkin` classes in the same folder do the rest.
     */
    class Main extends \Idno\Common\Plugin
    {
        /**
         * Adds the routes for writing, editing and deleting a check-in.
         */
        function registerPages()
        {
            $routes = \Idno\Core\Idno::site()->routes();
            $routes->addContentEditRoute('/checkin/edit/?', ContentType::class);
            $routes->addContentEditRoute('/checkin/edit/:id/?', ContentType::class);
            $routes->addContentDeleteRoute('/checkin/delete/:id/?', ContentType::class);
        }

        /**
         * Loads the plugin's translations from its `languages/` folder.
         */
        function registerTranslations()
        {

            \Idno\Core\Idno::site()->language()->register(
                new \Idno\Core\GetTextTranslation(
                    'checkin', dirname(__FILE__) . '/languages/'
                )
            );
        }

        /**
         * The icon next to the plugin in the admin sidebar (a Lucide icon name).
         *
         * @return string The icon's name
         */
        function getAdminIcon()
        {
            return 'map-pin';
        }
    }

}

