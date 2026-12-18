<?php

/**
 * Page handler class
 *
 * @package    idno
 * @subpackage core
 */

namespace Idno\Core {

    /**
     * The site's route table: which page class answers which address pattern, which pages stay open on a private site, and
     * which are account or settings pages. Reach it with `site()->routes()`. It extends Toro, the small router the
     * legacy pages were first built on, and it can be read and changed like an array of pattern => class name.
     *
     * Registering a Page class of your own here still works but is deprecated: new pages are controllers with routes of their own.
     * `reserveForController()`, `addContentEditRoute()` and `addContentDeleteRoute()` are not deprecated.
     *
     * Patterns use the tokens `:string` (letters), `:number` (digits), `:alpha` (letters, digits, `-` and `_`) and `:id`
     * (letters, digits and `-`), for example `/photo/:id/edit`.
     */
    class PageHandler extends \Toro implements \ArrayAccess, \Iterator
    {

        private $routes = [];
        private $public_routes = [];

        /** @var array<string, bool> Page classes registered under /account/, as lower-case class names without a leading backslash */
        private $account_pages = [];

        /** @var array<string, bool> Page classes registered under /account/ or /admin/ (the settings pages), as lower-case class names without a leading backslash */
        private $settings_pages = [];

        /** @var array<string, string> The content type each pattern registered with addContentEditRoute() or addContentDeleteRoute() is for: the pattern as the table keys it => the content type's class */
        private $content_types = [];

        /** @var bool Whether the request being served asked for a post's Markdown form with the `.md` suffix */
        private static $markdown_suffix = false;

        /**
         * Whether the class a controller's page stands for (its name, which is its shell's when it has one) was registered in a table of the router (the
         * account pages, the settings pages): what was registered with the legacy router for the class keeps applying to the page
         * that replaced it, so a flag left off the attribute never opens a door the registration closed.
         *
         * @param array<string, bool> $registered lower-case class names without a leading backslash
         */
        private function anyRegistered(array $registered, \Idno\Http\Page\SitePage $page): bool
        {
            return isset($registered[strtolower(ltrim($page->name, '\\'))]);
        }

        /**
         * Is this pattern for a page under /account/? Those are the account pages: where a
         * user's password, email address, API key and access tokens are managed.
         *
         * @param  string $pattern A route pattern, as it is given to addRoute()
         * @return bool
         */
        static function isAccountPattern(string $pattern) : bool
        {
            return (bool) preg_match('#^/?account(/|$)#i', $pattern);
        }

        /**
         * Is this the class of an account page: one that was registered for a route under
         * /account/? Decided by how the page was registered, not by the address of the
         * current request.
         *
         * A page a controller serves (\Idno\Legacy\ControllerPage) is one when its #[SitePage] says so.
         *
         * @param  string|object $class
         * @return bool
         */
        function isAccountPage($class) : bool
        {
            if ($class instanceof \Idno\Legacy\ControllerPage) {
                $page = $class->context()->page();

                return $page->accountPage || $this->anyRegistered($this->account_pages, $page);
            }
            if (is_object($class)) {
                $class = get_class($class);
            }

            return is_string($class) && isset($this->account_pages[strtolower(ltrim($class, '\\'))]);
        }

        /**
         * Is this pattern for a page under /account/ or /admin/? Those are the settings pages: they hold stored secrets (keys,
         * tokens, passwords) in their forms.
         *
         * @param  string $pattern A route pattern, as it is given to addRoute()
         * @return bool
         */
        static function isSettingsPattern(string $pattern) : bool
        {
            return (bool) preg_match('#^/?(?:account|admin)(/|$)#i', $pattern);
        }

        /**
         * Was this page class registered for a route under /account/ or /admin/ (a plugin's admin page too)? Decided from how the
         * route was registered, never from the address of the request, which can be written in ways that a string comparison misses
         * (`//admin/email`, a request seen as https on a site configured for http). A page a controller serves
         * (\Idno\Legacy\ControllerPage) is one when its #[SitePage] says it is a settings page or an account page (every account
         * page is a settings page, as a route under /account/ is).
         *
         * @param  string|object $class
         * @return bool
         */
        function isSettingsPage($class) : bool
        {
            if ($class instanceof \Idno\Legacy\ControllerPage) {
                $page = $class->context()->page();

                return $page->settingsPage || $page->accountPage
                    || $this->anyRegistered($this->settings_pages, $page) || $this->anyRegistered($this->account_pages, $page);
            }
            if (is_object($class)) {
                $class = get_class($class);
            }

            return is_string($class) && isset($this->settings_pages[strtolower(ltrim($class, '\\'))]);
        }

