<?php

declare(strict_types=1);

namespace Tests\Characterisation;

use Idno\Legacy\ControllerPage;
use Tests\Fixtures\RoutedPlaceholder;
use Tests\Support\LogsIn;
use Tests\Support\PrivateSiteTestCase;

/**
 * A page routed by the route table over HTTP (`IDNO_TEST_ROUTED=1`: `Tests\Fixtures\RoutedFixtureController`, no `#[Route]`): the placeholder
 * `RoutedPlaceholder` at `/_test/routed/word/:id/?`. The table's choice decides which action serves a request, and everything the action does not take is
 * the site's 404 page.
 *
 * Who answered is read from the page events the site records (`IDNO_TEST_RECORD_PAGES`): `ControllerPage` is the current page of a controller's page.
 */
final class RoutedPagesTest extends PrivateSiteTestCase
{
    use LogsIn;

    protected const SHARED_SITE = true;

    private static string $recordFile = '';

    /** @var array<string, string> */
    private array $servers = [];

    /** Picks the file the site records its page events in, one for the class. */
    protected function setUp(): void
    {
        self::$recordFile = self::$recordFile !== '' ? self::$recordFile : sys_get_temp_dir() . '/idno-routed-pages-' . bin2hex(random_bytes(6)) . '.jsonl';
        parent::setUp();
    }

    /** Removes the file of recorded page events. */
    public static function tearDownAfterClass(): void
    {
        @unlink(self::$recordFile);
        self::$recordFile = '';
        parent::tearDownAfterClass();
    }

    /** Turns on the routed test pages and tells the site where to record their page events. */
    protected function siteEnvironment(): array
    {
        return ['IDNO_TEST_ROUTED' => '1', 'IDNO_TEST_RECORD_PAGES' => self::$recordFile];
    }

    /**
     * The site as the test class has it, or another server on the same site with other settings.
     */
    private function server(string $mode = '', bool $noPathInfo = false, string $subdirectory = ''): string
    {
        if ($mode === '' && !$noPathInfo && $subdirectory === '') {
            return $this->baseUrl();
        }
        $environment = ['IDNO_TEST_ROUTED' => '1', 'IDNO_TEST_RECORD_PAGES' => self::$recordFile];
        if ($mode !== '') {
            $environment['IDNO_TEST_CLAIM_ROUTES'] = $mode;
        }
        if ($noPathInfo) {
            $environment['IDNO_TEST_SERVER_NO_PATH_INFO'] = '1';
        }
        if ($subdirectory !== '') {
            $environment['IDNO_TEST_SUBDIRECTORY'] = $subdirectory;
        }

        return $this->servers[$mode . '|' . (int) $noPathInfo . '|' . $subdirectory] ??= $this->startExtraServer($environment);
    }

    /**
     * One raw HTTP/1.1 request, as written: the target is sent exactly as given (a client would tidy `//`), with any header.
     *
     * @param string                $base    The address of the server to connect to.
     * @param string                $method  The HTTP method.
     * @param string                $target  The request target, sent exactly as given.
     * @param array<string, string> $headers Headers to send, by name; Host is added if missing.
     * @param string                $body    The request body, empty for none.
     *
     * @return array{status: int, headers: array<string, list<string>>, body: string, events: list<array<string, mixed>>}
     *     The status, the headers by lowercase name, the decoded body, and the page events the request recorded.
     */
    private function raw(string $base, string $method, string $target, array $headers = [], string $body = ''): array
    {
        @unlink(self::$recordFile);
        $parts = parse_url($base);
        $socket = stream_socket_client('tcp://' . $parts['host'] . ':' . $parts['port'], $errno, $error, 10);
        $this->assertNotFalse($socket, 'connect: ' . $error);
        $headers += ['Host' => $parts['host'] . ':' . $parts['port']];
        $request = $method . ' ' . $target . " HTTP/1.1\r\n";
        foreach ($headers as $name => $value) {
            $request .= $name . ': ' . $value . "\r\n";
        }
        if ($body !== '') {
            $request .= 'Content-Length: ' . strlen($body) . "\r\n";
        }
        fwrite($socket, $request . "Connection: close\r\n\r\n" . $body);
        $response = '';
        while (!feof($socket)) {
            $chunk = fread($socket, 8192);
            if ($chunk === false || $chunk === '') {
                break;
            }
            $response .= $chunk;
        }
        fclose($socket);

        [$head, $content] = explode("\r\n\r\n", $response, 2) + ['', ''];
        $lines = explode("\r\n", $head);
        preg_match('~^HTTP/\S+ (\d{3})~', (string) array_shift($lines), $status);
        $parsed = [];
        foreach ($lines as $line) {
            [$name, $value] = explode(':', $line, 2) + ['', ''];
            $parsed[strtolower($name)][] = trim($value);
        }
        if (isset($parsed['transfer-encoding']) && in_array('chunked', $parsed['transfer-encoding'], true)) {
            $content = self::unchunk($content);
        }

        return ['status' => (int) ($status[1] ?? 0), 'headers' => $parsed, 'body' => $content, 'events' => $this->events()];
    }

