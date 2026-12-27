<?php

/**
 * Page handler class
 *
 * @package    idno
 * @subpackage core
 */

namespace Idno\Core {

    /**
     * The site's route table, for the addresses the site decides at run time: which class answers which address pattern, which pages stay open on a
     * private site, and which are account or settings pages. Reach it with `site()->routes()`; it can be read and changed like an array of
     * pattern => class name. A content type registers its permalink (`addRoute($pattern, \Idno\Pages\Entity\View::class)`) and its form
     * (`addContentEditRoute()`, `addContentDeleteRoute()`) here; the class it names says which controller action serves the address
     * (`Idno\Legacy\LegacyRoutedPages`). Every other page is a controller with routes of its own.
     *
     * A Page class registered here (a plugin written for Idno 1.x) is served only while the Legacy pages plugin is on; otherwise its address is the
     * site's 404 page.
     *
     * Patterns use the tokens `:string` (letters), `:number` (digits), `:alpha` (letters, digits, `-` and `_`) and `:id`
     * (letters, digits and `-`), for example `/photo/:id/edit`.
     */
    class PageHandler implements \ArrayAccess, \Iterator
    {

        private $routes = [];
        private $public_routes = [];

        /** @var array<string, bool> Page classes registered under /account/, as lower-case class names without a leading backslash */
        private $account_pages = [];

        /** @var array<string, bool> Page classes registered under /account/ or /admin/ (the settings pages), as lower-case class names without a leading backslash */
        private $settings_pages = [];

        /** @var array<string, string> The content type each pattern registered with addContentEditRoute() or addContentDeleteRoute() is for: the pattern as the table keys it => the content type's class */
        private $content_types = [];

