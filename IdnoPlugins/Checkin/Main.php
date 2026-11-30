<?php

namespace IdnoPlugins\Checkin {

    class Main extends \Idno\Common\Plugin
    {
        function registerPages()
        {
            $routes = \Idno\Core\Idno::site()->routes();
            $routes->addContentEditRoute('/checkin/edit/?', ContentType::class);
            $routes->addContentEditRoute('/checkin/edit/:id/?', ContentType::class);
            $routes->addContentDeleteRoute('/checkin/delete/:id/?', ContentType::class);

            \Idno\Core\Idno::site()->template()->extendTemplate('shell/head', 'checkin/head');
        }

        function registerTranslations()
        {

            \Idno\Core\Idno::site()->language()->register(
                new \Idno\Core\GetTextTranslation(
                    'checkin', dirname(__FILE__) . '/languages/'
                )
            );
        }

        function getAdminIcon()
        {
            return 'map-pin';
        }
    }

}

