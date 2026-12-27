<?php

// No strict_types here, on purpose: the routing below relies on PHP's loose type coercion,
// as the legacy router always has.

namespace IdnoPlugins\LegacyPages\Router;

use Idno\Core\Config;
use Idno\Core\PageHandler;

/**
 * Hands a request to the old router (Toro), which builds the legacy page class for the address and runs it: the page reads the superglobals and writes
 * the response itself, with `header()`, `echo` and often `exit`. Only the first kernel booted in a process can use it, because only that kernel's route
 * table is the legacy application's own.
 *
 * Toro's hooks are the ones 1.x registered: `404` draws the site's 404 page as a legacy page did, and `before_handler` refuses a signed API request on an
 * account page (credentials live there), as the site refuses one on its own account pages.
 */
final class LegacyDispatcher
{
    /** Takes the legacy route table and the site's configuration. */
    public function __construct(private PageHandler $routes, private Config $config)
    {
    }

    /**
     * The path of the site URL without a trailing slash; '' at the domain root.
     */
    public function basePath(): string
    {
        $url = $this->config->getURL();
        $path = parse_url($url, PHP_URL_PATH);
        if (substr((string) $path, -1) == '/') {
            $path = substr($path, 0, -1);
        }

        return (string) $path;
    }

    /**
     * The route table the legacy router serves: when the site is in a subdirectory, the '/' route (a plugin's `hijackRoute('/')`, which adds no
     * subdirectory) is also registered at basePath() . '/'.
     */
    public function routes(): PageHandler
    {
        $routes = $this->routes;

        $path = $this->basePath();
        if (!empty($path)) {
            if (!empty($routes['/'])) {
                $routes[$path . '/'] = $routes['/'];
            }
        }

        return $routes;
    }

    /**
     * Serves the request. May not return: legacy pages call exit.
     *
     * `$choice` is what `LegacyPageRouting` decided for this request (`PageHandler::choiceFor()`): Toro is given the one entry it chose, so the table is
     * looked up once for the request. Without one it is given the whole table.
     *
     * @param array<string, mixed>|null $choice The one route entry (with its `pattern`) chosen for this request; an empty array chooses none, so every address is a 404; null gives Toro the whole table
     */
    public function dispatch(?array $choice = null): void
    {
        // Only the first kernel booted in a process has legacy services wired to Idno::site() (see LegacyBootstrap::boot()). A dispatcher from any
        // other kernel holds an empty route table and would answer every request with a 404.
        $site = \Idno\Core\Idno::site();
        if ($site === null || $site->routes() !== $this->routes) {
            throw new \LogicException(
                'LegacyDispatcher can only serve the routes of the booted legacy application (Idno::site()->routes()); '
                . 'this one comes from a kernel that did not boot it.'
            );
        }

        $routes = $this->routes();
        if ($choice !== null) {
            $routes = $choice === [] ? [] : [$choice['pattern'] => $this->routes[$choice['pattern']]];
        }

        \ToroHook::add(
            '404', function ($params = array()) {
                http_response_code(404);

                // Take over page detection
                \Idno\Core\Idno::site()->template()->autodetectTemplateType();

                (new \Idno\Legacy\BarePage())->noContent();
            }
        );
        \ToroHook::add(
            'before_handler', function ($params = array()) {
                $site = \Idno\Core\Idno::site();
                $handler = $params['discovered_handler'] ?? null;
                if ($site->session()->isAPIRequest() && $site->routes()->isAccountPage($handler)) {
                    $site->logging()->warning('API request to an account page refused: ' . ltrim((string) $handler, '\\'));
                    $site->template()->autodetectTemplateType();
                    $site->session()->addErrorMessage($site->language()->_('Account pages are not available to API requests.'));
                    (new \Idno\Legacy\BarePage())->deniedContent();
                }
            }
        );
        \Toro::serve($routes);
    }
}
