<?php

namespace Idno\Core\Deprecated {

    /**
     * Old methods of the `Idno` class that now only pass the call on to the service that replaced them (the routes
     * and the events), after logging a deprecation notice at debug level. The comment of each says what to call
     * instead. Code written today does not use any of them.
     */
    trait Idno
    {

        /**
         * Registers a page handler for a given pattern, using Toro
         * page handling syntax
         *
         * @deprecated
         * @param      string $pattern The pattern to match
         * @param      string $handler The name of the Page class that will serve this route
         * @param      bool   $public  If set to true, this page is always public, even on non-public sites
         * @return     null Nothing: the routes service gives nothing back
         */
        function addPageHandler($pattern, $handler, $public = false)
        {
            \Idno\Core\Idno::site()->logging()->debug("DEPRECATION WARNING: Use \Idno\Core\Idno::site()->routes()->addRoute()", @debug_backtrace(false, 3));

            return \Idno\Core\Idno::site()->routes()->addRoute($pattern, $handler, $public);
        }

        /**
         * Registers a page handler for a given pattern, using Toro
         * page handling syntax - and ensures it will be handled first
         *
         * @deprecated
         * @param      string $pattern The pattern to match
         * @param      string $handler The name of the Page class that will serve this route
         * @param      bool   $public  If set to true, this page is always public, even on non-public sites
         * @return     null Nothing: the routes service gives nothing back
         */
        function hijackPageHandler($pattern, $handler, $public = false)
        {
            \Idno\Core\Idno::site()->logging()->debug("DEPRECATION WARNING: Use \Idno\Core\Idno::site()->routes()->hijackRoute()", @debug_backtrace(false, 3));

            return \Idno\Core\Idno::site()->routes()->hijackRoute($pattern, $handler, $public);
        }

        /**
         * Mark a page handler class as offering public content even on walled garden sites
         *
         * @deprecated
         * @param      string $class The name of the page class, or of the site page, to leave open
         * @return     null Nothing: the routes service gives nothing back
         */
        function addPublicPageHandler($class)
        {
            \Idno\Core\Idno::site()->logging()->debug("DEPRECATION WARNING: Use \Idno\Core\Idno::site()->routes()->addPublicRoute()", @debug_backtrace(false, 3));

            return \Idno\Core\Idno::site()->routes()->addPublicRoute($class);
        }

        /**
         * Retrieve an array of walled garden page handlers
         *
         * @deprecated
         * @return     array The names that were marked public
         */
        function getPublicPageHandlers()
        {
            \Idno\Core\Idno::site()->logging()->debug("DEPRECATION WARNING: Use \Idno\Core\Idno::site()->routes()->getPublicRoute()", @debug_backtrace(false, 3));

            return \Idno\Core\Idno::site()->routes()->getPublicRoute();
        }

        /**
         * Does the specified page handler class represent a public page, even on walled gardens?
         *
         * @deprecated
         * @param      string|object $class A page class name, or the page itself
         * @return     bool True when the page stays open on a private site
         */
        function isPageHandlerPublic($class)
        {
            \Idno\Core\Idno::site()->logging()->debug("DEPRECATION WARNING: Use \Idno\Core\Idno::site()->routes()->isRoutePublic()", @debug_backtrace(false, 3));

            return \Idno\Core\Idno::site()->routes()->isRoutePublic($class);
        }

        /**
         * Retrieves an instantiated version of the page handler class responsible for
         * a particular page (if any). May also be a whole URL.
         *
         * @deprecated
         * @param      string $path_info The path, including the initial /, or the URL
         * @return     bool|\Idno\Common\Page The page for that address, or false when none matches
         */
        function getPageHandler($path_info)
        {
            \Idno\Core\Idno::site()->logging()->debug("DEPRECATION WARNING: Use \Idno\Core\Idno::site()->routes()->getRoute()", @debug_backtrace(false, 3));

            return \Idno\Core\Idno::site()->routes()->getRoute($path_info);
        }


        /**
         * Shortcut to trigger an event: supply the event name and
         * (optionally) an array of data, and get a variable back.
         *
         * @param      string $eventName The name of the event to trigger
         * @param      array  $data      Data to pass to the event
         * @param      mixed  $default   Default response (if not forwarding)
         * @deprecated
         * @return     mixed What the listeners answer, or $default when none does
         */

        function triggerEvent($eventName, $data = array(), $default = true)
        {
            \Idno\Core\Idno::site()->logging()->debug("DEPRECATION WARNING: Use \Idno\Core\Idno::site()->events()->triggerEvent()", @debug_backtrace(false, 3));

            return \Idno\Core\Idno::site()->events()->triggerEvent($eventName, $data, $default);
        }

        /**
         * Tells the system that callable $listener wants to be notified when
         * event $event is triggered. $priority is an optional integer
         * that specifies order priority; the higher the number, the earlier
         * in the chain $listener will be notified.
         *
         * @param      string   $event    The name of the event to listen for
         * @param      callable $listener What to call when the event is triggered
         * @param      int      $priority Where the listener stands in the chain: the higher, the earlier
         * @deprecated
         * @return     null Nothing: the events service gives nothing back
         */
        function addEventHook($event, $listener, $priority = 0)
        {
            \Idno\Core\Idno::site()->logging()->debug("DEPRECATION WARNING: Use \Idno\Core\Idno::site()->events()->addListener()", @debug_backtrace(false, 3));

            return \Idno\Core\Idno::site()->events()->addListener($event, $listener, $priority);
        }
    }
}
