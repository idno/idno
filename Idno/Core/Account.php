<?php

    /**
     * Account management class
     *
     * @package    idno
     * @subpackage core
     */

namespace Idno\Core {

    /**
     * The signed-in member's own account pages under `/account/` (settings, tools, following, registration, password reset and the per-user export,
     * served by controllers): gives these addresses the settings page shell.
     */
    class Account extends \Idno\Common\Component
    {

        /**
         * Adds the settings shell override. Runs when the component is built.
         */
        function init()
        {

            // Override the page shell
            Idno::site()->template()->addUrlShellOverride('account', 'settings-shell');

        }

    }

}
