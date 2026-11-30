<?php

namespace IdnoPlugins\Text {

    class Main extends \Idno\Common\Plugin
    {

        function registerPages()
        {
            $routes = \Idno\Core\Idno::site()->routes();
            $routes->addContentEditRoute('/entry/edit/?', ContentType::class);
            $routes->addContentEditRoute('/entry/edit/:id/?', ContentType::class);
            $routes->addContentDeleteRoute('/entry/delete/:id/?', ContentType::class);
            $routes->addRoute('/entry/:id/.*', '\Idno\Pages\Entity\View');
        }

        function registerTranslations()
        {

            \Idno\Core\Idno::site()->language()->register(
                new \Idno\Core\GetTextTranslation(
                    'text', dirname(__FILE__) . '/languages/'
                )
            );
        }

        function getAdminIcon()
        {
            return 'newspaper';
        }

    }

}