        /**
         * Whether the class a controller's page stands for (its name) was registered in a table of the router (the
         * account pages, the settings pages): what was registered with the legacy router for the class keeps applying to the page
         * that replaced it, so a flag left off the attribute never opens a door the registration closed.
         *
         * @param array<string, bool> $registered lower-case class names without a leading backslash
         * @param \Idno\Http\Page\SitePage $page The page a controller serves, which carries the class name it stands for
         *
         * @return bool True when the page's class name is in $registered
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
         *
         * @return bool True when the pattern is /account or a path under it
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
         * @param  string|object $class A page class name, or the page itself
         *
         * @return bool True when the page is an account page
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
         *
         * @return bool True when the pattern is /account or /admin or a path under either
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
         * @param  string|object $class A page class name, or the page itself
         *
         * @return bool True when the page is a settings page or an account page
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
         * Toro's lookup for a path with what it keeps of the match: the exact key first (`pattern` the key, `matches` empty), then the first
         * pattern, in order, that matches (`matches` as `preg_match()` gives them: the whole match first, an unmatched trailing group absent, an
         * unmatched middle one empty; named groups are not used by any registered pattern and arrive positionally). The ONE implementation of the lookup: `routedFor()` reads it.
         *
         * @param  iterable $routes pattern => handler, also readable as an array
         * @param  string   $path   The request path to look up
         * @return array{handler: mixed, pattern: string|int, matches: array}|null The handler, the pattern that matched and its matches; null when no pattern matches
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
         * @param  string   $method The real HTTP method of the request
         * @param  string   $path   The request path to route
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
         * @param mixed $pathInfo     The server's PATH_INFO
         * @param mixed $origPathInfo The server's ORIG_PATH_INFO
         * @param mixed $requestUri   The server's REQUEST_URI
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
         * The path the table is asked about for a request, read from the request's server bag as the old router (Toro) reads the superglobals: the
         * path as the server gave it (percent-encoded, with the site's subdirectory and any doubled slash), which is what the registered patterns are
         * matched against. (Once Symfony's `Request::getPathInfo()` has been called, the server bag's `REQUEST_URI` is the path-only form: an
         * absolute-form target and a fragment are taken off.)
         *
         * @param \Symfony\Component\HttpFoundation\Request $request The request whose server values give the path
         *
         * @return string The path the route table is asked about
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
         * What the legacy router will do with the request being served (`routedFor()` for the path it is given, `toroPath()`, and the real method), asked of the
         * table ONCE for the request: the answer is kept on the request (`_idno_legacy_choice`, with what it was asked in `_idno_legacy_subject`), so the
         * listeners that need it and the dispatcher that serves a legacy page share one lookup. Kept only for a table that is an object (the site's); `[]`
         * when the router has no page for it.
         *
         * @param  iterable $routes pattern => handler, also readable as an array
         * @param  \Symfony\Component\HttpFoundation\Request $request The request being served, which also holds the kept answer
         * @return array{}|array{class: string, pattern: string|int, arguments: list<string>, markdown: bool, path: string} What routedFor() answers for the request; empty when the router has no page for it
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
         * @param  iterable $routes pattern => handler, also readable as an array
         * @param  \Symfony\Component\HttpFoundation\Request $request The request being served, which holds the recorded choice
         * @return array{}|array{class: string, pattern: string|int, arguments: list<string>, markdown: bool, path: string}|null The recorded choice (empty when the router has no page for the request); null when none was recorded or it is for another request or table
         */
        public static function recordedChoice($routes, \Symfony\Component\HttpFoundation\Request $request): ?array
        {
            $subject = [is_object($routes) ? spl_object_id($routes) : null, $request->getRealMethod(), static::toroPath($request)];

            return $subject[0] !== null && $request->attributes->get('_idno_legacy_subject') === $subject ? (array) $request->attributes->get('_idno_legacy_choice') : null;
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
         * @deprecated For a Page class of your own: write a controller instead (a Page class is served only while the Legacy pages plugin is on).
         *             Registering \Idno\Pages\Entity\View as a content type's permalink is the one use that stays.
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

        /**
         * Registers a generic content page's address and remembers which content type it serves.
         *
         * Logs an error and registers nothing when the class is not a content type.
         *
         * @param string $pattern          The pattern to match, as addRoute() takes it
         * @param string $placeholder      The placeholder class that names the action (edit or delete)
         * @param string $contentTypeClass The class of the content type (a subclass of \Idno\Common\ContentType)
         */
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
         *
         * @param string $pattern The pattern as the router's table keys it
         *
         * @return string|null The class of the content type, or null
         */
        function contentTypeForPattern(string $pattern): ?string
        {
            return $this->content_types[$pattern] ?? null;
        }

        /**
         * The key a pattern given to addRoute() has in the table: under the site's subdirectory, with the route tokens replaced.
         *
         * @param string $pattern The pattern as given to addRoute()
         *
         * @return string The key the pattern has in the route table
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
         * @deprecated Write a controller instead: a Page class registered here is served only while the Legacy pages plugin is on.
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
         * Marks a page handler class, or the name of a site page (`Idno\Pages\Homepage` is the home page's), as offering public content even on
         * walled garden sites. An empty name is ignored.
         *
         * A name that is no class is kept: the site's pages are controllers now, and each still carries the name its 1.x page class had (its
         * `#[SitePage]` name, which isRoutePublic() compares), while most of those classes no longer exist. A 1.x plugin's
         * `addPublicRoute('Idno\Pages\Homepage')` must keep opening the home page. A name opens only the page that carries it, exactly
         * (isRoutePublic() compares the whole name): a site page's name is fixed by its declaration and a legacy page's is its class, so the call
         * opens the page the same call opened in 1.x, and a name no page carries opens nothing.
         *
         * @param string $class A page class name, or the name of a site page
         */
        function addPublicRoute(string $class)
        {
            if ($class !== '') {
                $this->public_routes[] = $class;
            }
        }

        /**
         * Returns the page classes that stay open on a private (walled garden) site.
         *
         * @return array The class names and site page names marked public; empty when there are none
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
         * @param  string|object $class A page class name, or the page itself
         *
         * @return bool True when the page stays open on a private site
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
         * Core does not call it: the site serves and resolves addresses with choiceFor() and routedFor(), which build no page. It is kept for the 1.x
         * plugins that call it (and for `Idno::getRoute()`, its older alias), whose pages the Legacy pages plugin serves.
         *
         * @param  string $path_info The path, including the initial /, or the URL
         * @return bool|\Idno\Common\Page The page, or false when nothing matches or the handler is no page
         *
         * @deprecated Ask what serves an address with routedFor() (it builds no page class).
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

        // ArrayAccess & Iterator interfaces ////////
        // These read and write the route table itself: pattern => page class name, in the order the router tries them.

        /**
         * Tells whether a route pattern is in the table.
         *
         * @param mixed $offset The route pattern to look for.
         */
        public function offsetExists($offset): bool
        {
            return isset($this->routes[$offset]);
        }

        /**
         * Returns the page class registered for a route pattern, or null when there is none.
         *
         * @param mixed $offset The route pattern to look up.
         */
        public function offsetGet($offset): mixed
        {
            return isset($this->routes[$offset]) ? $this->routes[$offset] : null;
        }

        /**
         * Puts a page class in the table under a route pattern; a null pattern appends it.
         *
         * @param mixed $offset The route pattern, or null to append.
         * @param mixed $value  The page class name the pattern is routed to.
         */
        public function offsetSet($offset, $value): void
        {
            if (is_null($offset)) {
                $this->routes[] = $value;
            } else {
                $this->routes[$offset] = $value;
            }
        }

        /**
         * Removes a route pattern from the table.
         *
         * @param mixed $offset The route pattern to remove.
         */
        public function offsetUnset($offset): void
        {
            unset($this->routes[$offset]);
        }

        /** Moves the iterator to the first route. */
        function rewind(): void
        {
            reset($this->routes);
        }

        /** Returns the page class of the route the iterator is on. */
        function current(): mixed
        {
            return current($this->routes);
        }

        /** Returns the pattern of the route the iterator is on. */
        function key(): mixed
        {
            return key($this->routes);
        }

        /** Moves the iterator to the next route. */
        function next(): void
        {
            next($this->routes);
        }

        /** Tells whether the iterator is on a route (it is not once it has gone past the last one). */
        function valid(): bool
        {
            return key($this->routes) !== null;
        }

        //////////////////////////////////////////////

    }

}

