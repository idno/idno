<?php

declare(strict_types=1);

namespace Idno\Http;

use Idno\Config\BootConfig;
use Idno\Http\Page\LogText;
use Idno\Http\Page\SitePage;
use Idno\Kernel\BrokenPlugins;
use Idno\Kernel\InstalledPlugins;
use Idno\Kernel\PluginRouteCheck;
use Psr\Log\LoggerInterface;
use Symfony\Component\Config\Loader\Loader;
use Symfony\Component\Config\Resource\FileExistenceResource;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\AutowireServiceClosure;
use Symfony\Component\Routing\RouteCollection;

/**
 * The routes of the installed plugins' controllers: config/routes.php imports them, after core's, as the resource type `idno_plugins`.
 *
 * For each installed plugin (`InstalledPlugins::discover()`, from the boot configuration) whose code loaded and whose services could be wired (it is not
 * one of the `BrokenPlugins`), the attribute routes of its `Http/` folder, each route:
 *
 * - named `plugin_<name in lower case>_<the name the attribute gives>`, so that no plugin route replaces a core route or another plugin's;
 * - marked with the default `_idno_plugin` (the plugin's name), which `PluginRouteGate` reads to answer as the legacy router does while the
 *   plugin is not enabled (a plugin cannot set or remove the mark: the loader's value replaces any the attribute gives);
 * - at a priority no higher than 0, so that a plugin route is never matched before a core route that takes the same request: core's routes
 *   are imported first, and among routes of one priority the first one added wins.
 *
 * A route of a site page under `/account` whose `#[SitePage]` does not say `accountPage`, or under `/admin` that says neither `settingsPage` nor
 * `accountPage`, is left out (the flags keep such a page closed to signed API requests and its secrets out of its Markdown and script forms;
 * a forgotten flag would leave the page open), and so is a route under either whose controller is no site page at all (the refusal of
 * signed API requests is the site page lifecycle's): the address is then the legacy router's, as for a disabled plugin.
 *
 * A plugin whose routes cannot be imported, or one of whose routes cannot be served (`PluginRouteCheck`: Symfony would fail to compile the
 * site's routes, on every page) has none, and the other plugins' routes are imported. The code check that runs before the container is built
 * instantiates and checks every `#[Route]` alone, and leaves such a plugin out with the reason on the plugins page, so this is a safety net
 * (for a route that only a class's prefix makes wrong, say). What was left out, and why, is logged through the site's logger when the
 * routes are compiled (once per compiled route cache; nothing is logged when routes are compiled before the site's logger exists: the
 * installer, the upgrade). It cannot be added to `idno.broken_plugins`: routes are compiled after the container.
 */
final class PluginRouteLoader extends Loader
{
    public const TYPE = 'idno_plugins';

    /**
     * Takes the project directory, the boot configuration, the list of broken plugins and the site's logger.
     *
     * @param \Closure(): LoggerInterface $logger The site's logger, fetched when something is logged: it exists only once the legacy application has booted
     */
    public function __construct(
        #[Autowire(param: 'kernel.project_dir')]
        private readonly string $projectDir,
        private readonly BootConfig $boot,
        private readonly BrokenPlugins $brokenPlugins,
        #[AutowireServiceClosure(LoggerInterface::class)]
        private readonly \Closure $logger,
    )
    {
        parent::__construct();
    }

    /**
     * Whether this loader handles the resource type: only `idno_plugins`.
     */
    public function supports(mixed $resource, ?string $type = null): bool
    {
        return $type === self::TYPE;
    }

    /**
     * Collects the attribute routes of every installed plugin's `Http/` folder, named and marked as that plugin's. A plugin that is broken, or whose routes cannot be imported, adds none, and the reason is logged.
     */
    public function load(mixed $resource, ?string $type = null): RouteCollection
    {
        $collection = new RouteCollection();
        foreach (InstalledPlugins::discover($this->projectDir, $this->boot) as $plugin) {
            $directory = $plugin->directory . '/Http';
            // A folder created or removed later invalidates the compiled routes in debug mode.
            $collection->addResource(new FileExistenceResource($directory));
            if ($this->brokenPlugins->has($plugin->name) || !is_dir($directory)) {
                continue;
            }
            try {
                $routes = $this->import($directory, 'attribute');
                if ($routes instanceof RouteCollection) {
                    self::check($routes);
                }
            } catch (\Throwable $e) {
                $this->warn(sprintf('The routes of the plugin %s could not be loaded, so it has none: %s', $plugin->name, self::bounded($e->getMessage())));
                continue;
            }
            if ($routes instanceof RouteCollection) {
                $collection->addCollection($this->marked($plugin->name, $routes));
            }
        }

        return $collection;
    }

    /**
     * Throws when one of the routes cannot be served (`PluginRouteCheck`): the code check looked at each attribute alone, and a class's
     * prefix can make a route that cannot (its placeholder used again in the method's path).
     */
    private static function check(RouteCollection $routes): void
    {
        foreach ($routes->all() as $name => $route) {
            $reason = PluginRouteCheck::reason($route);
            if ($reason !== null) {
                throw new \InvalidArgumentException(sprintf('the route "%s" (%s) cannot be served: %s', $name, $route->getPath(), $reason));
            }
        }
    }

    /**
     * The plugin's routes, named and marked as its own, at a priority no higher than core's, less a settings or account page that forgot its flag.
     */
    private function marked(string $plugin, RouteCollection $routes): RouteCollection
    {
        foreach ($routes->all() as $name => $route) {
            $missing = SitePage::missingFlagOf($route);
            if ($missing !== null) {
                $routes->remove($name);
                $this->warn(sprintf('The route "%s" of the plugin %s (%s) is not served: it is a site page %s in its #[SitePage].', $name, $plugin, self::bounded($route->getPath()), $missing));
                continue;
            }
            $controller = $route->getDefault('_controller');
            $area = SitePage::closedAreaOf($route);
            if ($area !== null && (!(is_string($controller) || is_array($controller)) || SitePage::of($controller) === null)) {
                $routes->remove($name);
                $this->warn(sprintf('The route "%s" of the plugin %s (%s) is not served: it is under /%s and its controller has no #[SitePage].', $name, $plugin, self::bounded($route->getPath()), $area));
            }
        }
        $routes->addNamePrefix('plugin_' . strtolower($plugin) . '_');
        $routes->addDefaults([PluginRouteCheck::MARK => $plugin]);
        // all() is in the order the router asks the routes: adding each again, in that order, keeps it.
        foreach ($routes->all() as $name => $route) {
            $routes->add($name, $route, min(0, $routes->getPriority($name) ?? 0));
        }

        return $routes;
    }

    /**
     * Logs a warning through the site's logger, or does nothing when the logger does not exist yet.
     */
    private function warn(string $message): void
    {
        try {
            ($this->logger)()->warning($message);
        } catch (\LogicException) {
            // The routes are being compiled before the site's logger exists (the installer, the upgrade): nothing to log to.
        }
    }

    /** A message for the log: control characters replaced, at most 300 bytes. */
    private static function bounded(string $text): string
    {
        $text = LogText::plain($text);

        return strlen($text) > 300 ? mb_strcut($text, 0, 297, 'UTF-8') . '...' : $text;
    }
}
