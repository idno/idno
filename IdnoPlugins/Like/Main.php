<?php

namespace IdnoPlugins\Like {

    class Main extends \Idno\Common\Plugin
    {
        function registerPages()
        {
            $routes = \Idno\Core\Idno::site()->routes();
            $routes->addContentEditRoute('/like/edit/?', ContentType::class);
            $routes->addRoute('/like/callback/?', '\IdnoPlugins\Like\Pages\Callback');
            $routes->addContentEditRoute('/like/edit/:id/?', ContentType::class);
            $routes->addContentDeleteRoute('/like/delete/:id/?', ContentType::class);
            $routes->addRoute('/bookmark/:id/.*', '\Idno\Pages\Entity\View');
        }

        function registerTranslations()
        {

            \Idno\Core\Idno::site()->language()->register(
                new \Idno\Core\GetTextTranslation(
                    'like', dirname(__FILE__) . '/languages/'
                )
            );
        }

        function getAdminIcon()
        {
            return 'bookmark';
        }
    }

}

