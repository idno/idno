<?php

declare(strict_types=1);

namespace IdnoPlugins\LegacyPages\Http;

use Idno\Core\Config;
use Idno\Core\PageHandler;
use IdnoPlugins\LegacyPages\Router\LegacyDispatcher;
use IdnoPlugins\LegacyPages\Router\LegacyResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Attribute\AsController;

/**
 * Serves a request with a legacy page class (`Idno\Common\Page`) by the old router. It has no route of its own: `Service\LegacyPageRouting` gives it the
 * requests whose address the route table holds a legacy page for.
 *
 * The page runs while the response is sent, after the kernel has returned it, and reads the request from PHP's superglobals.
 */
#[AsController]
final class LegacyController
{
    /**
     * Keeps the legacy route table, the site's configuration and the request stack.
     */
    public function __construct(
        private readonly PageHandler $routes,
        private readonly Config $config,
        private readonly RequestStack $requests,
    )
    {
    }

    /**
     * The response that runs the old router, with the request on Symfony's request stack while it runs (a template's `current_url()` reads it).
     */
    public function __invoke(Request $request): LegacyResponse
    {
        $dispatcher = new LegacyDispatcher($this->routes, $this->config);
        $choice = PageHandler::recordedChoice($dispatcher->routes(), $request);

        return new LegacyResponse(static fn () => $dispatcher->dispatch($choice), $this->requests, $request);
    }
}
