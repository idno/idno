<?php

namespace IdnoPlugins\Video {

    /**
     * Video: a post that shows a video from another service. The form and the delete are the site's own content pages, the settings page is a
     * controller in `Http/`, the rules are services in `Service/`.
     */
    class Main extends \Idno\Common\Plugin
    {
        /**
         * Adds the routes to write, edit and delete video posts, the administrator's video settings page, and its entry in the admin menu.
         */
        function registerPages()
        {
            $routes = \Idno\Core\Idno::site()->routes();
            $routes->addContentEditRoute('/video/edit/?', ContentType::class);
            $routes->addContentEditRoute('/video/edit/:id/?', ContentType::class);
            $routes->addContentDeleteRoute('/video/delete/:id/?', ContentType::class);

            // Administration (a controller's route): videos from PeerTube and Loops sites
            \Idno\Core\Idno::site()->template()->extendTemplate('admin/menu/items', 'video/admin/menu');
        }

        /**
         * Loads the plugin's translations from its `languages/` folder.
         */
        function registerTranslations()
        {
            \Idno\Core\Idno::site()->language()->register(
                new \Idno\Core\GetTextTranslation(
                    'video', dirname(__FILE__) . '/languages/'
                )
            );
        }

        /**
         * The icon next to the plugin in the admin sidebar (a Lucide icon name).
         *
         * @return string the icon's name
         */
        function getAdminIcon()
        {
            return 'video';
        }
    }

}
