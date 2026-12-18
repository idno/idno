<?php

namespace IdnoPlugins\Like {

    /**
     * Adds bookmarks to a site: a post that saves a link to a page, with a title and a note of your own.
     *
     * The same post type also carries likes and reposts (a link marked as `like-of` or `repost-of`), which
     * is how Micropub clients and other tools send them. Posts are served under `/bookmark/`.
     */
    class Main extends \Idno\Common\Plugin
    {
        /**
         * Adds the routes to write, edit, delete and view bookmarks, and the address the bookmark form calls to fetch a page's title.
         */
        function registerPages()
        {
            $routes = \Idno\Core\Idno::site()->routes();
            $routes->addContentEditRoute('/like/edit/?', ContentType::class);
            $routes->reserveForController('/like/callback/?');
            $routes->addContentEditRoute('/like/edit/:id/?', ContentType::class);
            $routes->addContentDeleteRoute('/like/delete/:id/?', ContentType::class);
            $routes->addRoute('/bookmark/:id/.*', '\Idno\Pages\Entity\View');
        }

        /**
         * Loads the plugin's translations from its `languages/` folder.
         */
        function registerTranslations()
        {

            \Idno\Core\Idno::site()->language()->register(
                new \Idno\Core\GetTextTranslation(
                    'like', dirname(__FILE__) . '/languages/'
                )
            );
        }

        /**
         * The icon next to the plugin in the admin sidebar (a Lucide icon name).
         */
        function getAdminIcon()
        {
            return 'bookmark';
        }
    }

}

