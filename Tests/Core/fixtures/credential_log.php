<?php

/**
 * Subprocess helper for Tests\Core\CredentialLogTest: makes one request that carries credentials
 * (a bad API signature, or a Micropub post with an access token) in this process, with the log at
 * its most talkative, so that the test can read what was written to the log.
 *
 *     php credential_log.php signed <handle> <signature>
 *     php credential_log.php micropub <access token>
 */

if (PHP_SAPI !== 'cli' && PHP_SAPI !== 'phpdbg') {
    http_response_code(404);
    exit;
}

$mode = $argv[1] ?? '';
$_SERVER['REQUEST_METHOD'] = $mode === 'micropub' ? 'POST' : 'GET';
$_SERVER['REQUEST_URI'] = $mode === 'micropub' ? '/micropub/endpoint' : '/content/all/?q=1';

if ($mode === 'signed') {
    $_SERVER['HTTP_X_IDNO_USERNAME'] = $argv[2];
    $_SERVER['HTTP_X_IDNO_SIGNATURE'] = $argv[3];
} else {
    $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $argv[2];
    $_SERVER['CONTENT_TYPE'] = 'application/x-www-form-urlencoded';
    $_POST = $_REQUEST = ['access_token' => $argv[2], 'h' => 'entry', 'content' => 'Hello'];
}

ob_start();
include dirname(__DIR__, 2) . '/_bootstrap.php';
\Idno\Core\Idno::site()->logging()->setLogLevel(\Idno\Core\Logging::LEVEL_DEBUG);

if ($mode === 'signed') {
    \Idno\Core\Idno::site()->session()->tryAuthUser();
} else {
    $page = new \IdnoPlugins\IndiePub\Pages\MicroPub\Endpoint();
    $page->post(); // Refuses (the token is none the site issued) and ends the process
}
ob_end_clean();
