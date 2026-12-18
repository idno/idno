<?php

    /**
     * Account management class
     *
     * @package    idno
     * @subpackage core
     */

namespace Idno\Core {

    /**
     * Registers the routes of the signed-in member's own account pages under `/account/`: settings, tools,
     * following, registration, password reset and the per-user export.
     *
     * The registration and password routes are open to visitors who are not signed in (the pages themselves
     * decide who gets in). Everything else under `/account/` needs a member. It also gives these addresses the
     * settings page shell.
     */
    class Account extends \Idno\Common\Component
    {

        /**
         * Adds the account routes and the settings shell override. Runs when the component is built.
         */
        function init()
        {

            // Account management
            Idno::site()->routes()->addRoute('/account/settings/?', \Idno\Legacy\ControllerRoute::class);
            Idno::site()->routes()->addRoute('/account/settings/tools/?', \Idno\Legacy\ControllerRoute::class);
            Idno::site()->routes()->addRoute('/account/settings/following/?', \Idno\Legacy\ControllerRoute::class);
            Idno::site()->routes()->addRoute('/account/settings/following/bookmarklet/?', \Idno\Legacy\ControllerRoute::class);

            // Basic registration; this is now always present, but the page will reject the user if registration
            // is closed and a valid invitation code hasn't been provided
            Idno::site()->routes()->addRoute('/account/register/?', \Idno\Legacy\ControllerRoute::class, true);

            // Password requests
            Idno::site()->routes()->addRoute('/account/password/?', \Idno\Legacy\ControllerRoute::class, true);
            Idno::site()->routes()->addRoute('/account/password/reset/?', \Idno\Legacy\ControllerRoute::class, true);

            // Per-user export
            Idno::site()->routes()->addRoute('/account/export/?', \Idno\Legacy\ControllerRoute::class);
            Idno::site()->routes()->addRoute('/account/export/rss/?', \Idno\Legacy\ControllerRoute::class);
            Idno::site()->routes()->addRoute('/account/export/wxr/?', \Idno\Legacy\ControllerRoute::class);

            // Override the page shell
            Idno::site()->template()->addUrlShellOverride('account', 'settings-shell');

        }

    }

}
