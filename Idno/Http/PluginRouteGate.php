<?php

declare(strict_types=1);

namespace Idno\Http;

use Idno\Http\Controller\FallbackController;
use Idno\Kernel\PluginGate;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Hands a request that matched a plugin's route (one with the default `_idno_plugin`, which `PluginRouteLoader` sets) to the fallback route when the
 * plugin is not on (`PluginGate`): disabled, broken, or the site's own application not running. The answer is then exactly what it would be if the
 * plugin had no route there: a page the route table holds for the address (a post's permalink, a profile) or the site's 404 page. Never a refusal of
 * its own, which would tell a visitor the plugin is installed.
 *
 * It runs just after the router (32) and before the routing by the table (`LegacyRoutedPages`, 29), which asks the table about it as about any request
 * no route took.
 */
final class PluginRouteGate
{
    /**
     * Builds the listener around the check that says whether a plugin is enabled.
     *
     * @param PluginGate $gate answers whether a plugin, by name, is switched on and running
     */
    public function __construct(private readonly PluginGate $gate)
    {
    }

    /**
     * Hands a request that matched a route of a plugin that is not enabled to the fallback, so it is answered as if the plugin had no route there. Does nothing for a core route or an enabled plugin.
     */
    #[AsEventListener(event: KernelEvents::REQUEST, priority: 31)]
    public function __invoke(RequestEvent $event): void
    {
        $request = $event->getRequest();
        $plugin = $request->attributes->get('_idno_plugin');
        if (!is_string($plugin) || $this->gate->isEnabled($plugin)) {
            return;
        }

        // What the fallback route would have matched, with none of the plugin route's parameters (its mark among them)
        $parameters = $request->attributes->get('_route_params');
        foreach (is_array($parameters) ? array_keys($parameters) : [] as $name) {
            $request->attributes->remove((string) $name);
        }
        $request->attributes->remove('_idno_plugin');
        $path = substr($request->getPathInfo(), 1);
        $request->attributes->add(['_controller' => FallbackController::class, '_route' => FallbackController::ROUTE, '_route_params' => ['path' => $path], 'path' => $path]);
    }
}
