<?php

declare(strict_types=1);

namespace Idno\Http;

use Idno\Core\PageHandler;
use Idno\Http\Controller\FallbackController;
use Idno\Kernel\PluginGate;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Exception\MethodNotAllowedException;
use Symfony\Component\Routing\Exception\ResourceNotFoundException;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\RouterInterface;

/**
 * Whether an address that the fallback route took for the request's method is a controller's address for another method: `/profile/ada/edit/` is the profile
 * form's for a GET, so a POST of it is the site's 404 page, a method the page does not take, and not whatever page of the route table a pattern of it
 * matches (the profile's friendly content path, here). The route table is asked only for an address no controller takes in any method.
 *
 * A plugin's route whose plugin is not on (`PluginGate`) is no controller's: the address is the fallback's, as a request of it is (`PluginRouteGate`).
 *
 * The router is asked about every spelling of the path the route table can resolve to the same page (`spellingsOf()`): the table's patterns allow a
 * trailing slash and run on the path the old router is given (`PageHandler::toroPath()`, raw), so `POST /profile/ada/edit//` would otherwise reach the
 * profile's pattern while its form's route does not match it as written.
 */
final class ControllerAddresses
{
    /** the methods a controller's route may take (HEAD is a GET's, OPTIONS every page's) */
    private const METHODS = ['GET', 'POST', 'PUT', 'PATCH', 'DELETE'];

    /**
     * Builds the check with the router that knows the controllers' routes and the gate that says which plugins are on.
     */
    public function __construct(
        private readonly RouterInterface $router,
        private readonly PluginGate $plugins,
    )
    {
    }

    /**
     * True when a route other than the fallback takes the request's path in some method. The router's context is set from the request for the matches and
     * put back as it was afterwards, whatever happens.
     */
    public function takenByAController(Request $request): bool
    {
        $context = $this->router->getContext();
        $saved = clone $context;
        try {
            $context->fromRequest($request);
            foreach (self::METHODS as $method) {
                $context->setMethod($method);
                foreach (self::spellingsOf($request) as $path) {
                    try {
                        $match = $this->router->match($path);
                    } catch (ResourceNotFoundException | MethodNotAllowedException) {
                        continue;
                    }
                    if (($match['_route'] ?? null) === FallbackController::ROUTE) {
                        continue;
                    }
                    $plugin = $match['_idno_plugin'] ?? null;
                    if (is_string($plugin) && !$this->plugins->isEnabled($plugin)) {
                        continue;
                    }

                    return true;
                }
            }

            return false;
        } catch (\UnexpectedValueException) {
            // (a host Symfony refuses to read: no route of the site's takes it)
            return false;
        } finally {
            self::restore($context, $saved);
        }
    }

    /**
     * The paths (under the site's base URL, as the router matches them) the route table may resolve to the page a request's path names: the path Symfony
     * matched and the path the old router is given (`PageHandler::toroPath()`, less the base URL), each as written and decoded once, with runs of
     * slashes made one, and with one trailing slash more or less.
     *
     * @param  Request $request The request whose path is spelled out
     * @return list<string> The paths to give the router, without duplicates
     */
    public static function spellingsOf(Request $request): array
    {
        $base = $request->getBaseUrl();
        $toro = PageHandler::toroPath($request);
        if ($base !== '' && str_starts_with($toro, $base)) {
            $toro = substr($toro, strlen($base));
        }
        $paths = [];
        foreach ([$request->getPathInfo(), $toro] as $path) {
            foreach ([$path, rawurldecode($path)] as $spelling) {
                $spelling = '/' . ltrim(preg_replace('~/{2,}~', '/', $spelling) ?? $spelling, '/');
                $paths[] = $spelling;
                $paths[] = $spelling === '/' ? $spelling : (str_ends_with($spelling, '/') ? substr($spelling, 0, -1) : $spelling . '/');
            }
        }

        return array_values(array_unique($paths));
    }

    /**
     * Puts the router's context back to what it was before the request was read into it.
     *
     * @param RequestContext $context The router's context, which is changed
     * @param RequestContext $saved   The copy made before, whose values are written back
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
