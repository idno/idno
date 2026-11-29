#!/usr/bin/php -q
<?php
// Command line only: under a web server, answer 404 with an empty body before loading anything.
// (a `php` that is php-cgi, run from a shell or cron, is the command line: it sets neither request variable)
if (PHP_SAPI !== 'cli' && PHP_SAPI !== 'phpdbg'
    && (PHP_SAPI !== 'cgi-fcgi' || isset($_SERVER['REQUEST_METHOD']) || isset($_SERVER['GATEWAY_INTERFACE'])
        || getenv('REQUEST_METHOD') !== false || getenv('GATEWAY_INTERFACE') !== false)) {
    http_response_code(404);
    exit;
}
// Alias for bin/console, kept for backwards compatibility.
require_once __DIR__ . '/bin/console';