        /**
         * Whether the path of the request being served had the `.md` suffix of a post's Markdown form (and was routed
         * without it).
         */
        public static function markdownSuffixRequested(): bool
        {
            return self::$markdown_suffix;
        }

        /**
         * The handler Toro will choose for a path: the same lookup as Toro::serve()'s.
         *
         * @param  iterable $routes pattern => handler, also readable as an array
         * @return mixed the handler, or null when no route matches
         */
        public static function handlerFor($routes, string $path)
        {
            return static::matchFor($routes, $path)['handler'] ?? null;
        }

        /**
         * Toro's lookup for a path with what it keeps of the match: the exact key first (`pattern` the key, `matches` empty), then the first
         * pattern, in order, that matches (`matches` as `preg_match()` gives them: the whole match first, an unmatched trailing group absent, an
         * unmatched middle one empty; named groups, which Toro would pass by name, are not used by any registered pattern and arrive positionally). The ONE implementation of the lookup: `handlerFor()` and `routedFor()` read it.
         *
         * @param  iterable $routes pattern => handler, also readable as an array
         * @return array{handler: mixed, pattern: string|int, matches: array}|null
         */
        private static function matchFor($routes, string $path): ?array
        {
            if (isset($routes[$path])) {
                return ['handler' => $routes[$path], 'pattern' => $path, 'matches' => []];
            }
            // (Toro replaces its own three tokens in a pattern once more)
            $tokens = [':string' => '([a-zA-Z]+)', ':number' => '([0-9]+)', ':alpha' => '([a-zA-Z0-9-_]+)'];
            foreach ($routes as $pattern => $handler) {
                if (preg_match('#^/?' . strtr((string) $pattern, $tokens) . '/?$#', $path, $matches)) {
                    return ['handler' => $handler, 'pattern' => $pattern, 'matches' => $matches];
                }
            }

            return null;
        }

        /**
         * What the legacy router will do with a request: its choice for the path (`matchFor()`), the arguments it calls the page with (the captured
         * groups less the whole match, positional; none for an exact key), and, for a GET or HEAD (`$method` is the REAL method, as Toro reads
         * `REQUEST_METHOD`), the `.md` rule: the path as given matched a `MarkdownPermalink` page (`markdown` true, routed as given), or matched
         * nothing and the path without the suffix routes to one (that route, `markdown` true, `path` the path without the suffix). Pure over its arguments.
         *
         * @param  iterable $routes pattern => handler, also readable as an array
         * @return array{class: string, pattern: string|int, arguments: list<string>, markdown: bool, path: string}|null null when nothing matches
         */
        public static function routedFor($routes, string $method, string $path): ?array
        {
            $reads = in_array(strtoupper($method), ['GET', 'HEAD'], true);
            $stripped = $reads ? \Idno\Markdown\MarkdownRequest::pathWithoutSuffix($path) : null;
            $hasMarkdown = static function ($handler): bool {
                return is_string($handler) && is_a($handler, \Idno\Common\MarkdownPermalink::class, true);
            };

            $match = static::matchFor($routes, $path);
            $markdown = false;
            if ($match !== null) {
                $markdown = $stripped !== null && $hasMarkdown($match['handler']);
            } elseif ($stripped !== null) {
                $match = static::matchFor($routes, $stripped);
                if ($match === null || !$hasMarkdown($match['handler'])) {
                    return null;
                }
                $markdown = true;
                $path = $stripped;
            }
            if ($match === null) {
                return null;
            }

            // (Toro serves the 404 for a matching route whose handler is false in PHP, and tries no later pattern)
            $handler = $match['handler'];
            if (!$handler) {
                return null;
            }

            return [
                'class' => is_string($handler) ? ltrim($handler, '\\') : '(not a class name)',
                'pattern' => $match['pattern'],
                'arguments' => array_values(array_slice($match['matches'], 1)),
                'markdown' => $markdown,
                'path' => $path,
            ];
        }

