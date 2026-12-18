<?php

declare(strict_types=1);

namespace Idno\Http;

use Idno\Kernel\PluginGate;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Hands a request that matched a plugin's route (one with the default `_idno_plugin`, which `PluginRouteLoader` sets) to the legacy router when
 * the plugin is not on (`PluginGate`): disabled, broken, or the site's own application not running. The answer is then exactly what it would be if
 * the plugin had no route there: the legacy router's page for the address (another plugin's legacy page, a core page a routed action serves) or the
 * site's 404 page. Never a refusal of its own, which would tell a visitor the plugin is installed.
 *
 * The hand-back is the one `LegacyRouteOverride` makes: `_controller` is the legacy catch-all's, `_route` is `idno_legacy` and the route's parameters
 * are replaced by the catch-all's `path`. It runs just after the router (32) and before `LegacyRouteOverride` (30), which then leaves the request
 * alone (it acts only on site pages), and `LegacyRoutedPages` (29), which asks the legacy table about it as about any request the catch-all matched.
 */
final class PluginRouteGate
{
    /**
     * @param string $legacyController the legacy catch-all's controller (config/services.php names it)
     */
    public function __construct(private readonly PluginGate $gate, private readonly string $legacyController)
    {
    }

    /**
     * Hands a request that matched a route of a plugin that is not enabled back to the legacy router, so it is answered as if the plugin had no route there. Does nothing for a core route or an enabled plugin.
     */
    #[AsEventListener(event: KernelEvents::REQUEST, priority: 31)]
    public function __invoke(RequestEvent $event): void
    {
        $request = $event->getRequest();
        $plugin = $request->attributes->get('_idno_plugin');
        if (!is_string($plugin) || $this->gate->isEnabled($plugin)) {
            return;
        }

        // What the catch-all route would have matched, with none of the plugin route's parameters (its mark among them)
        $parameters = $request->attributes->get('_route_params');
        foreach (is_array($parameters) ? array_keys($parameters) : [] as $name) {
            $request->attributes->remove((string) $name);
        }
        $request->attributes->remove('_idno_plugin');
        $path = substr($request->getPathInfo(), 1);
        $request->attributes->add(['_controller' => $this->legacyController, '_route' => 'idno_legacy', '_route_params' => ['path' => $path], 'path' => $path]);
    }
}
