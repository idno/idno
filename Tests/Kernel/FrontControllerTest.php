<?php

declare(strict_types=1);

namespace Tests\Kernel;

use Idno\Core\Idno;
use Idno\Http\FrontController;
use Idno\Kernel;
use Idno\Http\Controller\FallbackController;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * The front controller's routing of the addresses no page takes: they reach the fallback, whatever the method and the spelling.
 */
final class FrontControllerTest extends TestCase
{
    private ?Kernel $kernel = null;

    /** Shuts the kernel the test booted down. */
    protected function tearDown(): void
    {
        $this->kernel?->shutdown();
        $this->kernel = null;
    }

    // An address no page takes, in any method and any spelling, must reach the fallback (the site's 404, or a page the route table routes), never
    // Symfony's own 404 or 405 page
    public function testUnmatchedPathsReachTheFallback(): void
    {
        $this->kernel = new Kernel('test', true, bootLegacy: false);
        $this->kernel->boot();
        $router = $this->kernel->getContainer()->get('router');

        $paths = ['/', '//', '/this.has.dots/and%20space', '/foo/', '/foo%0Abar', '/%FF', '/feed.xml', '/view/x', '/index.php/foo', '/a%2Fb'];
        // the feed is a controller's, for the methods the page serves (the fallback has the others)
        $served = ['/', '//', '/feed.xml'];
        foreach (['GET', 'HEAD', 'POST', 'PUT', 'DELETE', 'PATCH', 'OPTIONS', 'PROPFIND'] as $method) {
            foreach ($paths as $path) {
                // As PHP's web server SAPIs build it (Request::create() rejects some of these URIs).
                $request = new Request(server: [
                    'REQUEST_METHOD' => $method,
                    'REQUEST_URI' => $path,
                    'SCRIPT_NAME' => '/index.php',
                    'SCRIPT_FILENAME' => dirname(__DIR__, 2) . '/index.php',
                    'HTTP_HOST' => 'localhost',
                ]);
                $match = $router->matchRequest($request);
                // the home page is a controller's: its root, for the methods the page serves (the fallback has the others)
                if (in_array($path, $served, true) && in_array($method, ['GET', 'HEAD', 'OPTIONS'], true)) {
                    continue;
                }
                $this->assertSame(FallbackController::ROUTE, $match['_route'], "$method $path");
                $this->assertSame(FallbackController::class, $match['_controller'], "$method $path");
            }
        }
    }