        /**
         * The path Toro::serve() routes, from the three server values it reads, in its order: PATH_INFO, else ORIG_PATH_INFO unless it is
         * `/index.php`, else REQUEST_URI up to the first `?` after its first byte; `/` when none has a value.
         *
         * @param mixed $pathInfo
         * @param mixed $origPathInfo
         * @param mixed $requestUri
         * @return mixed the path (a string for any server value a SAPI gives)
         */
        private static function pathFrom($pathInfo, $origPathInfo, $requestUri)
        {
            $path = '/';
            if (!empty($pathInfo)) {
                $path = $pathInfo;
            } else if (!empty($origPathInfo) && $origPathInfo !== '/index.php') {
                $path = $origPathInfo;
            } else if (!empty($requestUri)) {
                $path = (strpos($requestUri, '?') > 0) ? strstr($requestUri, '?', true) : $requestUri;
            }

            return $path;
        }

        /**
         * The path the legacy router routes for a request, read from the request's server bag as Toro::serve() reads the
         * superglobals: the path as the server gave it (percent-encoded, with the site's subdirectory and any doubled slash),
         * which is what the registered patterns are matched against. (Once Symfony's `Request::getPathInfo()` has been called, the server bag's
         * `REQUEST_URI` is the path-only form: an absolute-form target and a fragment are taken off, which Toro, reading the superglobal, may
         * still see; `spellingsOf()` calls it first, so every spelling is of the normalised address.)
         */
        public static function toroPath(\Symfony\Component\HttpFoundation\Request $request): string
        {
            return (string) static::pathFrom(
                $request->server->get('PATH_INFO'),
                $request->server->get('ORIG_PATH_INFO'),
                $request->server->get('REQUEST_URI')
            );
        }

        /**
         * The page class the legacy router serves a path with: the handler `handlerFor()` finds, as a class name without a leading
         * backslash, or null when no route matches. A handler that is no class name (Toro also calls a callable) is named
         * `(not a class name)`, which is no page a controller replaces.
         *
         * @param  iterable $routes pattern => handler, also readable as an array
         * @return string|null
         */
        public static function chosenFor($routes, string $path): ?string
        {
            $handler = static::handlerFor($routes, $path);
            if ($handler === null || $handler === '') {
                return null;
            }

            return is_string($handler) ? ltrim($handler, '\\') : '(not a class name)';
        }

        /**
         * The paths of the request that decide who serves it, for the legacy router to be asked about. Two routers read one request: Symfony's matches
         * `rawurldecode($request->getPathInfo())` (the `REQUEST_URI` path, an absolute-form target and a fragment taken off by
         * `Request::prepareRequestUri()`, without the BASE URL, the script's name `/index.php` or `/blog/index.php`, decoded once, never with slash
         * runs collapsed), and the legacy router (Toro) routes what `toroPath()` says (`PATH_INFO` where the server sets it, decoded by the built-in
         * server, split off by Apache's rewrite, unset under nginx's shipped configuration; else the raw `REQUEST_URI`). The table is keyed with the site's
         * subdirectory in front of every pattern `addRoute()` registers, so the paths asked are: the path Symfony matched (the path info with the
         * subdirectory in front: never the base URL) raw and decoded once, and what the legacy router is given (`toroPath()`, as it is: a server's
         * `PATH_INFO` is decoded already), each with runs of slashes made one (a pattern's `^/?` allows one leading slash). The request's own
         * `REQUEST_URI` is not asked: the path info is that, less the base URL, which no pattern holds.
         *
         * @return list<string>
         */
        public static function spellingsOf(\Symfony\Component\HttpFoundation\Request $request): array
        {
            $matched = (defined('IDNO_SUBDIRECTORY') ? '/' . IDNO_SUBDIRECTORY : '') . $request->getPathInfo();
            $spellings = [$matched, rawurldecode($matched), static::toroPath($request)];
            foreach ($spellings as $path) {
                $spellings[] = preg_replace('~/{2,}~', '/', $path) ?? $path;
            }

            return array_values(array_unique($spellings));
        }

