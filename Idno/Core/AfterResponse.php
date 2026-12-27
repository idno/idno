<?php

namespace Idno\Core {

    /**
     * Runs work after the visitor has their answer, in the same process, when the site's queue is not
     * asynchronous (with an asynchronous queue the work is queued for the worker instead).
     *
     * Use `later()` from anywhere in a page. Use `run()` from a page that is about to redirect.
     */
    class AfterResponse
    {

        /**
         * Runs $work after the answer the page is about to give, wherever the page ends (a legacy page forwards and exits, a controller page returns a Response):
         * for a controller page when the kernel terminates, or, when the request never reaches that (a deprecated shell writes its answer and exits), in a shutdown function; for a legacy page in a shutdown function, which closes the connection first (the output the page made is sent with
         * its length, so the client lets go) and lifts the time limit. The work runs once, whichever of the two runs it. Unlike run() it does not answer or end the request itself, so code deep in a page can ask for it.
         * From the command line there is no answer to wait for and $work runs at once.
         *
         * @param callable $work What to run after the answer; it takes no arguments
         */
        static function later(callable $work): void
        {
            if (defined('IDNO_CONSOLE') || in_array(PHP_SAPI, ['cli', 'phpdbg'], true)) {
                $work();

                return;
            }
            $done = false;
            $once = static function () use ($work, &$done): bool {
                if ($done) {
                    return false;
                }
                $done = true;
                $work();

                return true;
            };
            $page = \Idno\Core\Idno::site()->currentPage();
            if ($page instanceof \Idno\Legacy\ControllerPage) {
                // Run when the kernel terminates, which a request served through a deprecated shell never reaches (the shell writes its answer and exits): the shutdown
                // function below is for that, and whichever runs first runs the work, once
                $page->context()->afterResponse(\Closure::fromCallable($once));
            }
            register_shutdown_function(static function () use ($once, &$done): void {
                if ($done) {
                    return;
                }
                ignore_user_abort(true);
                if (!headers_sent() && ($length = ob_get_length()) !== false) {
                    header('Connection: close');
                    header('Content-Length: ' . (string) $length);
                }
                while (ob_get_level() > 0) {
                    @ob_end_flush();
                }
                @flush();
                if (function_exists('fastcgi_finish_request')) {
                    fastcgi_finish_request();
                }
                set_time_limit(0);
                try {
                    $once();
                } catch (\Throwable $e) {
                    try {
                        \Idno\Core\Idno::container()->get(\Idno\Http\Page\PageLifecycle::class)->reportException($e);
                    } catch (\Throwable) {
                        \Idno\Core\Idno::site()->logging()->error('Work after the response failed: ' . get_class($e));
                    }
                }
            });
        }

        /**
         * Answers the page's request with a redirect to $location at once, closes the connection, runs $work
         * with no time limit, and ends the process (so the page's own forwarding does not run again).
         *
         * @param \Idno\Common\Page $page     The page whose request is answered
         * @param string            $location The address to redirect to
         * @param callable          $work     What to run once the redirect has been sent; it takes no arguments
         */
        static function run(\Idno\Common\Page $page, string $location, callable $work): never
        {
            if ($page instanceof \Idno\Legacy\ControllerPage) {
                // A controller answers once, with a Response: the work runs when the kernel terminates, after it has been sent.
                $page->context()->afterResponse(\Closure::fromCallable($work));
                $page->forward($location);
                // (a page that cannot forward, an XHR POST, is ended by the forward with an empty answer: the work still runs behind it)
                throw new \Idno\Http\Page\PageRedirect($location, '', 200);
            }
            \Idno\Core\Idno::site()->session()->finishEarly();
            $page->forward($location, false);

            ignore_user_abort(true);    // This is dangerous, but the work must continue

            $length = ob_get_length();
            header('Connection: close');
            header('Content-length: ' . (string)($length === false ? 0 : $length));

            @ob_end_flush();            // Return output to the browser
            @ob_end_clean();
            @flush();
            if (function_exists('fastcgi_finish_request')) {
                fastcgi_finish_request();
            }

            set_time_limit(0);          // Eliminate the time limit: this could take a while

            try {
                $work();
            } catch (\Throwable $e) {
                // The work reports its own failures (by mail); this is what is left
                \Idno\Core\Idno::site()->logging()->error('Work after the response failed: ' . get_class($e));
            }

            exit;
        }

    }

}