    /** Decodes the body of a response sent in chunked transfer encoding. */
    private static function unchunk(string $content): string
    {
        $out = '';
        while ($content !== '') {
            [$size, $rest] = explode("\r\n", $content, 2) + ['0', ''];
            $length = (int) hexdec($size);
            if ($length === 0) {
                break;
            }
            $out .= substr($rest, 0, $length);
            $content = substr($rest, $length + 2);
        }

        return $out;
    }

    /**
     * The page events the site recorded for the last request.
     *
     * @return list<array<string, mixed>> The page events of the last request, in order.
     */
    private function events(): array
    {
        $events = [];
        foreach (is_file(self::$recordFile) ? (file(self::$recordFile, FILE_IGNORE_NEW_LINES) ?: []) : [] as $line) {
            $events[] = json_decode($line, true);
        }

        return $events;
    }

    /**
     * The pages that were drawn for a request.
     *
     * @param array{events: list<array<string, mixed>>} $response What `raw()` returned: the page events the request recorded.
     *
     * @return list<string> The class of the current page at each `page/ready` event.
     */
    private static function pages(array $response): array
    {
        return array_values(array_map(static fn (array $event): string => (string) $event['current'], array_filter($response['events'], static fn (array $event): bool => $event['event'] === 'page/ready')));
    }

    /**
     * Whether the routed action ran for the request: a page event of the placeholder it serves (the site's 404 page is a page of its own).
     *
     * @param array{events: list<array<string, mixed>>} $response What `raw()` returned: the page events the request recorded.
     */
    private static function ranTheAction(array $response): bool
    {
        foreach ($response['events'] as $event) {
            if (($event['page_class'] ?? null) === RoutedPlaceholder::class) {
                return true;
            }
        }

        return false;
    }

    /** Reads the argument list and the Markdown flag a test page prints. */
    private static function arguments(string $body): ?array
    {
        return preg_match('~arguments=(\[[^\]]*\]) markdown=(yes|no)~', html_entity_decode($body), $m) === 1 ? [json_decode($m[1], true), $m[2]] : null;
    }

    public function testARoutedPlaceholderIsServedByItsController(): void
    {
        $response = $this->raw($this->server(), 'GET', '/_test/routed/word/abc');

        $this->assertSame(200, $response['status'], $response['body']);
        $this->assertSame([['abc'], 'no'], self::arguments($response['body']), 'the page lists the argument the legacy page would have been called with');
        $this->assertSame([ControllerPage::class], self::pages($response), 'a controller served it');
        $get = array_values(array_filter($response['events'], static fn (array $event): bool => $event['event'] === 'page/get'));
        $this->assertCount(1, $get, 'page/get fired once');
        $this->assertSame(RoutedPlaceholder::class, $get[0]['page_class']);
        $this->assertSame(['abc'], $get[0]['arguments']);
        $this->assertStringContainsString('routedplaceholder', strtolower((string) $get[0]['body_class'] . strtolower(RoutedPlaceholder::class)), 'the body class names the page');
        $head = $this->raw($this->server(), 'HEAD', '/_test/routed/word/abc');
        $this->assertSame(200, $head['status']);
        $this->assertSame([ControllerPage::class], self::pages($head));
        $options = $this->raw($this->server(), 'OPTIONS', '/_test/routed/word/abc');
        $this->assertSame(204, $options['status']);
    }