        /**
         * The pages the legacy router would choose for this request, under every spelling of its path (`spellingsOf()`), by its own lookup
         * (`handlerFor()`: the exact key first, then the patterns in registration order, Toro's algorithm over the whole table, pinned by
         * `RouteLookupTest`): each as a class name (see `chosenFor()`) with whether it serves the request as the Markdown form of a permalink
         * (`routeMarkdownSuffix()`: for a GET or HEAD whose path ends in `.md`, the path as given matches a route whose page is a `MarkdownPermalink`, or
         * matches none and without the suffix it does).
         *
         * The table is what it was before any page moved to a controller (core registered the page's pattern where it always did, with a placeholder
         * for the class: `\Idno\Legacy\ControllerRoute`), so the answer is what the legacy router has always answered, whoever registered the pattern
         * and whenever: a plugin's `addRoute()` of the identical pattern, `hijackRoute()`, an exact key, a pattern registered before core's.
         *
         * @param  iterable $routes pattern => handler, also readable as an array
         * @return list<array{class: string, markdown: bool}>
         */
        public static function claimsOf($routes, \Symfony\Component\HttpFoundation\Request $request): array
        {
            $method = strtoupper((string) $request->server->get('REQUEST_METHOD', $request->getMethod()));
            $toro = static::toroPath($request);
            $claims = [];
            foreach (static::spellingsOf($request) as $path) {
                // (the path the router itself is given is the one its choice is recorded for: asked once for the request, whoever asks first)
                $routed = $path === $toro && $method === $request->getRealMethod()
                    ? static::choiceFor($routes, $request)
                    : static::routedFor($routes, $method, $path);
                if ($routed !== null && $routed !== []) {
                    $claims[$routed['class'] . '|' . (int) $routed['markdown']] = ['class' => $routed['class'], 'markdown' => $routed['markdown']];
                }
            }

            return array_values($claims);
        }

        /**
         * What the legacy router will do with the request being served (`routedFor()` for the path it is given, `toroPath()`, and the real method), asked of the
         * table ONCE for the request: the answer is kept on the request (`_idno_legacy_choice`, with what it was asked in `_idno_legacy_subject`), so the
         * listeners that need it and the dispatcher that serves a legacy page share one lookup. Kept only for a table that is an object (the site's); `[]`
         * when the router has no page for it.
         *
         * @param  iterable $routes pattern => handler, also readable as an array
         * @return array{}|array{class: string, pattern: string|int, arguments: list<string>, markdown: bool, path: string}
         */
        public static function choiceFor($routes, \Symfony\Component\HttpFoundation\Request $request): array
        {
            $subject = [is_object($routes) ? spl_object_id($routes) : null, $request->getRealMethod(), static::toroPath($request)];
            if ($subject[0] !== null && $request->attributes->get('_idno_legacy_subject') === $subject) {
                return (array) $request->attributes->get('_idno_legacy_choice');
            }
            $choice = static::routedFor($routes, $subject[1], $subject[2]) ?? [];
            if ($subject[0] !== null) {
                $request->attributes->set('_idno_legacy_subject', $subject);
                $request->attributes->set('_idno_legacy_choice', $choice);
            }

            return $choice;
        }

        /**
         * The choice `choiceFor()` recorded on the request for this table, when it is still the router's for the request's method and path; null when none was
         * recorded (the router is then asked as it always was).
         *
         * @return array{}|array{class: string, pattern: string|int, arguments: list<string>, markdown: bool, path: string}|null
         */
        public static function recordedChoice($routes, \Symfony\Component\HttpFoundation\Request $request): ?array
        {
            $subject = [is_object($routes) ? spl_object_id($routes) : null, $request->getRealMethod(), static::toroPath($request)];

            return $subject[0] !== null && $request->attributes->get('_idno_legacy_subject') === $subject ? (array) $request->attributes->get('_idno_legacy_choice') : null;
        }

        /**
         * A GET or HEAD request for `<permalink>.md` is routed as a request for `<permalink>`, and remembered as one that
         * asked for Markdown, when the path as given matches no route and the path without the suffix is served by a page
         * that has a Markdown form (a \Idno\Common\MarkdownPermalink). A path ending in `.md` that a permalink page's route
         * matches as given (one that takes anything after the id) is remembered the same way and routed as it is. Any
         * other path is left exactly as it is, and is not a request for Markdown.
         */
        protected static function routeMarkdownSuffix($routes): void
        {
            self::$markdown_suffix = false;
            if (!in_array(strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? '')), ['GET', 'HEAD'], true)) {
                return;
            }

            // The path Toro::serve() will route
            $path = static::pathFrom($_SERVER['PATH_INFO'] ?? null, $_SERVER['ORIG_PATH_INFO'] ?? null, $_SERVER['REQUEST_URI'] ?? null);
            if (!is_string($path)) {
                return;
            }

