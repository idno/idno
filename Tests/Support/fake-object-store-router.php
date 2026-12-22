<?php

declare(strict_types=1);

// Command line server only (php -S): anywhere else, answer 404 with an empty body before doing anything.
if (PHP_SAPI !== 'cli-server') {
    http_response_code(404);
    exit;
}

/**
 * A router for `php -S` that answers the requests of an S3 client for one bucket, path style (`/<bucket>/<key>`: PUT, GET, HEAD and DELETE of an object), and
 * keeps the objects as files in the directory FAKE_S3_DIR names. Every request is written to `requests.log` there, as `METHOD key`. For the tests of
 * what a command line or a page does with a store it can reach, in a process that is not the test's own.
 */
$directory = (string) getenv('FAKE_S3_DIR');
$path      = rawurldecode((string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH));
$key       = (string) preg_replace('#\A/[^/]*/?#', '', $path);
$file      = $directory . '/object-' . sha1($key);
$method    = (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET');
file_put_contents($directory . '/requests.log', $method . ' ' . $key . "\n", FILE_APPEND | LOCK_EX);

switch ($method) {
    case 'PUT':
        file_put_contents($file, (string) file_get_contents('php://input'));
        header('ETag: "fake"');
        http_response_code(200);
        break;
    case 'DELETE':
        @unlink($file);
        http_response_code(204);
        break;
    default:
        if (!is_file($file)) {
            http_response_code(404);
            if ($method === 'GET') {
                header('Content-Type: application/xml');
                echo '<Error><Code>NoSuchKey</Code><Message>No such key.</Message></Error>';
            }
            break;
        }
        header('Last-Modified: ' . gmdate('D, d M Y H:i:s', (int) filemtime($file)) . ' GMT');
        header('Content-Length: ' . filesize($file));
        if ($method === 'GET') {
            readfile($file);
        }
}
