<?php

declare(strict_types=1);

namespace Idno\Legacy;

use Idno\Core\PageHandler;
use Idno\Http\ControllerAddresses;
use Idno\Http\Controller\FallbackController;
use Idno\Http\Page\SitePage;
use Idno\Kernel\PluginGate;
use Symfony\Component\DependencyInjection\Attribute\AutowireServiceClosure;
use Symfony\Component\HttpFoundation\Exception\BadRequestException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Exception\MethodNotAllowedException;
use Symfony\Component\Routing\Exception\ResourceNotFoundException;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\RouterInterface;

/**
 * What serves a GET of an address of this site, found as the request is routed and with no page built: a page a controller serves (Symfony's router), else
 * a controller action the route table routes to (`PageHandler::routedFor()`). The webmention targets and the record resolver both ask it, so the two cannot
 * disagree about what an address is.
 *
 * 1. A GET `Request` for the address (see `requestFor()`) is matched by Symfony's router, the router's `RequestContext` set from it and put back as it was, whatever
 *    happens. A route whose controller is a site page (`#[SitePage]`) is the page: its name, the route's name and its path parameters. A route that is no site
 *    page's is no page of the site's: nothing. A plugin's route (`_idno_plugin`) whose plugin is not on (`PluginGate`) is the fallback's, as a GET of it is.
 * 2. The fallback route (an address no route takes in a GET, nor in any other method: `ControllerAddresses`): the route table. A class that names a routed action in its own `ACTION` (`#[RoutedByLegacyTable]`) is that
 *    action's page; anything else is nothing.
 *
 * It needs the legacy application booted (the route table is a service closure); a caller checks first.
 */
final class LegacyRouteLookup
{
    /**
     * Keeps the router, the (lazily fetched) route table, the plugin gate and the known controller addresses.
     *
     * @param \Closure(): PageHandler $routes Fetches the legacy route table; called only when an address reaches the fallback route
     */
    public function __construct(
        private readonly RouterInterface $router,
        #[AutowireServiceClosure(PageHandler::class)]
        private readonly \Closure $routes,
        private readonly PluginGate $plugins,
        private readonly ControllerAddresses $controllers,
    )
    {
    }

    /**
     * A GET request for an address that is the site's (`TargetHosts::locate()`'s parts of it); null for an address Symfony refuses to make a request of.
     *
     * @param array{scheme: string, host: string, port: int|null, path: string, query: string|null, directory: string} $address The address split into its parts; `directory` is the site's directory within the host
     */
    public function requestFor(array $address): ?Request
    {
        // The legacy table's keys carry the directory the process works out for itself (`IDNO_SUBDIRECTORY`, from the script's own directory): the site's
        // directory on the web, and another one for a command line process, whose table is otherwise matched by no address.
        $directory = defined('IDNO_SUBDIRECTORY') ? '/' . trim((string) IDNO_SUBDIRECTORY, '/') : $address['directory'];
        $path = $directory . substr($address['path'], strlen($address['directory']));
        $uri = $address['scheme'] . '://' . $address['host'] . ($address['port'] !== null ? ':' . $address['port'] : '') . $path . ($address['query'] !== null ? '?' . $address['query'] : '');
        try {
            return Request::create($uri, 'GET', [], [], [], [
                'SCRIPT_NAME' => $directory . '/index.php',
                'PHP_SELF' => $directory . '/index.php',
                'SCRIPT_FILENAME' => '/srv' . $directory . '/index.php',
            ]);
        } catch (\InvalidArgumentException | BadRequestException) {
            // (an address Symfony refuses to make a request of: one with a backslash in it, a malformed one)
            return null;
        }
    }

    /**
     * What serves the request; null when nothing does.
     */
    public function find(Request $request): ?FoundRoute
    {
        $match = $this->match($request);
        if ($match !== null && ($route = $match['_route'] ?? null) !== FallbackController::ROUTE) {
            // a route of Symfony's own that is no page of the site's is not one a GET of the address shows
            $controller = $match['_controller'] ?? null;
            $page = is_string($controller) || is_array($controller) ? SitePage::of($controller) : null;
            if ($page === null || !is_string($route)) {
                return null;
            }
            // a plugin that is not on has no page here: the address is the fallback's (PluginRouteGate)
            $plugin = $match['_idno_plugin'] ?? null;
            if (is_string($plugin) && !$this->plugins->isEnabled($plugin)) {
                return $this->fromTable($request);
            }

            return new FoundRoute($page->name, $route, $this->argumentsOf($route, $match), null, is_string($plugin) ? $plugin : null);
        }
        // an address a controller takes in another method is that page's, which a GET is not: nothing (as LegacyRoutedPages answers it)
        if ($match !== null && $this->controllers->takenByAController($request)) {
            return null;
        }

        return $this->fromTable($request);
    }

    /**
     * The controller action the route table routes the request to; null when the table names none.
     */
    private function fromTable(Request $request): ?FoundRoute
    {
        $routed = PageHandler::routedFor(($this->routes)(), 'GET', PageHandler::toroPath($request));
        if ($routed === null) {
            return null;
        }
        $class = $routed['class'];
        $action = LegacyRoutedPages::actionOf($class);
        $routedBy = $action !== null ? LegacyRoutedPages::routedBy($action) : null;
        $page = $action !== null ? SitePage::of($action) : null;
        if ($routedBy !== null && $page !== null && $page->allows('GET')) {
            return new FoundRoute($page->name, $routedBy->route, $routed['arguments'], $class);
        }

        return null;
    }

    /**
     * The route's path parameters (but `lead` and `slash`), in the order of the path: the matcher's array puts the defaults first.
     *
     * @param array<string, mixed> $match What the router's matcher returned for the request: the route's parameters and defaults by name
     *
     * @return list<string> The values of the path parameters, as text, in path order
     */
    private function argumentsOf(string $route, array $match): array
    {
        $found = $this->router->getRouteCollection()->get($route);
        $names = $found !== null ? $found->compile()->getPathVariables() : [];
        $arguments = [];
        foreach ($names as $name) {
            if (!in_array($name, ['lead', 'slash'], true) && isset($match[$name])) {
                $arguments[] = (string) $match[$name];
            }
        }

        return $arguments;
    }

    /**
     * What Symfony's router matches the request to, with the router's context set from the request for the match and put back as it was afterwards (also when
     * matching throws); null when no route matches.
     *
     * @return array<string, mixed>|null The router's match (the route's name and parameters), or null when no route matches
     */
    private function match(Request $request): ?array
    {
        $context = $this->router->getContext();
        $saved = clone $context;
        try {
            $context->fromRequest($request);

            return $this->router->match($request->getPathInfo());
        } catch (ResourceNotFoundException | MethodNotAllowedException) {
            return null;
        } catch (\UnexpectedValueException) {
            // (a host Symfony refuses to read, which the site's own is not)
            return null;
        } finally {
            self::restore($context, $saved);
        }
    }

    /**
     * Puts the router context back to what the saved copy holds.
     */
    private static function restore(RequestContext $context, RequestContext $saved): void
    {
        $context->setBaseUrl($saved->getBaseUrl());
        $context->setPathInfo($saved->getPathInfo());
        $context->setMethod($saved->getMethod());
        $context->setHost($saved->getHost());
        $context->setScheme($saved->getScheme());
        $context->setHttpPort($saved->getHttpPort());
        $context->setHttpsPort($saved->getHttpsPort());
        $context->setQueryString($saved->getQueryString());
        $context->setParameters($saved->getParameters());
    }
}
