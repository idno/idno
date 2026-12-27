<?php

declare(strict_types=1);

namespace IdnoPlugins\LegacyPages\Tests;

use IdnoPlugins\LegacyPages\Router\LegacyResponse;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * The response a 1.x plugin's page is served in: the request the old router serves is the current one while the page runs and is taken off again whatever
 * the page does, and what the page writes (its headers, its status) is what is sent.
 */
final class LegacyResponseTest extends TestCase
{
    public function testTheRequestIsOnTheStackWhileTheCallbackRuns(): void
    {
        $stack = new RequestStack();
        $request = Request::create('/page?x=1');
        $seen = [];
        $response = new LegacyResponse(static function () use ($stack, &$seen): void {
            $seen[] = $stack->getCurrentRequest();
        }, $stack, $request);

        $this->assertNull($stack->getCurrentRequest());
        $response->sendContent();

        $this->assertSame([$request], $seen);
        $this->assertNull($stack->getCurrentRequest(), 'the request is taken off again');
    }

    public function testTheStackIsRestoredWhenTheCallbackThrows(): void
    {
        $stack = new RequestStack();
        $outer = Request::create('/outer');
        $stack->push($outer);
        $response = new LegacyResponse(static function (): void {
            throw new \RuntimeException('page failed');
        }, $stack, Request::create('/inner'));

        try {
            $response->sendContent();
            $this->fail('the exception propagates');
        } catch (\RuntimeException $e) {
            $this->assertSame('page failed', $e->getMessage());
        }

        $this->assertSame($outer, $stack->getCurrentRequest());
    }

    public function testWithoutAStackTheCallbackStillRuns(): void
    {
        $ran = false;
        (new LegacyResponse(static function () use (&$ran): void {
            $ran = true;
        }))->sendContent();

        $this->assertTrue($ran);
    }

    /**
     * headers_list() is always empty in the CLI SAPI, so this runs LegacyResponse::send()
     * in PHP's built-in web server (legacy_response_server.php beside this test) and inspects
     * the real response.
     */
    /** Catches: a 1.x plugin's page whose own header() lines are lost, or joined by headers it never sent. */
    public function testLegacyResponseSendsNoHeaders(): void
    {
        $response = $this->serve('plain');

        $this->assertSame(200, $response['status']);
        $this->assertSame('legacy body', $response['body']);
        $this->assertSame('1', $response['headers']['x-legacy'] ?? null);
        $this->assertArrayNotHasKey('x-symfony', $response['headers']);
        $this->assertArrayNotHasKey('cache-control', $response['headers']);
        // PHP's default, not Symfony's "text/html; charset=UTF-8" from Response::prepare().
        $this->assertSame('text/html; charset=UTF-8', $response['headers']['content-type'] ?? null);
    }

    /** Catches: a 1.x plugin's page whose own status (a 404, a redirect) is replaced by a 200. */
    public function testLegacyResponseLeavesTheStatusToLegacyCode(): void
    {
        $response = $this->serve('status');

        $this->assertSame(418, $response['status']);
    }

    /** Catches: a HEAD of a 1.x plugin's page answered without running the page, so without the headers it sends. */
    public function testLegacyResponseRunsTheCallbackForHead(): void
    {
        // Response::prepare() empties the content of a HEAD response, which for a
        // StreamedResponse means never running the callback; legacy code handles HEAD itself.
        $response = $this->serve('head', 'HEAD');

        $this->assertSame(200, $response['status']);
        $this->assertSame('ran', $response['headers']['x-callback'] ?? null);
    }

    /**
     * Starts PHP's built-in web server on a free port with the legacy response script, asks it for one scenario, and stops it.
     *
     * @param string $scenario Which scenario of the script to run.
     * @param string $method   The HTTP method to request it with.
     *
     * @return array{status: int, headers: array<string, string>, body: string} What the server answered: status, headers by lowercase name, and body.
     */
    private function serve(string $scenario, string $method = 'GET'): array
    {
        $script = __DIR__ . '/legacy_response_server.php';
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $port = random_int(20000, 60000);
            $command = escapeshellarg(PHP_BINARY) . ' -d error_reporting=22527 -S 127.0.0.1:' . $port . ' ' . escapeshellarg($script);
            $process = proc_open($command, [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, dirname(__DIR__, 3));
            $this->assertIsResource($process);
            try {
                for ($i = 0; $i < 50; $i++) {
                    $socket = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.1);
                    if ($socket !== false) {
                        fclose($socket);

                        return $this->request('http://127.0.0.1:' . $port . '/?scenario=' . $scenario, $method);
                    }
                    if (!proc_get_status($process)['running']) {
                        break; // Port taken: try another.
                    }
                    usleep(100_000);
                }
            } finally {
                proc_terminate($process);
                proc_close($process);
            }
        }
        $this->fail('Could not start PHP\'s built-in web server');
    }

    /**
     * Requests a URL with curl and collects the answer.
     *
     * @param string $url    The address to request.
     * @param string $method The HTTP method to request it with.
     *
     * @return array{status: int, headers: array<string, string>, body: string} What the server answered: status, headers by lowercase name, and body.
     */
    private function request(string $url, string $method): array
    {
        $lines = [];
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_NOBODY => $method === 'HEAD',
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 10,
            CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$lines): int {
                $lines[] = $line;

                return strlen($line);
            },
        ]);
        $body = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);

        $headers = [];
        foreach ($lines as $line) {
            $parts = explode(':', $line, 2);
            if (count($parts) === 2) {
                $headers[strtolower(trim($parts[0]))] = trim($parts[1]);
            }
        }

        return ['status' => $status, 'headers' => $headers, 'body' => (string) $body];
    }
}
