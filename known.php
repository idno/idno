#!/usr/bin/php -q
<?php
// Command line only: a request from a web server is answered 404 with an empty body before anything is loaded.
// A web server always sets REQUEST_METHOD; php-cgi run from a shell or cron (which some hosts call `php`) does not.
if (PHP_SAPI !== 'cli' && PHP_SAPI !== 'phpdbg' && isset($_SERVER['REQUEST_METHOD'])) {
    http_response_code(404);
    exit;
}

// Backwards compatibility wrapper - delegates to idno.php
require_once __DIR__ . '/idno.php';
