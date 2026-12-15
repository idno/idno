<?php

declare(strict_types=1);

namespace Tests\Unit\Storage\Files;

use AsyncAws\S3\S3Client;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * An object store that answers the requests the S3 client makes (HEAD, GET with or without a `Range`, PUT, DELETE) from memory, and writes down each
 * of them: what a test counts to know what a read or a write costs on a service where every call is a round trip. Path-style, one bucket.
 */
final class FakeS3
{
    public const BUCKET = 'bucket';

    /** The modification time every object has: 14 Nov 2023, 22:13:20 UTC */
    public const MODIFIED = 1_700_000_000;

    /** @var array<string, string> key => bytes */
    public array $objects = [];

    /** @var list<array{method: string, key: string, range: ?string, body: ?string}> every request, in order */
    public array $requests = [];

    /** A service that does not do ranges: it answers a ranged GET with the whole object and a 200 */
    public bool $ignoresRange = false;

    /** @var (\Closure(string, string): ?int)|null asked before a request is answered: an HTTP status to answer it with instead (method, key) */
    public ?\Closure $failWith = null;

    /** @var (\Closure(string, string): void)|null called with (method, key) when a PUT is about to be stored */
    public ?\Closure $beforePut = null;

    public function client(): S3Client
    {
        $http = new MockHttpClient(fn (string $method, string $url, array $options) => $this->answer($method, $url, $options));

        return new S3Client([
            'region' => 'us-east-1', 'endpoint' => 'http://s3.test', 'pathStyleEndpoint' => true,
            'accessKeyId' => 'k', 'accessKeySecret' => 's',
        ], null, $http);
    }

    /** The requests of one kind, as `METHOD key (range)` lines */
    public function lines(): array
    {
        return array_map(static fn (array $r): string => $r['method'] . ' ' . $r['key'] . ($r['range'] !== null ? ' ' . $r['range'] : ''), $this->requests);
    }

    /**
     * @param array<string, mixed> $options
     */
    private function answer(string $method, string $url, array $options): MockResponse
    {
        $key   = rawurldecode(ltrim((string) substr((string) parse_url($url, PHP_URL_PATH), strlen('/' . self::BUCKET . '/')), '/'));
        $range = $options['normalized_headers']['range'][0] ?? null;
        $range = is_string($range) ? trim(substr($range, strlen('Range:'))) : null;
        $body  = null;
        if ($method === 'PUT') {
            $given = $options['body'] ?? '';
            if (is_iterable($given)) {
                $body = '';
                foreach ($given as $piece) {
                    $body .= $piece;
                }
            } elseif (is_callable($given)) {
                $body = '';
                while (($piece = $given(65536)) !== '') {
                    $body .= $piece;
                }
            } else {
                $body = (string) $given;
            }
        }
        $this->requests[] = ['method' => $method, 'key' => $key, 'range' => $range, 'body' => $body];

        $status = $this->failWith !== null ? ($this->failWith)($method, $key) : null;
        if ($status !== null) {
            return new MockResponse('<Error><Code>AccessDenied</Code></Error>', ['http_code' => $status]);
        }

        $headers = ['last-modified: ' . gmdate('D, d M Y H:i:s', self::MODIFIED) . ' GMT'];
        switch ($method) {
            case 'PUT':
                if ($this->beforePut !== null) {
                    ($this->beforePut)($method, $key);
                }
                $this->objects[$key] = (string) $body;

                return new MockResponse('', ['http_code' => 200, 'response_headers' => ['etag: "x"']]);
            case 'DELETE':
                unset($this->objects[$key]);

                return new MockResponse('', ['http_code' => 204]);
            case 'HEAD':
                if (!isset($this->objects[$key])) {
                    return new MockResponse('', ['http_code' => 404]);
                }

                return new MockResponse('', ['http_code' => 200, 'response_headers' => array_merge($headers, ['content-length: ' . strlen($this->objects[$key])])]);
            default:
                if (!isset($this->objects[$key])) {
                    return new MockResponse('<Error><Code>NoSuchKey</Code></Error>', ['http_code' => 404]);
                }
                $bytes = $this->objects[$key];
                if (!$this->ignoresRange && $range !== null && preg_match('/^bytes=(\d+)-(\d*)$/', $range, $m) === 1) {
                    $from  = (int) $m[1];
                    $to    = $m[2] === '' ? strlen($bytes) - 1 : min((int) $m[2], strlen($bytes) - 1);
                    $slice = (string) substr($bytes, $from, $to - $from + 1);

                    return new MockResponse($slice, ['http_code' => 206, 'response_headers' => array_merge($headers, ['content-range: bytes ' . $from . '-' . $to . '/' . strlen($bytes)])]);
                }

                return new MockResponse($bytes, ['http_code' => 200, 'response_headers' => $headers]);
        }
    }
}
