<?php

declare(strict_types=1);

// Command line only: under a web server, answer 404 with an empty body before loading anything.
if (PHP_SAPI !== 'cli' && PHP_SAPI !== 'phpdbg') {
    http_response_code(404);
    exit;
}

/**
 * Subprocess helper for WebmentionTargetsTest: boots the site as a web request does, in a clean process, with the site configured as a test asks (in a
 * subdirectory or not), resolves each target and prints the answers as JSON.
 *
 * Usage: php webmention_targets.php <subdirectory|plain> <site url> <JSON list of targets>
 */

$root = dirname(__DIR__, 2);
[$script, $mode, $url, $targets] = $argv + [null, 'plain', '', '[]'];

$environment = ['APP_ENV' => 'test', 'APP_DEBUG' => '1', 'IDNO_URL' => $url, 'IDNO_TEST_HTTP_ALLOW' => ''];
foreach ($environment as $name => $value) {
    putenv($name . '=' . $value);
    $_SERVER[$name] = $value;
}
// what a web server gives the front controller: a site in a subdirectory is served by `/<name>/index.php`
$_SERVER['PHP_SELF'] = $mode === 'subdirectory' ? '/blog/index.php' : '/index.php';
$_SERVER['SCRIPT_NAME'] = $_SERVER['PHP_SELF'];

require $root . '/Idno/start.php';

$site = \Idno\Core\Idno::site();
$resolver = \Idno\Core\Idno::container()->get(\Idno\Http\Webmention\WebmentionTargets::class);
$answers = [];
foreach (json_decode($targets, true, 512, JSON_THROW_ON_ERROR) as $target) {
    $found = $resolver->resolve($target);
    $answers[$target] = $found === null ? null : ['page' => $found->page, 'route' => $found->route, 'arguments' => $found->arguments];
}

echo "\n#RESULT#" . json_encode($answers, JSON_UNESCAPED_SLASHES);