    // a method the action does not take (or one an override header names) must not reach the action: the site's 404 page
    public function testAMethodThePageDoesNotTakeIsTheSites404(): void
    {
        $base = $this->server();

        foreach (['/_test/routed/word/abc'] as $path) {
            $post = $this->raw($base, 'POST', $path, ['Content-Type' => 'application/x-www-form-urlencoded'], 'a=b');
            $this->assertSame(404, $post['status'], $path . ': ' . $post['body']);
            $this->assertFalse(self::ranTheAction($post), $path);
            $put = $this->raw($base, 'PUT', $path);
            $this->assertSame(404, $put['status'], $path);
            // a POST that names GET in an override header is still a POST: it is no page of the action
            $override = $this->raw($base, 'POST', $path, ['X-HTTP-Method-Override' => 'GET', 'Content-Type' => 'application/x-www-form-urlencoded'], 'a=b');
            $this->assertFalse(self::ranTheAction($override), $path);
        }
    }

    public function testADoubledSlashAndATrailingSlashAreTheRoutersSpellings(): void
    {
        $base = $this->server();

        foreach (['/_test/routed/word/abc/', '//_test/routed/word/abc', '//_test/routed/word/abc/'] as $target) {
            $response = $this->raw($base, 'GET', $target);
            $this->assertSame(200, $response['status'], $target);
            $this->assertSame([['abc'], 'no'], self::arguments($response['body']), $target);
            $this->assertSame([ControllerPage::class], self::pages($response), $target);
        }
        // one more trailing slash is what a page of the same kind answers (the server's own path handling, and a pattern that ends in `/?`)
        $this->assertSame($this->raw($base, 'GET', '/session/login//')['status'], $this->raw($base, 'GET', '/_test/routed/word/abc//')['status']);
        // an encoded spelling: the server gives the router the path decoded here, so the argument is what the router captured
        $encoded = $this->raw($base, 'GET', '/_test/routed/word/a%62c');
        $this->assertSame([['abc'], 'no'], self::arguments($encoded['body']));
        $this->assertSame([ControllerPage::class], self::pages($encoded));
    }

    public function testASiteInASubdirectoryAndAServerThatGivesOnlyTheRawPath(): void
    {
        $blog = $this->server('', false, 'blog');
        $response = $this->raw($blog, 'GET', '/blog/_test/routed/word/abc');
        $this->assertSame(200, $response['status'], $response['body']);
        $this->assertSame([['abc'], 'no'], self::arguments($response['body']));
        $this->assertSame([ControllerPage::class], self::pages($response));

        $raw = $this->server('', true);
        foreach (['GET /_test/routed/word/abc', 'GET //_test/routed/word/abc/'] as $line) {
            [$method, $target] = explode(' ', $line);
            $response = $this->raw($raw, $method, $target);
            $this->assertSame(200, $response['status'], $line . ': ' . $response['body']);
            $this->assertSame([['abc'], 'no'], self::arguments($response['body']), $line);
            $this->assertSame([ControllerPage::class], self::pages($response), $line);
        }
        // a server that gives the router only the raw path: the encoded spelling is one its pattern cannot match, as for any legacy page
        $encoded = $this->raw($raw, 'GET', '/_test/routed/word/a%62c');
        $this->assertSame(404, $encoded['status']);
        $this->assertFalse(self::ranTheAction($encoded));
    }

    // a request whose Host header is no host name must be refused before any page runs
    public function testAMalformedHostIsRefusedAndNoPageRuns(): void
    {
        $placeholder = $this->raw($this->server(), 'GET', '/_test/routed/word/abc', ['Host' => 'bad host']);
        $this->assertSame(400, $placeholder['status'], $placeholder['body']);
        $this->assertFalse(self::ranTheAction($placeholder));
    }

    // a page a third-party plugin registered with addRoute() (an Idno\Common\Page) must not be served while the Legacy pages plugin is off
    public function testALegacyPageIsTheSites404WhileTheLegacyPagesPluginIsOff(): void
    {
        foreach (['GET', 'POST'] as $method) {
            $legacy = $this->raw($this->server(), $method, '/_test/legacy-plain');
            $this->assertSame(404, $legacy['status'], $method . ': ' . $legacy['body']);
            $this->assertStringNotContainsString('text/plain', implode(',', $legacy['headers']['content-type'] ?? []), $method . ': the page did not run');
        }
        foreach (['GET', 'POST'] as $method) {
            $none = $this->raw($this->server(), $method, '/no/such/page/here');
            $this->assertSame(404, $none['status'], $method);
        }
    }
}