    public function testThePortedHomeRoutes(): void
    {
        $this->kernel = new Kernel('test', true, bootLegacy: false);
        $this->kernel->boot();
        $router = $this->kernel->getContainer()->get('router');

        foreach (['GET', 'HEAD', 'OPTIONS'] as $method) {
            foreach (['/', '//'] as $path) {
                $request = new Request(server: ['REQUEST_METHOD' => $method, 'REQUEST_URI' => $path, 'SCRIPT_NAME' => '/index.php', 'SCRIPT_FILENAME' => dirname(__DIR__, 2) . '/index.php', 'HTTP_HOST' => 'localhost']);
                $this->assertSame('idno_home', $router->matchRequest($request)['_route'], "$method $path");
            }
            foreach (['/content/all', '//content/note/article', '/content/all/'] as $path) {
                $request = new Request(server: ['REQUEST_METHOD' => $method, 'REQUEST_URI' => $path, 'SCRIPT_NAME' => '/index.php', 'SCRIPT_FILENAME' => dirname(__DIR__, 2) . '/index.php', 'HTTP_HOST' => 'localhost']);
                $match = $router->matchRequest($request);
                $this->assertSame('idno_content', $match['_route'], "$method $path");
            }
        }
        // what the pattern of the legacy page left out: no type, a digit, a deeper dot
        foreach (['/content/', '/content', '/content/a1', '/content/a.b'] as $path) {
            $request = new Request(server: ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => $path, 'SCRIPT_NAME' => '/index.php', 'SCRIPT_FILENAME' => dirname(__DIR__, 2) . '/index.php', 'HTTP_HOST' => 'localhost']);
            $this->assertSame(FallbackController::ROUTE, $router->matchRequest($request)['_route'], $path);
        }
    }

    public function testThePortedFeedSearchAndTagRoutes(): void
    {
        $this->kernel = new Kernel('test', true, bootLegacy: false);
        $this->kernel->boot();
        $router = $this->kernel->getContainer()->get('router');

        $routes = [
            'idno_feed_xml' => ['/feed.xml', '//feed.xml', '/feed.xml/', '//feed.xml/'],
            'idno_feed' => ['/feed', '//feed/'],
            'idno_rss_xml' => ['/rss.xml', '/rss.xml/', '//rss.xml'],
            'idno_search' => ['/search', '//search?q=a', '/search/'],
            'idno_tag' => ['/tag/books', '//tag/books', '/tag/books/', '/tag/caf%C3%A9', '/tag/%FF', '/tag/a/b'],
        ];
        foreach (['GET', 'HEAD', 'OPTIONS'] as $method) {
            foreach ($routes as $name => $paths) {
                foreach ($paths as $path) {
                    $request = new Request(server: ['REQUEST_METHOD' => $method, 'REQUEST_URI' => $path, 'SCRIPT_NAME' => '/index.php', 'SCRIPT_FILENAME' => dirname(__DIR__, 2) . '/index.php', 'HTTP_HOST' => 'localhost']);
                    $this->assertSame($name, $router->matchRequest($request)['_route'], "$method $path");
                }
            }
        }
        // what is not theirs: no tag, a space in the tag, any other method, a third slash, a longer name
        foreach ([['GET', '/tag/'], ['GET', '/tag'], ['GET', '/tag/a%20b'], ['POST', '/feed.xml'], ['PUT', '/search'], ['DELETE', '/tag/x'], ['PATCH', '/rss.xml'], ['GET', '///feed.xml'], ['GET', '/feeds']] as [$method, $path]) {
            $request = new Request(server: ['REQUEST_METHOD' => $method, 'REQUEST_URI' => $path, 'SCRIPT_NAME' => '/index.php', 'SCRIPT_FILENAME' => dirname(__DIR__, 2) . '/index.php', 'HTTP_HOST' => 'localhost']);
            $this->assertSame(FallbackController::ROUTE, $router->matchRequest($request)['_route'], "$method $path");
        }
    }

    public function testTheSmallPublicEndpointRoutes(): void
    {
        $this->kernel = new Kernel('test', true, bootLegacy: false);
        $this->kernel->boot();
        $router = $this->kernel->getContainer()->get('router');

        $routes = [
            'idno_robots' => ['/robots.txt', '//robots.txt', '/robots.txt/'],
            'idno_manifest' => ['/chrome/manifest.json', '//chrome/manifest.json/'],
            'idno_service_worker' => ['/service-worker.js', '/service-worker.js/'],
            'idno_service_worker_min' => ['/service-worker.min.js', '//service-worker.min.js'],
            'idno_webfinger' => ['/.well-known/webfinger', '/.well-known/webfinger/', '//.well-known/webfinger'],
            'idno_mention_search' => ['/search/mentions.json', '/search/mentions.json/'],
            'idno_csrf_token' => ['/service/security/csrftoken', '/service/security/csrftoken/'],
        ];
        foreach (['GET', 'HEAD', 'OPTIONS'] as $method) {
            foreach ($routes as $name => $paths) {
                foreach ($paths as $path) {
                    $request = new Request(server: ['REQUEST_METHOD' => $method, 'REQUEST_URI' => $path, 'SCRIPT_NAME' => '/index.php', 'SCRIPT_FILENAME' => dirname(__DIR__, 2) . '/index.php', 'HTTP_HOST' => 'localhost']);
                    $this->assertSame($name, $router->matchRequest($request)['_route'], "$method $path");
                }
            }
        }
        // any other method, and the bookmarklet's address (no page now), are the fallback's
        foreach ([['POST', '/robots.txt'], ['PUT', '/chrome/manifest.json'], ['DELETE', '/search/mentions.json'], ['POST', '/.well-known/webfinger'], ['POST', '/service/security/csrftoken'], ['GET', '/bookmarklet.js']] as [$method, $path]) {
            $request = new Request(server: ['REQUEST_METHOD' => $method, 'REQUEST_URI' => $path, 'SCRIPT_NAME' => '/index.php', 'SCRIPT_FILENAME' => dirname(__DIR__, 2) . '/index.php', 'HTTP_HOST' => 'localhost']);
            $this->assertSame(FallbackController::ROUTE, $router->matchRequest($request)['_route'], "$method $path");
        }
    }

    // A request Symfony refuses while routing (a malformed Host, a method override that is no method) is answered with its 400, and reaches no page
    public function testARequestSymfonyRejectsBeforeRoutingIsABadRequest(): void
    {
        $server = ['REQUEST_URI' => '/', 'SCRIPT_NAME' => '/index.php'];
        $log = tempnam(sys_get_temp_dir(), 'idno-test-log-');
        $previous = ini_set('error_log', $log);
        try {
            foreach ([
                'malformed Host' => new Request(server: $server + ['REQUEST_METHOD' => 'GET', 'HTTP_HOST' => 'bad host!']),
                'invalid method override' => new Request(server: $server + ['REQUEST_METHOD' => 'POST', 'HTTP_HOST' => 'localhost', 'HTTP_X_HTTP_METHOD_OVERRIDE' => 'BAD METHOD']),
            ] as $label => $request) {
                $response = Idno::container()->get('http_kernel')->handle($request);
                $this->assertSame(400, $response->getStatusCode(), $label);
            }
        } finally {
            ini_set('error_log', (string) $previous);
            unlink($log);
        }
    }

    public function testOtherExceptionBeforeRoutingIsNotServedByLegacy(): void
    {
        $this->kernel = new Kernel('test', true, bootLegacy: false);
        $this->kernel->boot();
        $this->kernel->getContainer()->get('event_dispatcher')->addListener(
            KernelEvents::REQUEST,
            static function (RequestEvent $event): void {
                // Main request only, so that Symfony's error page (a sub-request) can render.
                if ($event->isMainRequest()) {
                    throw new \RuntimeException('broken before routing');
                }
            },
            4096
        );

        // Symfony logs the exception to PHP's error log: keep it out of the test output. The
        // listener must not build a second legacy logger, which would replace the PHP error handler.
        $log = tempnam(sys_get_temp_dir(), 'idno-test-log-');
        $previousLog = ini_set('error_log', $log);
        $handler = set_error_handler(null);
        restore_error_handler();
        try {
            $response = FrontController::handle($this->kernel, Request::create('/'));
            $handlerAfter = set_error_handler(null);
            restore_error_handler();
        } finally {
            ini_set('error_log', (string) $previousLog);
            unlink($log);
        }

        $this->assertSame($handler, $handlerAfter, 'the PHP error handler was replaced');
        // Symfony's error page for the RuntimeException.
        $this->assertSame(500, $response->getStatusCode());
        $this->assertStringContainsString('broken before routing', (string) $response->getContent());
    }

    public function testRequestFromGlobalsDoesNotConsumeTheBody(): void
    {
        // Request::createFromGlobals() calls request_parse_body() for PUT, DELETE, PATCH
        // and QUERY, which empties php://input for multipart bodies. Legacy code reads
        // php://input and the superglobals itself, so the front controller must not.
        $saved = [$_SERVER, $_POST, $_GET, $_COOKIE, $_FILES];
        try {
            $_SERVER['REQUEST_METHOD'] = 'PUT';
            $_SERVER['REQUEST_URI'] = '/x';
            $_POST = ['from' => 'superglobal'];
            $_GET = ['q' => '1'];

            $request = FrontController::requestFromGlobals();

            $this->assertSame(['from' => 'superglobal'], $request->request->all());
            $this->assertSame(['q' => '1'], $request->query->all());
            $this->assertSame('PUT', $request->getMethod());
            $this->assertSame('/x', $request->getPathInfo());
        } finally {
            [$_SERVER, $_POST, $_GET, $_COOKIE, $_FILES] = $saved;
        }
    }
}
