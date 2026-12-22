<?php
// PHP's built-in web server only: anywhere else, answer 404 with an empty body before loading anything.
if (PHP_SAPI !== 'cli-server') {
    http_response_code(404);
    exit;
}

/**
 * Router script for PHP's built-in web server (`php -S`), used by the local test rig.
 *
 * Existing non-PHP files under the repository root are served as static files;
 * everything else goes through the front controller.
 */

$root = dirname(__DIR__, 2);
// The path as a web server matches its rules: decoded once, repeated slashes made one, `.` segments removed and `..` segments resolved (`//Uploads/x`,
// `/./Uploads/x` and `/y/../Uploads/x` are `/Uploads/x`). Read from the request URI itself: parse_url() takes `//Uploads/...` for a host.
$uri = (string) ($_SERVER['REQUEST_URI'] ?? '/');
$path = rawurldecode(explode('?', $uri, 2)[0]);
do {
    $before = $path;
    $path = (string) preg_replace(['#/+#', '#/\.(?=/|$)#'], ['/', ''], $path);
} while ($path !== $before);
// `..` segments are resolved the way a web server does, BEFORE any rule is matched (`/x/../configuration/install-code` is
// `/configuration/install-code`); one that would climb above the root stays at `/`.
$segments = [];
foreach (explode('/', $path) as $segment) {
    if ($segment === '..') {
        array_pop($segments);
    } elseif ($segment !== '') {
        $segments[] = $segment;
    }
}
$path = '/' . implode('/', $segments);
// A NUL byte in a path (`%00`) is never a file: realpath() would throw. Real web servers refuse such a request
// before PHP runs; the built-in server hands it on, so the rig answers it as there being nothing there.
if (str_contains($path, "\0")) {
    http_response_code(404);
    return true;
}
$file = realpath($root . $path);

// Mirror the deny rules in .htaccess and warmup/webserver-configs: never serve these
// directories (the site's configuration and the uploaded files among them), the command-line scripts or a database file (case-insensitive, as on a case-insensitive filesystem).
if (preg_match('#^/((var|config|bin|tests|docs|data|frontend|configuration|uploads|warmup/cli)(/|$)|(idno|known)\.php(/|$)|vendor/.*\.php$)#i', $path)
    || preg_match('#\.(sqlite|sqlite-wal|sqlite-shm|upgrade\.lock|ini|yml|bak|dist|known)$#i', $path)
    || preg_match('#/(composer\.(json|lock)|package\.json|Gruntfile\.js)$#i', $path)) {
    http_response_code(403);
    return true;
}

// The installer's check that URL rewriting works asks for js/canary.js, which the web server's rewrite rules answer
// with the look's script (warmup/webserver-configs, .htaccess, docker/caddy/Caddyfile): it is a real, served file.
if ($path === '/js/canary.js' && is_file($root . '/js/idno-2026.min.js')) {
    header('Content-Type: application/javascript');
    readfile($root . '/js/idno-2026.min.js');
    return true;
}

if ($file !== false
    && is_file($file)
    && str_starts_with($file, $root . DIRECTORY_SEPARATOR)
    && strtolower(pathinfo($file, PATHINFO_EXTENSION)) !== 'php'
) {
    return false;
}

chdir($root);
// The built-in server does not copy the environment into $_SERVER (as Apache's SetEnv or
// nginx's fastcgi_param would), so pass on the kernel settings up.sh starts it with.
foreach (['APP_ENV', 'APP_DEBUG'] as $name) {
    if (!isset($_SERVER[$name]) && getenv($name) !== false) {
        $_SERVER[$name] = getenv($name);
    }
}
// Idno derives its subdirectory from PHP_SELF, which the built-in server sets to the request path. (A test that needs a site in a
// subdirectory names it in IDNO_TEST_SUBDIRECTORY: its front controller is then `/<name>/index.php`.)
$subdirectory = getenv('IDNO_TEST_SUBDIRECTORY');
$prefix = is_string($subdirectory) && preg_match('/^[a-z0-9-]+$/', $subdirectory) === 1 ? '/' . $subdirectory : '';
$_SERVER['PHP_SELF'] = $prefix . '/index.php';
$_SERVER['SCRIPT_NAME'] = $prefix . '/index.php';
$_SERVER['SCRIPT_FILENAME'] = $root . '/index.php';
require $root . '/index.php';
