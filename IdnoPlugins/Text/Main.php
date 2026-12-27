<?php

namespace IdnoPlugins\Text {

    /**
     * Adds long-form posts to a site: an article with a title, a subtitle and a body, which may reply to a page on another site.
     *
     * Posts are served under `/entry/`.
     */
    class Main extends \Idno\Common\Plugin
    {

        /**
         * Adds the routes to write, edit, delete and view posts.
         */
        function registerPages()
        {
            $routes = \Idno\Core\Idno::site()->routes();
            $routes->addContentEditRoute('/entry/edit/?', ContentType::class);
            $routes->addContentEditRoute('/entry/edit/:id/?', ContentType::class);
            $routes->addContentDeleteRoute('/entry/delete/:id/?', ContentType::class);
            $routes->addRoute('/entry/:id/.*', '\Idno\Pages\Entity\View');
        }

        /**
         * Loads the plugin's translations from its `languages/` folder.
         */
        function registerTranslations()
        {

            \Idno\Core\Idno::site()->language()->register(
                new \Idno\Core\GetTextTranslation(
                    'text', dirname(__FILE__) . '/languages/'
                )
            );
        }

        /**
         * The icon next to the plugin in the admin sidebar (a Lucide icon name).
         *
         * @return string The name of the icon
         */
        function getAdminIcon()
        {
            return 'newspaper';
        }

    }

}
