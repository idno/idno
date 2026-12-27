<?php

namespace IdnoPlugins\Event {

    /**
     * Adds events and RSVPs to a site.
     *
     * An event says what is happening, where, and when. An RSVP is a reply to an event, yours or one on
     * another site, that says whether you are going. Both are marked up as microformats (`h-event`,
     * `h-entry` with `p-rsvp`) so other sites can read them.
     */
    class Main extends \Idno\Common\Plugin
    {
        /**
         * Adds the routes to write, edit, delete and view events and RSVPs.
         */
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

        /**
         * Registers the two content types, event and RSVP, so they show in the new post picker.
         */
        function registerContentTypes()
        {

            \Idno\Common\ContentType::register('\IdnoPlugins\Event\ContentType');
            \Idno\Common\ContentType::register('\IdnoPlugins\Event\RSVPContentType');

        }

        /**
         * Loads the plugin's translations from its `languages/` folder.
         */
        function registerTranslations()
        {

            \Idno\Core\Idno::site()->language()->register(
                new \Idno\Core\GetTextTranslation(
                    'event', dirname(__FILE__) . '/languages/'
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
            return 'calendar';
        }
    }

}

