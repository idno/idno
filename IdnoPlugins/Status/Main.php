<?php

namespace IdnoPlugins\Status {

    /**
     * Adds status updates to a site: short posts, like a tweet or a note, that may reply to a page on another site.
     *
     * A reply is a status update with an address it replies to. Replies saved by older versions of Idno
     * are kept as their own class (`Reply`) and keep their addresses, but they are written and edited
     * through the status update form.
     */
    class Main extends \Idno\Common\Plugin
    {

        /**
         * Adds the routes to write, edit and delete status updates, and the older `/reply/` addresses that now serve the same form.
         */
        function registerPages()
        {
            // The site's own form and delete serve a status update (a stored reply too, at the addresses it always had)
            $routes = \Idno\Core\Idno::site()->routes();
            $routes->addContentEditRoute('/status/edit/?', ContentType::class);
            $routes->addContentEditRoute('/status/edit/:id/?', ContentType::class);
            $routes->addContentEditRoute('/reply/edit/?', ContentType::class);
            $routes->addContentEditRoute('/reply/edit/:id/?', ContentType::class);
            $routes->addContentDeleteRoute('/status/delete/:id/?', ContentType::class);
            $routes->addContentDeleteRoute('/reply/delete/:id/?', ContentType::class);
        }

        /**
         * Loads the plugin's translations from its `languages/` folder.
         */
        function registerTranslations()
        {

            \Idno\Core\Idno::site()->language()->register(
                new \Idno\Core\GetTextTranslation(
                    'status', dirname(__FILE__) . '/languages/'
                )
            );
        }

        /**
         * The icon next to the plugin in the admin sidebar (a Lucide icon name).
         *
         * @return string The icon's name.
         */
        function getAdminIcon()
        {
            return 'message-square';
        }

    }

}
