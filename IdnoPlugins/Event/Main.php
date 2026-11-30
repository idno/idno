<?php

namespace IdnoPlugins\Event {

    class Main extends \Idno\Common\Plugin
    {
        function registerPages()
        {

            // Events
            $routes = \Idno\Core\Idno::site()->routes();
            $routes->addContentEditRoute('/event/edit/?', ContentType::class);
            $routes->addContentEditRoute('/event/edit/:id/?', ContentType::class);
            $routes->addContentDeleteRoute('/event/delete/:id/?', ContentType::class);
            $routes->addRoute('/event/:id/.*', '\Idno\Pages\Entity\View');

            // RSVPs
            $routes->addContentEditRoute('/rsvp/edit/?', RSVPContentType::class);
            $routes->addContentEditRoute('/rsvp/edit/:id/?', RSVPContentType::class);
            $routes->addContentDeleteRoute('/rsvp/delete/:id/?', RSVPContentType::class);
            $routes->addRoute('/rsvp/:id/.*', '\Idno\Pages\Entity\View');

        }

        function registerContentTypes()
        {

            \Idno\Common\ContentType::register('\IdnoPlugins\Event\ContentType');
            \Idno\Common\ContentType::register('\IdnoPlugins\Event\RSVPContentType');

        }

        function registerTranslations()
        {

            \Idno\Core\Idno::site()->language()->register(
                new \Idno\Core\GetTextTranslation(
                    'event', dirname(__FILE__) . '/languages/'
                )
            );
        }

        function getAdminIcon()
        {
            return 'calendar';
        }
    }

}

