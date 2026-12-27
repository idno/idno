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

    /**
     * @var (\Closure(string, string): int|string|array{0: int, 1: string}|null)|null asked before a request is answered (method, key): an HTTP status to answer it
     *      with instead (an error body of `AccessDenied`), or `[status, error code]`, or a string, which is a connection that fails with that message
     */
    public ?\Closure $failWith = null;

    /** @var (\Closure(string, string): void)|null called with (method, key) when a PUT is about to be stored */
    public ?\Closure $beforePut = null;

    /** How many keys a listing answers at a time (a longer one is cut and carries a continuation token) */
    public int $pageSize = 1000;

    /** An S3 client whose requests are answered by this fake instead of a network. */
    public function client(): S3Client
    {
        $http = new MockHttpClient(fn (string $method, string $url, array $options) => $this->answer($method, $url, $options));

        return new S3Client([
            'region' => 'us-east-1', 'endpoint' => 'http://s3.test', 'pathStyleEndpoint' => true,
            'accessKeyId' => 'k', 'accessKeySecret' => 's',
        ], null, $http);
    }

    /** Every request so far, as a `METHOD key (range)` line each. */
    public function lines(): array
    {
        return array_map(static fn (array $r): string => $r['method'] . ' ' . $r['key'] . ($r['range'] !== null ? ' ' . $r['range'] : ''), $this->requests);
    }

    /**
     * Records the request and answers it from the objects held: as the real service would, or with the failure `failWith` asks for.
     *
     * @param array<string, mixed> $options The options the HTTP client was given for the request (its body and normalized headers).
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
        if (is_string($status)) {
            return new MockResponse('', ['error' => $status]);
        }
        if ($status !== null) {
            [$code, $error] = is_array($status) ? $status : [$status, 'AccessDenied'];

            return new MockResponse('<Error><Code>' . $error . '</Code><Message>The service said no.</Message></Error>', ['http_code' => $code]);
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
                if ($key === '' && str_contains((string) parse_url($url, PHP_URL_QUERY), 'list-type=2')) {
                    return $this->listing($url);
                }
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
    /**
     * The answer to a ListObjectsV2 request: the keys with the prefix, in order, a page of them, and with a delimiter the "folders" under it.
     */
    private function listing(string $url): MockResponse
    {
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        $prefix    = (string) ($query['prefix'] ?? '');
        $delimiter = (string) ($query['delimiter'] ?? '');
        $after     = (string) ($query['continuation-token'] ?? '');
        $keys      = array_keys($this->objects);
        sort($keys, SORT_STRING);
        $contents = [];
        $folders  = [];
        $truncated = false;
        $count = 0;
        foreach ($keys as $key) {
            if (!str_starts_with($key, $prefix) || ($after !== '' && strcmp($key, $after) <= 0)) {
                continue;
            }
            if ($count >= $this->pageSize) {
                $truncated = true;
                break;
            }
            $rest = substr($key, strlen($prefix));
            if ($delimiter !== '' && ($cut = strpos($rest, $delimiter)) !== false) {
                $folders[$prefix . substr($rest, 0, $cut + 1)] = true;
            } else {
                $contents[] = '<Contents><Key>' . htmlspecialchars($key) . '</Key><LastModified>' . gmdate('Y-m-d\TH:i:s', self::MODIFIED) . '.000Z</LastModified><ETag>"x"</ETag><Size>' . strlen($this->objects[$key]) . '</Size><StorageClass>STANDARD</StorageClass></Contents>';
            }
            ++$count;
            $last = $key;
        }
        $xml = '<?xml version="1.0" encoding="UTF-8"?><ListBucketResult xmlns="http://s3.amazonaws.com/doc/2006-03-01/"><Name>' . self::BUCKET . '</Name><Prefix>' . htmlspecialchars($prefix) . '</Prefix>'
            . '<KeyCount>' . $count . '</KeyCount><MaxKeys>' . $this->pageSize . '</MaxKeys><IsTruncated>' . ($truncated ? 'true' : 'false') . '</IsTruncated>'
            . ($truncated ? '<NextContinuationToken>' . htmlspecialchars($last) . '</NextContinuationToken>' : '')
            . implode('', $contents)
            . implode('', array_map(static fn (string $f): string => '<CommonPrefixes><Prefix>' . htmlspecialchars($f) . '</Prefix></CommonPrefixes>', array_keys($folders)))
            . '</ListBucketResult>';

        return new MockResponse($xml, ['http_code' => 200, 'response_headers' => ['content-type: application/xml']]);
    }
}
