<?php

declare(strict_types=1);

namespace IdnoPlugins\LegacyPages\Service;

use Idno\Common\Page;
use Idno\Core\Config;
use Idno\Core\PageHandler;
use Idno\Http\ControllerAddresses;
use Idno\Http\Controller\FallbackController;
use Idno\Http\Page\SitePage;
use Idno\Kernel;
use IdnoPlugins\LegacyPages\Http\LegacyController;
use IdnoPlugins\LegacyPages\Router\LegacyDispatcher;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\AutowireServiceClosure;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Gives a request to `LegacyController` when the site's route table holds a legacy page class (`Idno\Common\Page`) for its address: a page a 1.x plugin
 * registered with `addRoute()` or `hijackRoute()`. Two kinds of request are asked about:
 *
 * - one nothing else serves (the site's fallback route, the 404): the old router's choice for the path it is given (`PageHandler::choiceFor()`);
 * - one a page of the site serves (a `#[SitePage]` controller, core's or a plugin's): the choice for each spelling of the path (see `spellingsOf()`), so a
 *   legacy page registered for an address the site serves takes it, in every spelling the old router itself resolves to it, as it did in 1.x.
 *
 * A placeholder in the table (a post's permalink, a profile, a content type's form: no `Page`) is never a legacy page, and is left to the site.
 *
 * An address a controller serves (in the request's method, or in another: `ControllerAddresses`) is taken only on a plugin's explicit intent: when the
 * table's choice is an exact key that is the path, or a pattern that is the path itself, give or take an optional trailing slash and escaping
 * (`isLiteralFor()`), which is what `hijackRoute('/')` or `addRoute('/feed.xml', ...)` registers. A pattern with a wildcard (`/(.*)`, `/:id/?`) never
 * takes a controller's address; it still serves every address no controller serves.
 *
 * It runs after the router (32) and the plugin route gate (31), and before the site's own routing by the table (29). It is called only while the plugin
 * is on (a plugin's kernel listener), and does nothing when this kernel did not boot the legacy application.
 */
final class LegacyPageRouting
{
    /** The name a request handed to the old router carries as its route. */
    public const ROUTE = 'plugin_legacypages_legacy';

    /** @var \Closure(): PageHandler */
    private readonly \Closure $routes;

    /** @var \Closure(): Config */
    private readonly \Closure $config;

    /**
     * The table and the configuration are service closures: they need the legacy application, which is asked for first.
     *
     * @param \Closure(): PageHandler $routes Fetches the table of routes the old router matches against
     * @param \Closure(): Config      $config Fetches the site's configuration
     */
    public function __construct(
        #[Autowire(service: 'kernel')]
        private readonly Kernel $kernel,
        #[AutowireServiceClosure(PageHandler::class)]
        \Closure $routes,
        #[AutowireServiceClosure(Config::class)]
        \Closure $config,
        private readonly ControllerAddresses $controllers,
    )
    {
        $this->routes = $routes;
        $this->config = $config;
    }

    /**
     * Hands the request to the old router when a legacy page takes its address.
     */
    #[AsEventListener(event: KernelEvents::REQUEST, priority: 30)]
    public function onRequest(RequestEvent $event): void
    {
        if (!$event->isMainRequest() || !$this->kernel->legacyBooted()) {
            return;
        }
        $request = $event->getRequest();
        $table = (new LegacyDispatcher(($this->routes)(), ($this->config)()))->routes();
        if ($request->attributes->get('_route') === FallbackController::ROUTE) {
            $choice = PageHandler::choiceFor($table, $request);
            if ($choice === [] || !self::isLegacyPage($choice['class'])) {
                return;
            }
            if (!self::isLiteralFor($choice['pattern'], $choice['path']) && $this->controllers->takenByAController($request)) {
                return;
            }
        } else {
            $controller = $request->attributes->get('_controller');
            if ((!is_string($controller) && !is_array($controller)) || SitePage::of($controller) === null || !self::claimed($table, $request)) {
                return;
            }
        }

        $parameters = $request->attributes->get('_route_params');
        foreach (is_array($parameters) ? array_keys($parameters) : [] as $name) {
            $request->attributes->remove((string) $name);
        }
        $request->attributes->remove('_idno_plugin');
        $request->attributes->add(['_controller' => LegacyController::class, '_route' => self::ROUTE, '_route_params' => []]);
    }

    /**
     * Whether the class is a legacy page: a `Page` that a plugin registered (a placeholder is none).
     */
    public static function isLegacyPage(string $class): bool
    {
        return class_exists($class) && is_subclass_of($class, Page::class);
    }

    /**
     * Whether the old router would choose a legacy page for any spelling of the request's path, by a pattern that names that path (`isLiteralFor()`).
     *
     * @param iterable<string, mixed> $table pattern => handler
     */
    public static function claimed(iterable $table, Request $request): bool
    {
        $method = strtoupper((string) $request->server->get('REQUEST_METHOD', $request->getMethod()));
        $toro = PageHandler::toroPath($request);
        foreach (self::spellingsOf($request) as $path) {
            // (the path the router itself is given is the one its choice is recorded for, which the dispatcher reads)
            $routed = $path === $toro && $method === $request->getRealMethod()
                ? PageHandler::choiceFor($table, $request)
                : PageHandler::routedFor($table, $method, $path);
            if ($routed !== null && $routed !== [] && self::isLegacyPage($routed['class']) && self::isLiteralFor($routed['pattern'], $routed['path'])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a pattern of the table names the path itself and nothing else: the path is its exact key, or the pattern with its optional trailing slash
     * (`/?`) taken off and its escapes (`\.`) read as the characters they escape holds no other expression and is the path, give or take the one leading
     * and one trailing slash every pattern allows. An unescaped `.` is read as the dot it is meant as (`/feed.xml`), so the path must hold the dot.
     */
    public static function isLiteralFor(string|int $pattern, string $path): bool
    {
        $pattern = (string) $pattern;
        if ($pattern === $path) {
            return true;
        }
        $body = str_ends_with($pattern, '/?') ? substr($pattern, 0, -2) : $pattern;
        $literal = '';
        for ($i = 0, $length = strlen($body); $i < $length; $i++) {
            $character = $body[$i];
            if ($character === '\\') {
                $escaped = $body[++$i] ?? '';
                if ($escaped === '' || ctype_alnum($escaped)) {
                    return false; // (a class such as \d, or a dangling backslash)
                }
                $literal .= $escaped;
            } elseif (strpbrk($character, '^$|()[]{}*+?') !== false) {
                return false;
            } else {
                $literal .= $character;
            }
        }

        return preg_match('#^/?' . preg_quote($literal, '#') . '/?$#', $path) === 1;
    }

    /**
     * The paths of the request that decide who serves it. Two routers read one request: Symfony's matches its path info (the `REQUEST_URI` path without
     * the base URL, decoded once, slash runs kept), and the old router routes what `PageHandler::toroPath()` says (`PATH_INFO` where the server sets it,
     * else the raw `REQUEST_URI`). The table is keyed with the site's subdirectory in front of every pattern `addRoute()` registers, so the paths asked
     * are: the path Symfony matched with the subdirectory in front, raw and decoded once, and what the old router is given, each also with runs of
     * slashes made one (a pattern's `^/?` allows one leading slash).
     *
     * @param Request $request The request being routed
     * @return list<string> The distinct paths to look for in the table, without duplicates
     */
    public static function spellingsOf(Request $request): array
    {
        $matched = (defined('IDNO_SUBDIRECTORY') ? '/' . IDNO_SUBDIRECTORY : '') . $request->getPathInfo();
        $spellings = [$matched, rawurldecode($matched), PageHandler::toroPath($request)];
        foreach ($spellings as $path) {
            $spellings[] = preg_replace('~/{2,}~', '/', $path) ?? $path;
        }

        return array_values(array_unique($spellings));
    }
}
