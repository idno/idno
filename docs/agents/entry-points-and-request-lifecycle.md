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
   reaches `UpgradeController`; so no request reaches the router's fallback, and steps 4 to
   6 below do not happen for them (`Kernel::terminate()` still runs; the only Idno listener on it is `PageRequestListener::onTerminate()`, for the work a controller page asked to be done after its response).
   While the database is unreachable the legacy application boots as before (its database error
   page), except for an upgrade step, which answers 503 itself (see "The schema gate and the
   upgrade").
4. Symfony's router matches the request. Attribute-routed controllers under `Idno\`, the
   enabled plugins' controllers (and, in the `test` environment only, `Tests\Fixtures\`) are tried first. Anything
   they do not match goes to the lowest-priority route `idno_fallback` (`/{path}`, any path, any HTTP method, `utf8: false`):
   `Idno\Http\Controller\FallbackController`. A controller marked `#[SitePage]` is a page of the site: before it runs,
   `Idno\Http\Page\PageRequestListener` (`kernel.controller`, main requests only, and only when the kernel booted the legacy
   application) begins the page as `Page::init()` did, refuses an API request on an account page and a visitor of a private site,
   and enters it (see "Routes and site pages" (docs/agents/routes-and-site-pages.md)). The controller answers with a Response it
   draws through `Idno\Http\Page\PageRenderer` (the page in its shell, with the headers of its template type and the ones its draw
   sent, the 404, 410, 403 and 500 pages, a forward), never `drawPage()`, which echoes and exits.
5. `Kernel::handle()` returns the Response and `index.php` sends it.
6. `index.php` calls `Kernel::terminate()`. The only Idno listener on it is `PageRequestListener::onTerminate()`: the work a page
   registered with `AfterResponse::run()` runs there. The response says `Connection: close` and its `Content-Length` when such work
   is registered, so `php -S` and mod_php, which only flush, let the client go; under FPM `Response::send()` calls
   `fastcgi_finish_request()`, which does it whatever the headers. A response that streams (a `StreamedResponse`, a file) carries no length.
   (A plugin listener that `exit`s during the draw skips it.)

Two kinds of page therefore take two paths through the kernel:

- A SITE PAGE (a controller with `#[SitePage]` and a `#[Route]`: every page of core but the ones below, and every bundled plugin's):
  1. Symfony's router matches the controller's route (`RouterListener`, priority 32); 2. `Idno\Http\PluginRouteGate` (31) hands a plugin's
  route to the fallback while that plugin is off or broken (so its address answers as one nobody registered); 3. `PageRequestListener::onController()`
  (`kernel.controller`, priority 0) refuses an undeclared method (405), begins the page (`LegacyPageLifecycle`: `page/ready`, the template type),
  refuses an API request on an account page, answers OPTIONS, applies the walled garden and enters it (`page/head`, the form token for a
  state-changing method, `page/<method>`); 4. `onControllerArguments()` (priority -10100) wraps the controller so an `\Error` becomes a `PageError`;
  5. the controller calls its page service, which draws through `PageRenderer` and returns a `Response`; 6. on `kernel.response`,
  `PageRequestListener::onResponse()` (16) adds the standard headers, the page's headers and a forward, and `LegacyHeaderReconciler` (8, then -20,
  -250 and -300) reconciles the response with what PHP queued for it (the session's caching lines, `header()` calls made while drawing); 7. on an
  exception, `PageRequestListener::onException()` (10) answers a `PageRedirect` and `PageExceptionListener` (2) the site's 404, 410, 403 and 500
  pages; 8. `Kernel::terminate()` runs `PageRequestListener::onTerminate()`.
- A ROUTED PAGE (a controller action marked `#[RoutedByLegacyTable]`, with a `#[SitePage]` and no `#[Route]`, for an address the site decides at
  run time: the post permalink and the other layouts of a post's address, the annotation pages, the profile, a content type's form and delete):
  Symfony's router matches only the fallback; `LegacyRoutedPages` (`kernel.request`, priority 29) asks the route table once what it holds for the
  request (`PageHandler::choiceFor()`: the class, the captured arguments, the `.md` rule), and when that class NAMES an action in its own `ACTION`
  constant (a placeholder: `Idno\Pages\Entity\View`, `Idno\Pages\User\View`, `Idno\Legacy\Placeholder\*`) whose `#[SitePage]` takes the method,
  sets `_controller`, `_route`, `argument0`... and `_idno_markdown_suffix` on the request: from there it is a site page.

Any other request is the fallback's: a `#[SitePage(notFound: true)]` page that is begun (`page/ready`, the template type from the request) with no
walled garden, form token or page event of its own, and answered with the site's 404 page for every method, OPTIONS included. A core site never runs an
`Idno\Common\Page`: a third-party plugin's Page classes are served only while the bundled Legacy pages plugin is on (see "The Legacy pages plugin"
(docs/agents/routes-and-site-pages.md)).

If the kernel fails before a controller is chosen because Symfony rejects the request itself (a `BadRequestHttpException`: a malformed Host header, an
invalid `X-HTTP-Method-Override`), the answer is Symfony's 400. Any other exception before routing (a broken route definition, a failing listener) and any
exception thrown by a controller that is not a site page is handled by Symfony: it is logged to PHP's error log by the `symfony` Monolog handler (see
"Kernel and services" (docs/agents/kernel-and-services.md)) and shown as Symfony's error page.

A controller marked as a site page (`#[SitePage]`) is the exception to that last rule: what it throws is answered with the site's own
error pages by `Idno\Http\Page\PageExceptionListener` (see "Errors on a site page" (docs/agents/routes-and-site-pages.md)).
