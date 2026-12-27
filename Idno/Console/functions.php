<?php

/**
 * The global application() function that legacy console plugins call (see
 * Idno\Common\ConsolePlugin): it returns the console application, which
 * Idno\Console\Application stores in the global $console before it constructs them. The function is
 * declared only if nothing has declared it already, and returns the global by reference.
 */

namespace {

    if (!function_exists('application')) {
        /**
         * Gives a legacy console plugin the console application, by reference to the global `$console`.
         *
         * @return mixed the console application (null before Idno\Console\Application has set it)
         */
        function &application()
        {
            global $console;

            return $console;
        }
    }
}
