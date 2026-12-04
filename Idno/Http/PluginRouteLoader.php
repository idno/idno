<?php

declare(strict_types=1);

namespace Idno\Http;

use Idno\Config\BootConfig;
use Idno\Http\Page\SitePage;
use Idno\Kernel\BrokenPlugins;
use Idno\Kernel\InstalledPlugins;
use Psr\Log\LoggerInterface;
use Symfony\Component\Config\Loader\Loader;
use Symfony\Component\Config\Resource\FileExistenceResource;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\AutowireServiceClosure;
use Symfony\Component\Routing\Route;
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
 * a forgotten flag would leave the page open): the address is then the legacy router's, as for a disabled plugin.
 *
 * A plugin whose routes cannot be imported (the code check that runs before the container is built instantiates every `#[Route]`, so this is
 * a safety net) has none, and the other plugins' routes are imported. What was left out, and why, is logged through the site's logger when the
 * routes are compiled (once per compiled route cache; nothing is logged when routes are compiled before the site's logger exists: the
 * installer, the upgrade). It cannot be added to `idno.broken_plugins`: routes are compiled after the container.
 */
final class PluginRouteLoader extends Loader
{
    public const TYPE = 'idno_plugins';

    /**
     * @param \Closure(): LoggerInterface $logger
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

    public function supports(mixed $resource, ?string $type = null): bool
    {
        return $type === self::TYPE;
    }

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
     * The plugin's routes, named and marked as its own, at a priority no higher than core's, less a settings or account page that forgot its flag.
     */
    private function marked(string $plugin, RouteCollection $routes): RouteCollection
    {
        foreach ($routes->all() as $name => $route) {
            $reason = self::openSettingsPage($route);
            if ($reason !== null) {
                $routes->remove($name);
                $this->warn(sprintf('The route "%s" of the plugin %s (%s) is not served: %s', $name, $plugin, self::bounded($route->getPath()), $reason));
            }
        }
        $routes->addNamePrefix('plugin_' . strtolower($plugin) . '_');
        $routes->addDefaults(['_idno_plugin' => $plugin]);
        // all() is in the order the router asks the routes: adding each again, in that order, keeps it.
        foreach ($routes->all() as $name => $route) {
            $routes->add($name, $route, min(0, $routes->getPriority($name) ?? 0));
        }

        return $routes;
    }

    /**
     * Why the route must not be served, when it is a site page under `/account` or `/admin` without the flag that keeps it closed; else null.
     */
    private static function openSettingsPage(Route $route): ?string
    {
        $controller = $route->getDefault('_controller');
        $page = is_string($controller) || is_array($controller) ? SitePage::of($controller) : null;
        if ($page === null) {
            return null;
        }
        // The path as the router accepts it: the optional leading slash, a subdirectory and the trailing slash are placeholders
        $path = (string) preg_replace('~\{(?:lead|slash)\}~', '', $route->getPath());
        $path = ltrim((string) preg_replace('~^(?:/?\{[A-Za-z_]+\})+~', '', $path), '/');
        if (preg_match('~^account(?:/|$)~i', $path) === 1 && !$page->accountPage) {
            return 'a page under /account must say accountPage in its #[SitePage].';
        }
        if (preg_match('~^admin(?:/|$)~i', $path) === 1 && !$page->settingsPage && !$page->accountPage) {
            return 'a page under /admin must say settingsPage in its #[SitePage].';
        }

        return null;
    }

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
        $text = (string) preg_replace('/[\x00-\x1f\x7f]+/', ' ', $text);

        return strlen($text) > 300 ? mb_strcut($text, 0, 297, 'UTF-8') . '...' : $text;
    }
}
