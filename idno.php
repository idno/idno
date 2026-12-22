#!/usr/bin/php -q
<?php
// Command line only: under a web server, answer 404 with an empty body before loading anything.
// (a `php` that is php-cgi, run from a shell or cron, is the command line: it sets none of the variables a web server does)
if (PHP_SAPI !== 'cli' && PHP_SAPI !== 'phpdbg'
    && (PHP_SAPI !== 'cgi-fcgi' || (static function (): bool {
        // any sign of a web server (a FastCGI server need not send every variable: FCGI_ROLE is PHP's own)
        foreach (['REQUEST_METHOD', 'GATEWAY_INTERFACE', 'FCGI_ROLE', 'HTTP_HOST', 'SERVER_SOFTWARE', 'SERVER_NAME', 'REQUEST_URI', 'REMOTE_ADDR', 'SERVER_PROTOCOL', 'QUERY_STRING'] as $name) {
            foreach ([$_SERVER[$name] ?? false, getenv($name)] as $value) {
                if ($value !== false && ($name !== 'QUERY_STRING' || $value !== '')) {
                    return true;
                }
            }
        }

        return false;
    })())) {
    http_response_code(404);
    exit;
}
// The command line entry point has lived in bin/console since the move to the Symfony kernel. This file keeps scripts and cron jobs
// that call idno.php working by running it.
require_once __DIR__ . '/bin/console';
