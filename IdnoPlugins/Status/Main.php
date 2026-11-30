<?php

namespace IdnoPlugins\Status {

    class Main extends \Idno\Common\Plugin
    {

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

        function registerTranslations()
        {

            \Idno\Core\Idno::site()->language()->register(
                new \Idno\Core\GetTextTranslation(
                    'status', dirname(__FILE__) . '/languages/'
                )
            );
        }

        function getAdminIcon()
        {
            return 'message-square';
        }

    }

}
