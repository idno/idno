# Entry points and the request lifecycle

Reference for Idno's coding agents and contributors. The core rules are in `AGENTS.md`; read this file before you change code in this area, and update it in the same change when behaviour changes. Cross-references name the file that holds the section.

### Entry points

These entry points build the kernel, with `Idno\Kernel::fromGlobals()`: environment from
`APP_ENV` (default `prod`), debug from `APP_DEBUG` (`1`/`true`/`on`/`yes` are true;
anything else, or unset, is false), both read from `$_SERVER`.

- **`index.php`** (HTTP): every web request. See the request lifecycle below.
- **`Idno/start.php`** (boot only): boots the kernel and so the legacy application, and
  returns. Used by `Tests/_bootstrap.php` and by third-party scripts that need
  `Idno::site()`. It does not handle a request. On a site with no configuration it prints one
  line on stderr (`InstallGateListener::NOT_INSTALLED`), sets status 503 and exits 1. While the schema gate is closed
  (see "The schema gate and the upgrade" (docs/agents/upgrade.md)) it prints one line on stderr (`Idno's database needs
  an upgrade: load the site in a browser or run php bin/console idno:upgrade`,
  `SchemaGate::CLOSED_MESSAGE`), sets status 503 and exits 1; for a site configured for MongoDB
  the line is `PublicMessage::mongoRetired()` instead (`SchemaGate::closedMessage()` chooses, for
  this entry point and the console). Pinned by `Tests/Kernel/SchemaGateBootTest`, through
  `Tests/Kernel/boot_schema_gate.php`.
- **`bin/console`** (CLI): first refuses to run under any SAPI but `cli` or `phpdbg` (a web
  server that executes it gets a 404 with an empty body), with one exception: where `php` is the CGI binary (`cgi-fcgi`), a run from a shell or cron is the command line
  and is let through only when none of `REQUEST_METHOD`, `GATEWAY_INTERFACE`, `FCGI_ROLE`, `HTTP_HOST`, `SERVER_SOFTWARE`, `SERVER_NAME`, `REQUEST_URI`, `REMOTE_ADDR`, `SERVER_PROTOCOL` and a non-empty `QUERY_STRING` is set (in `$_SERVER` or the environment: a FastCGI server need not send every one, so any is a sign of a web request). Run it as `php-cgi -q bin/console <command>`:
  without `-q` the output begins with headers. The CGI binary defines no `STDERR` (the console defines it) and counts its headers as sent from the start, so
  `NativeSession` makes no session call in a console process whose headers are out (nobody is signed in at a shell), and `AfterResponse::later()` and `User::delete()` treat a console
  process (`IDNO_CONSOLE`) as the command line whatever its SAPI. `Tests/Kernel/SapiGuardTest` runs the console under php-cgi from a shell and refuses it as a simulated web request. It then defines `IDNO_CONSOLE` (before the kernel boots, because it makes
  `LegacyBootstrap` skip the web-only boot steps), boots the kernel (as every entry point
  does, whatever the command), and runs `Idno\Console\Application`, a subclass of
  FrameworkBundle's console application. While the schema gate is closed the kernel does not
  boot the legacy application: the legacy console plugins and the `version` command are not
  registered, and every command but `idno:upgrade` and `idno:import:mongo` (the ways out of a closed
  gate; their help too) first prints `SchemaGate::closedMessage()` on stderr (`CLOSED_MESSAGE`, or
  the MongoDB message for a site configured for MongoDB; also before the "not defined" error for a
  legacy command); Symfony's own commands, `idno:upgrade` and `idno:import:mongo` run (pinned by
  `Tests/Kernel/SchemaGateBootTest`). On a
  site with no configuration only `idno:install` (and `list`, `help`) runs: every other command
  prints `Idno is not installed yet: run php bin/console idno:install` on stderr
  (`Application::NOT_INSTALLED`) and exits 1, before anything connects
  (pinned by `Tests/Kernel/UpgradeCommandNotInstalledTest`); on any other
  exception while booting it prints `Idno could not start: <exception class>: <message>`
  to stderr and exits 1 (it does not carry on). `idno.php` and
  `known.php` are aliases that repeat the SAPI check and require `bin/console`; use either.
  See "Console commands" below.