            // (a path without the suffix is no Markdown request: the table is not asked, Toro asks it once)
            if (\Idno\Markdown\MarkdownRequest::pathWithoutSuffix($path) === null) {
                return;
            }

            $routed = static::routedFor($routes, (string) ($_SERVER['REQUEST_METHOD'] ?? ''), $path);
            if ($routed !== null && $routed['markdown']) {
                self::$markdown_suffix = true;
                if ($routed['path'] !== $path) {
                    // Toro reads PATH_INFO first
                    $_SERVER['PATH_INFO'] = $routed['path'];
                }
            }
        }

        /**
         * Serve the current request. An API request (one authenticated by an API signature
         * or an access token rather than by a browser session) is refused on account pages,
         * so that an API key or token is not enough to take the account over.
         *
         * @param array $routes
         */
        public static function serve($routes)
        {
            static::routeMarkdownSuffix($routes);
            static::beginStatelessRequestIfTheShellTakesNoFormToken($routes);

            static::hook(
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

            parent::serve($routes);
        }

        /**
         * A request the router is about to serve with a kept shell whose controller action takes state-changing requests without the form token
         * (`#[SitePage(formTokenReplacedBy: ...)]`) is made nobody's, ONCE, before the router builds the page (so `page/ready` never sees the session's user), as
         * the controller's path does; GET, HEAD and OPTIONS keep the browser's user. The page is the one Toro will choose (`handlerFor()` is Toro's lookup).
         * A shell built for any other purpose (`getRoute()`, a `new`) changes nothing.
         *
         * @param array $routes
         */
        private static function beginStatelessRequestIfTheShellTakesNoFormToken($routes): void
        {
            $handler = static::handlerFor($routes, (string) static::pathFrom($_SERVER['PATH_INFO'] ?? null, $_SERVER['ORIG_PATH_INFO'] ?? null, $_SERVER['REQUEST_URI'] ?? null));
            if (is_string($handler) && is_subclass_of($handler, \Idno\Legacy\PageShell::class) && $handler::takesNoFormToken(strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')))) {
                \Idno\Core\Idno::site()->session()->beginStatelessRequest();
            }
        }

        /**
         * The tokens a pattern may contain and the expressions they stand for.
         *
         * @return array<string, string> token => regular expression with one capturing group
         */
        function routeTokens()
        {
            return array(
                ':string' => '([a-zA-Z]+)',
                ':number' => '([0-9]+)',
                ':alpha'  => '([a-zA-Z0-9-_]+)',
                ':id'     => '([A-Za-z0-9\-]+)'
            );
        }

        /**
         * Registers a page handler for a given pattern, using Toro
         * page handling syntax
         *
         * @param string $pattern The pattern to match
         * @param string $handler The name of the Page class that will serve this route
         * @param bool   $public  If set to true, this page is always public, even on non-public sites
         *
         * A handler class that does not exist is not registered: the failure is logged and the route is not added. A route added
         * for the same key as an earlier one replaces it. A pattern under /account/ or /admin/ also marks the page as an account
         * or settings page, whatever address the request later arrives at.
         *
         * @deprecated For a Page class of your own: write a controller instead. Registering
         *             \Idno\Pages\Entity\View as a content type's permalink is the one use that stays.
         */
        function addRoute(string $pattern, string $handler, bool $public = false)
        {
            if (static::isAccountPattern($pattern) && class_exists($handler)) {
                $this->account_pages[strtolower(ltrim($handler, '\\'))] = true;
            }
            if (static::isSettingsPattern($pattern) && class_exists($handler)) {
                $this->settings_pages[strtolower(ltrim($handler, '\\'))] = true;
            }
            $pattern = $this->keyOf($pattern);
            if (class_exists($handler)) {
                $this->routes[$pattern] = $handler;
                if ($public == true) {
                    $this->public_routes[] = $handler;
                }
            } else {
                \Idno\Core\Idno::site()->logging()->error("Could not add $pattern. $handler not found");
            }
        }

        /**
         * Registers the address of a content type's form (a new post's and a stored post's) for the site's own form page. It is `addRoute()`, and records
         * which content type the pattern is for, which the page reads from the pattern the router matched (`contentTypeForPattern()`). A content type that
         * does not register its addresses this way keeps whatever page its plugin registers for them.
         *
         * @param string $pattern          The pattern to match, as addRoute() takes it
         * @param string $contentTypeClass The class of the content type (a subclass of \Idno\Common\ContentType)
         */
        function addContentEditRoute(string $pattern, string $contentTypeClass)
        {
            $this->addContentRoute($pattern, \Idno\Legacy\Placeholder\ContentEdit::class, $contentTypeClass);
        }

        /**
         * Registers the address that deletes a content type's post for the site's own delete page (see addContentEditRoute()).
         *
         * @param string $pattern          The pattern to match, as addRoute() takes it
         * @param string $contentTypeClass The class of the content type (a subclass of \Idno\Common\ContentType)
         */
        function addContentDeleteRoute(string $pattern, string $contentTypeClass)
        {
            $this->addContentRoute($pattern, \Idno\Legacy\Placeholder\ContentDelete::class, $contentTypeClass);
        }

        private function addContentRoute(string $pattern, string $placeholder, string $contentTypeClass)
        {
            if (!is_a($contentTypeClass, \Idno\Common\ContentType::class, true)) {
                \Idno\Core\Idno::site()->logging()->error("Could not add $pattern. $contentTypeClass is no content type");

                return;
            }
            $this->addRoute($pattern, $placeholder);
            $key = $this->keyOf($pattern);
            if (isset($this->routes[$key]) && $this->routes[$key] === $placeholder) {
                $this->content_types[$key] = ltrim($contentTypeClass, '\\');
            }
        }

        /**
         * The content type a pattern was registered for with addContentEditRoute() or addContentDeleteRoute(), the pattern as the router's table keys it (what it matched); null for
         * any other pattern.
         */
        function contentTypeForPattern(string $pattern): ?string
        {
            return $this->content_types[$pattern] ?? null;
        }

        /**
         * The key a pattern given to addRoute() has in the table: under the site's subdirectory, with the route tokens replaced.
         */
        private function keyOf(string $pattern): string
        {
            if (defined('IDNO_SUBDIRECTORY')) {
                if (substr($pattern, 0, 1) != '/') {
                    $pattern = '/' . $pattern;
                }
                $pattern = '/' . IDNO_SUBDIRECTORY . $pattern;
            }

            return strtr($pattern, $this->routeTokens());
        }

        /**
         * Registers a page handler for a given pattern, using Toro
         * page handling syntax - and ensures it will be handled first
         *
         * @param string $pattern The pattern to match
         * @param string $handler The name of the Page class that will serve this route
         * @param bool   $public  If set to true, this page is always public, even on non-public sites
         *
         * Unlike addRoute() it does not add the site's subdirectory to the pattern, and a handler class that does not exist is
         * skipped without a message. The public flag, when set, is recorded under the pattern rather than appended to the list
         * addPublicRoute() keeps, which is an inconsistency that leaves the earlier entry for that pattern in place.
         *
         * @deprecated Write a controller and call reserveForController() instead.
         */
        function hijackRoute(string $pattern, string $handler, bool $public = false)
        {
            if (static::isAccountPattern($pattern) && class_exists($handler)) {
                $this->account_pages[strtolower(ltrim($handler, '\\'))] = true;
            }
            if (static::isSettingsPattern($pattern) && class_exists($handler)) {
                $this->settings_pages[strtolower(ltrim($handler, '\\'))] = true;
            }
            $pattern = strtr($pattern, $this->routeTokens());
            if (class_exists($handler)) {
                unset($this->routes[$pattern]);
                unset($this->public_routes[$pattern]);
                $this->routes = array($pattern => $handler) + $this->routes;
                if ($public == true) {
                    $this->public_routes = array($pattern => $handler) + $this->public_routes;
                }
            }
        }

        /**
         * Reserves an address for a plugin's controller (a `#[Route]` of the plugin's `Http/` folder) where the table has a page of its own for it, so
         * that the legacy router's choice for the address is the controller's: the pattern's page class becomes the placeholder
         * `\Idno\Legacy\ControllerRoute` IN PLACE when the table has the key (core's profile page at `/actor/...`), or the pattern is added IN FRONT of
         * every other with it when it does not (so a broader pattern registered earlier does not take it). Call it from `Main::registerPages()`: it runs
         * only for a loaded plugin, so a disabled plugin reserves nothing and the table's page answers. A component core builds after the plugins
         * (`Account`, `Admin`, `Webfinger`, `Webmention`, `WebSub`) registers its own patterns afterwards and replaces a reservation of the same key.
         *
         * @param string $pattern The pattern, as addRoute() takes it
         */
        function reserveForController(string $pattern): void
        {
            $key = $this->keyOf($pattern);
            if (array_key_exists($key, $this->routes)) {
                $this->routes[$key] = \Idno\Legacy\ControllerRoute::class;

                return;
            }
            $this->routes = [$key => \Idno\Legacy\ControllerRoute::class] + $this->routes;
        }

        /**
         * Marks a page handler class as offering public content even on walled garden sites. A class that does not exist is
         * ignored.
         *
         * @param string $class
         */
        function addPublicRoute(string $class)
        {
            if (class_exists($class)) {
                $this->public_routes[] = $class;
            }
        }

        /**
         * Returns the page classes that stay open on a private (walled garden) site.
         *
         * @return array
         */
        function getPublicRoute()
        {
            if (!empty($this->public_routes)) {
                return $this->public_routes;
            }

            return array();
        }

        /**
         * Does the specified page handler class represent a public page, even on walled gardens? Takes a class name or the
         * page itself; a page a controller serves (\Idno\Legacy\ControllerPage) is public when its #[SitePage] says so.
         *
         * @param  string|object $class
         * @return bool
         */
        function isRoutePublic(string|object $class) : bool
        {
            if ($class instanceof \Idno\Legacy\ControllerPage) {
                $page = $class->context()->page();
                return $page->publicOnPrivateSite || $this->isRoutePublic($page->name);
            }
            if (is_object($class)) {
                $class = get_class($class);
            }
            if (!empty($class)) {
                if (in_array($class, $this->getPublicRoute())) {
                    return true;
                }
                if ($class[0] != "\\") {
                    $class = "\\" . $class;
                    if (in_array($class, $this->getPublicRoute())) {
                        return true;
                    }
                }
            }

            return false;
        }

        /**
         * Retrieves an instantiated version of the page handler class responsible for
         * a particular page (if any). May also be a whole URL. The first pattern in the table that matches wins, and the
         * page's `arguments` are set to what its pattern captured. Returns false when nothing matches or the handler is no page.
         *
         * @param  string $path_info The path, including the initial /, or the URL
         * @return bool|\Idno\Common\Page
         */
        function getRoute(string $path_info)
        {
            $path_info = parse_url($path_info, PHP_URL_PATH);
            if ($q = strpos($path_info, '?')) {
                $path_info = substr($path_info, 0, $q);
            }
            $discovered_handler = false;
            $matches = array();
            foreach ($this->routes as $pattern => $handler_name) {
                $pattern = strtr($pattern, $this->routeTokens());
                if (preg_match('#^/?' . $pattern . '/?$#', $path_info, $matches)) {
                    $discovered_handler = $handler_name;
                    $regex_matches = $matches;
                    break;
                }
            }
            if (class_exists($discovered_handler)) {
                $page = new $discovered_handler();
                if ($page instanceof \Idno\Common\Page) {
                    unset($matches[0]);
                    $page->arguments = array_values($matches);

                    return $page;
                }
            }

            return false;
        }

        /**
         * Adds a hook. Maps to ToroHook::add
         *
         * @see ToroHook
         *
         * @param string   $hookName Name of hook
         * @param callable $callable
         */
        static function hook(string $hookName, callable $callable)
        {
            \ToroHook::add($hookName, $callable);
        }

        // ArrayAccess & Iterator interfaces ////////
        // These read and write the route table itself: pattern => page class name, in the order the router tries them.

        public function offsetExists($offset): bool
        {
            return isset($this->routes[$offset]);
        }

        public function offsetGet($offset): mixed
        {
            return isset($this->routes[$offset]) ? $this->routes[$offset] : null;
        }

        public function offsetSet($offset, $value): void
        {
            if (is_null($offset)) {
                $this->routes[] = $value;
            } else {
                $this->routes[$offset] = $value;
            }
        }

        public function offsetUnset($offset): void
        {
            unset($this->routes[$offset]);
        }

        function rewind(): void
        {
            reset($this->routes);
        }

        function current(): mixed
        {
            return current($this->routes);
        }

        function key(): mixed
        {
            return key($this->routes);
        }

        function next(): void
        {
            next($this->routes);
        }

        function valid(): bool
        {
            return key($this->routes) !== null;
        }

        //////////////////////////////////////////////

    }

}