### Request lifecycle

1. `index.php` checks the PHP version, registers the fatal-error page
   (`Idno\Legacy\FatalErrorPage`), loads the autoloader,
   then runs `Idno\Http\FrontController`.
2. `FrontController::requestFromGlobals()` builds the Symfony `Request` (it never parses
   the body, so `php://input` stays readable for legacy code), and
   `FrontController::handle()` calls `Kernel::handle()`.
3. The kernel boots: the container is built (or loaded from cache); a site with no
   configuration is not booted any further (nothing connects; `Kernel::installed()` is false) and
   `Idno\Install\InstallGateListener` answers the request with the installer (see "Installation" (docs/agents/installation.md)); otherwise the schema gate is asked
   (`Idno\Upgrade\SchemaGate`, see "The schema gate and the upgrade" (docs/agents/upgrade.md)); and, when it is open, the
   legacy application is booted by `Idno\Legacy\LegacyBootstrap` (configuration, `Idno::site()`,
   plugins, the legacy session: `Idno\Core\Session::init()` starts PHP's session through `NativeSession`, before routing). When the gate
   is closed the legacy application is NOT booted (no `Idno::site()`, no session, no legacy
   error handler) and `Idno\Upgrade\UpgradeGateListener` (a `kernel.request` listener at priority
   300, before the router) answers every request with the upgrade page or a plain 503, except one
   the router will match to the step route (`UpgradePage::isStepRequest()`: POST as sent and as
   Symfony reads it, despite any `X-HTTP-Method-Override`, to exactly `/_upgrade/step`), which
   reaches `UpgradeController`; so no request reaches the router's legacy catch-all, and steps 4 to
   6 below do not happen for them (`Kernel::terminate()` still runs; the only Idno listener on it is `PageRequestListener::onTerminate()`, for the work a controller page asked to be done after its response).
   While the database is unreachable the legacy application boots as before (its database error
   page), except for an upgrade step, which answers 503 itself (see "The schema gate and the
   upgrade").
   `LegacyFallbackListener` leaves a request to Symfony while the legacy application is not
   booted.
4. Symfony's router matches the request. Attribute-routed controllers under `Idno\`
   (and, in the `test` environment only, `Tests\Fixtures\`) are tried first. Anything
   they do not match goes to the lowest-priority catch-all route `idno_legacy`
   (`/{path}`, any path, any HTTP method): `Idno\Legacy\LegacyController`. When the match is a site page's route,
   `Idno\Legacy\LegacyRouteOverride` (priority 30) hands the request back to the catch-all if the legacy router has a page of its own for the path
   that the controller does not replace (a plugin took it). A controller marked
   `#[SitePage]` is a page of the site: before it runs, `Idno\Http\Page\PageRequestListener` (`kernel.controller`, main
   requests only, and only when the kernel booted the legacy application) begins the page as `Page::init()` did, refuses
   an API request on an account page and a visitor of a private site, and enters it (see "Legacy pages and routes" (docs/agents/routes-and-site-pages.md)). The controller
   answers with a Response it draws through `Idno\Http\Page\PageRenderer` (the page in its shell, with the headers of its template
   type and the ones its draw sent, the 404, 410, 403 and 500 pages, a forward), never `drawPage()`, which echoes and exits. The home page is the
   example: `Idno\Http\Controller\HomepageController` serves `/` and `/content/<types>` (GET, HEAD, OPTIONS), with `Idno\Pages\Homepage`
   a deprecated shell behind it (see "Legacy pages and routes: shells" (docs/agents/routes-and-site-pages.md)), and the feeds, the search and the tag pages (below).
5. `LegacyController` returns an `Idno\Legacy\LegacyResponse`: a streamed response that
   sends no status line and no headers of its own. Symfony's response listeners still
   modify the object (they set a charset, and `X-Robots-Tag: noindex` in debug mode), but
   that has no effect, because `LegacyResponse` sends none of it. When `index.php` sends it, its callback runs
   `Idno\Legacy\LegacyDispatcher::dispatch()`, which is the old `index.php` routing:
   registers the Toro `404` hook, adds the `/` route under the site's subdirectory if
   any, and calls `PageHandler::serve()`. The legacy router (Toro) then runs the matching
   `Idno\Common\Page` class, which reads the superglobals and writes the response itself
   with `header()`, `http_response_code()`, `echo` and often `exit`. `LegacyController` gives the response the `Request` and Symfony's
   `RequestStack` (`new LegacyResponse($callback, $stack, $request)`, also for the response `LegacyFallbackListener` makes): `sendContent()`
   pushes the request on the stack before the callback and pops it in a `finally` (a page that `exit`s ends the process instead). Symfony takes the
   request off the stack when `Kernel::handle()` returns, which is before a legacy page runs, so without this the stack is empty while a
   template draws, and the Twig functions `current_url()`, `current_path()` and `referrer()` would answer ''. The page still reads the
   superglobals; the stack is for the templates (`Tests/Unit/Legacy/LegacyResponseTest`). The request helpers (`current_url()`, `current_path()`, `referrer()`)
   never ask the request for its host, scheme or full URI: a request Symfony rejected (a malformed Host) is served by the legacy router too, and `getHost()` would
   throw. `current_url()` is `TemplateHelpers::currentUrlFor($_SERVER['REQUEST_URI'] as the request has it)`: the configured `url`'s scheme, host and port plus the
   request URI, byte for byte what `Page::currentUrl()` builds (`Tests/Kernel/TwigRequestHelpersTest` over a real page, `IdnoTwigExtensionTest`).
6. If the page returns rather than exits, `index.php` calls `Kernel::terminate()`. Pages
   that `exit` skip it, so nothing essential may live in a `kernel.terminate` listener, with one exception: the work a page a controller
   serves registers with `AfterResponse::run()` runs there (`PageRequestListener::onTerminate()`), which is safe because a controller page never
   exits (a plugin listener that exits during the draw would skip it). The response says `Connection: close` and its `Content-Length` when such
   work is registered, so `php -S` and mod_php, which only flush, let the client go as the legacy path did; under FPM `Response::send()`
   calls `fastcgi_finish_request()`, which does it whatever the headers. A response that streams (a `StreamedResponse`, a file) carries no length.

Four kinds of request therefore take four paths through the kernel:

- A LEGACY PAGE (`Idno\Common\Page`, a plugin's, or a core page that is still a legacy class): router, the catch-all, `LegacyController`, a `LegacyResponse`; the page runs while the response is sent, writes
  with `header()`/`echo`/`exit`, and its exceptions are the legacy handler's (`Page::exception()`, the 500 page).
- A SITE PAGE (a controller with `#[SitePage]`: the home page, the feeds, the search, the tag pages, `robots.txt`, the manifest, the service worker, WebFinger, the mention search, the form token endpoint, the shortlink, the annotation pages, a stored file, the webmention endpoint, the WebSub callback, the member's drafts page, the login page and the logout, the current-user page, the registration page, the two password-reset pages and the member's settings, tools, following, follow bookmarklet and export pages, and the administrator's About, Welcome, Statistics, Diagnostics, site settings, plugins, themes, legacy tables, email settings, test mail, users, user search, export and import pages and the version check's JSON):
  1. Symfony's router matches the controller's route (`RouterListener`, priority 32); 2. `Idno\Http\PluginRouteGate` (31) hands a plugin's route to the catch-all while that plugin is off or broken (so its address answers as one nobody registered); `LegacyRouteOverride` (30) asks the legacy router which page it would choose for the path and hands the request to the
  catch-all when that is a plugin's page (then the legacy path above applies); 3. `PageRequestListener::onController()` (`kernel.controller`, priority 0) refuses an undeclared method (405), begins the page
  (`LegacyPageLifecycle`: `page/ready`, the template type), refuses an API request on an account page, answers OPTIONS, applies the walled garden and enters it (`page/head`, the form token for a state-changing
  method, `page/<method>`); 4. `onControllerArguments()` (priority -10100) wraps the controller so an `\Error` becomes a `PageError`; 5. the controller calls its page service, which draws through
  `PageRenderer` and returns a `Response`; 6. on `kernel.response`, `PageRequestListener::onResponse()` (16) adds the standard headers, the page's headers and a forward, and `LegacyHeaderReconciler` (8, then
  -20, -250 and -300) makes the headers the ones a legacy page sends; 7. on an exception, `PageRequestListener::onException()` (10) answers a `PageRedirect` and `PageExceptionListener` (2) the site's 404, 410, 403 and 500
  pages; 8. `Kernel::terminate()` runs `PageRequestListener::onTerminate()`: the work the page asked to be done after the response (`AfterResponse::run()`). Nothing in it `exit`s.
- A SHELL (a deprecated class under `Idno\Pages\` that extends `PageShell`, reached through the catch-all when the controller's route does not take the request, or a plugin's subclass of it): the legacy path
  with its handlers delegating to the same page service, then writing the response as a legacy page does, `exit`ing after every one.
- A ROUTED PAGE (a controller action marked `#[RoutedByLegacyTable]`, with a `#[SitePage]` and no `#[Route]`: for an address the site decides at run time, such as a permalink's pattern, which content types and plugins register at boot and add
  their own to; the post permalink, the annotation pages and the profile are these): Symfony's router matches only the catch-all (`idno_legacy`); `LegacyRoutedPages` (`kernel.request`, priority 29, after `LegacyRouteOverride` at 30) asks the legacy router once what it will do with the request
  (`PageHandler::choiceFor()`: the page class, the captured arguments, the `.md` rule), and when that page is one that NAMES an action (a placeholder of its own, or a kept shell and never a subclass of one) whose
  `#[SitePage]` takes the method, sets `_controller`, `_route`, `argument0`... and `_idno_markdown_suffix` on the request: from there it is a site page (the lifecycle, the renderer and the response rules above). Any
  other request stays the legacy router's, and the one entry it chose is all the dispatcher gives Toro.

Because legacy pages run while the response is sent (after `Kernel::handle()` has
returned), an exception thrown by a legacy page is handled by the legacy exception
handler (`Page::exception()`, the 500 page), never by Symfony. If the kernel fails
before a controller is chosen because Symfony rejects the request itself (a
`BadRequestHttpException`: a malformed Host header, an invalid `X-HTTP-Method-Override`),
`Idno\Legacy\LegacyFallbackListener` logs a warning through the legacy logger
(`Idno\Core\Logging`, so the site's log level and line format apply; the request-derived
detail is stripped of control characters and cut to 200 bytes) and hands the request to
the legacy router, so such requests are served exactly as before. (The listener receives the
logger as a service closure and fetches it only then: building it needs the legacy
application, and in a second kernel would replace the PHP error handler.) Any other
exception before routing (a broken route definition, a failing listener) and any
exception thrown by a new-style controller is handled by Symfony: it is logged to PHP's
error log by the `symfony` Monolog handler (see "Kernel and services" (docs/agents/kernel-and-services.md)) and shown as
Symfony's error page.

A controller marked as a site page (`#[SitePage]`) is the exception to that last rule: what it throws is answered with the site's own
error pages, as a legacy page's was, by `Idno\Http\Page\PageExceptionListener` (see "Errors on a site page" (docs/agents/routes-and-site-pages.md) below).
