# Routes and site pages

Reference for Idno's coding agents and contributors. The core rules are in `AGENTS.md`; read this file before you change code in this area, and update it in the same change when behaviour changes. Cross-references name the file that holds the section.

### Adding a route (the new way)

Which way in a page uses. A page with a fixed address is a `#[Route]` plus `#[SitePage]`. A page whose addresses core, content types or plugins register at boot (the post permalink, its annotation pages, the profile, a content type's form and delete) is a `#[RoutedByLegacyTable]` action with a `#[SitePage]` and NO `#[Route]`: the route table chooses a placeholder class for an address, and the placeholder names the action in its `ACTION` constant (see "Site pages, routed pages and legacy pages"). An address no route takes is the site's 404 page (`FallbackController`). An `Idno\Common\Page` class is never served by core: only the optional Legacy pages plugin serves a third-party one.

To replace the site's home page (the root) from a plugin, do not add a route or `hijackRoute()` the root: listen to the event `homepage/replace` (see "Replacing the home page: the event `homepage/replace`" (docs/agents/pages/home-feeds-discovery.md)).

New HTTP endpoints are Symfony controllers, not `Idno\Common\Page` classes, with one
limit: **a controller that changes state for a logged-in browser must ask for both a user and the form token**:
`#[IsGranted('ROLE_USER')]` (any member) or `#[IsGranted('ROLE_ADMIN')]` (an administrator authenticated by the
browser session: never one authenticated statelessly) and `#[IsCsrfTokenValid(FormToken::ID, tokenKey: FormToken::FIELD)]`
(`Idno\Security\FormToken`: the session's form token, posted as `__bTk`, the one every form carries and
`Bonita\Forms::validateToken()` checks; see "Security" (docs/agents/security.md)). `Tests/Fixtures/WhoAmIController` has the example
(`POST /_test/csrf-member`), pinned by `Tests/Kernel/CsrfAdapterTest`. A failed token check is an
`InvalidCsrfTokenException`, answered by `Idno\Security\DeniedResponder` (403) like every refusal of a controller that is not a site page; a token field that is
an array is a malformed request to Symfony (400), never a server error. Symfony Security knows who is making each request
(see "Security architecture" (docs/agents/security.md) below), so a controller may also be read-only and ask for a user or a role, or take the user
with `Symfony\Bundle\SecurityBundle\Security`. A refusal is always a 403, never a login redirect: `DeniedResponder`'s for a plain controller,
and for a site page (`#[SitePage]`) the page's own 403, whatever refused it (see "Errors on a site page" below).
Legacy `Page` classes get `gatekeeper()`/`adminGatekeeper()` and the form token check on POST automatically; a controller
gets what its attributes ask for. A controller that accepts a request without a browser session (a signed request or a
bearer token) authenticates it itself (no firewall looks at `Authorization`) and has no form token to ask for: it carries
no `#[IsCsrfTokenValid]`.

The one exception is `POST /_upgrade/step` (`Idno\Upgrade\UpgradeController`): it changes
state without authentication or CSRF protection, because while the schema gate is closed nobody
can log in (the legacy application does not boot) and whoever loads the site must be able to
finish its upgrade. It is safe by construction, and must stay so: it takes no input that selects
what it does (only the presentation flag `?html=1`); with the gate open it only reports `current`
(no migration, no index, no copy, no lock, the runner not even built); every call does bounded
work (a deadline five seconds ahead) and concurrent calls are serialised by `UpgradeLock` (the one
that does not get it reports `working` and does nothing); every response carries `Cache-Control:
no-store`; the `303` of `?html=1` goes to the request's own base path plus `/`, never to a URL
from the request; nothing from the database reaches the response but JSON-encoded counts, phase and
the copier's stored error (the page HTML-escapes them). Pinned by `Tests/Unit/Upgrade/UpgradeControllerTest`
and `Tests/Upgrade/UpgradeEndToEndTest`. Do not add another.

- Put a controller class with a `#[Symfony\Component\Routing\Attribute\Route]`
  attribute in a directory that `config/routes.php` imports attribute routes from
  (today `Idno/Upgrade/` and `Idno/Http/Controller/`, where the controllers of site pages go: the directory is
  imported with a `FileExistenceResource`, skipped while it does not exist; `Idno/Http` is in
  `CodeFingerprint::SERVICE_DIRECTORIES`; a directory outside them is added to `config/routes.php` AND to
  `CodeFingerprint::SERVICE_DIRECTORIES` so the container and route cache are rebuilt when it changes).
- A plugin ships controllers the same way, under its own `Http/` directory (`IdnoPlugins/<Name>/Http/`, or the same
  directory of a plugin installed outside the checkout). They are site pages like core's: `#[Route]` plus `#[SitePage]`, served by
  the same lifecycle, with the same rules. `Idno\Http\PluginRouteLoader` (a routing loader, imported last by `config/routes.php`) reads
  each installed plugin's `Http/` directory (a plugin left out because its code does not load, `Idno\Kernel\BrokenPlugins`, has no
  routes) and:
  - names every route `plugin_<name>_<route name>` (the plugin's name in lower case), so a plugin route never replaces a core route of the same name;
  - marks every route with the default `_idno_plugin` (the plugin's name), which is how the site knows whose route it is;
  - lowers any priority above 0 to 0, and plugin routes are added after core's, so where a plugin route and a core route match the same
    address and method, core's wins;
  - leaves out a site page under `/account/` that does not say `accountPage: true`, and one under `/admin/` that says neither
    `settingsPage` nor `accountPage`, with a warning in the log: those addresses hold credentials and settings, and the flags are what keep
    them closed to signed API requests;
  - leaves out a route whose address has a placeholder named `_idno_plugin` (the address would choose the plugin the gate asks about);
  - imports each plugin's directory on its own: a plugin whose routes cannot be read (an attribute that names a missing class, say), or
    one of whose routes Symfony could not compile (a placeholder used twice, a placeholder that starts with a digit, a requirement that
    is no regular expression: `Idno\Kernel\PluginRouteCheck`), is skipped with a warning in the log when the routes are compiled, and the
    other plugins' routes load as usual. That plugin then has no routes, so its addresses answer as addresses nobody registered. Without
    this one such route would stop every page of the site, since Symfony compiles all routes together. The code check that runs when the
    container is built asks the same of each `#[Route]` attribute, and of each method's route joined to its class's prefix, so such a
    plugin is normally left out as a whole and named on the plugins page; the loader's check is the net for anything that check misses.
- A plugin's routes are compiled whether the plugin is enabled or not (the route cache does not change when an administrator enables a
  plugin). `Idno\Http\PluginRouteGate` (`kernel.request`, priority 31, just after `RouterListener` at 32) asks `Idno\Kernel\PluginGate`
  whether the plugin that owns the matched route is on (enabled, and not left out as broken; `Idno\Legacy\LegacyPluginGate` answers from the
  legacy plugin list). When it is not, the request is handed to the fallback route (`idno_fallback`), so the address answers as one nobody
  registered: what the route table holds for it (a profile, a permalink) or the same 404 page, status and headers. A limit: the router chooses
  the first route that matches, so a disabled plugin's route hides an enabled plugin's route at the same address and method (the request goes
  to the fallback, not to the second route). While the schema gate is closed no plugin code runs:
  `UpgradeGateListener` (priority 300) answers before routing. `Tests/Kernel/PluginRoutesTest` pins this.
- A page whose address the site decides at RUN TIME (content types and plugins register their own permalink patterns for the same page at boot) cannot be a `#[Route]`, which is compiled: its action
  carries `#[Idno\Http\Page\RoutedByLegacyTable(route: 'idno_<name>')]` and its `#[SitePage]`, and a placeholder class registered in the route table names the action in a public constant
  `ACTION = [Controller::class, 'method']`; see "Site pages, routed pages and legacy pages". A NEW page, whose address the site does not decide at run time, is a `#[Route]` as above and does not use this.
- It always wins over the fallback, whatever the path: that route has priority `-1000`. For GET and HEAD, Symfony also answers the
  trailing-slash variant of the path (`/foo/` for `/foo`, and the reverse) with a 301 redirect to the route's own path. A route that is a SITE
  PAGE (a `#[SitePage]` controller) is the exception: it follows the route convention (see "Site pages, routed pages and legacy pages"), so that
  no spelling of an address is redirected, and `PageRoutesTest` holds every site page route to it.
- It must return a `Symfony\Component\HttpFoundation\Response`, and must take its input
  from the `Request` (inject it as an argument), never from `$_GET`, `$_POST`,
  `$_SERVER` or other superglobals, and must not call `header()`, `echo` or `exit`.
- The `Request` is built without parsing the body (see `FrontController::requestFromGlobals()`),
  so `$request->request` is empty for form-encoded `PUT`, `PATCH` and `DELETE` requests
  (it is filled for `POST`). Read the raw body with `$request->getContent()` and parse it
  yourself (e.g. `parse_str()` or `json_decode()`).
- ENTITIES AND PAGES READ FILES THROUGH THE PAGE BEING SERVED, never `$_FILES`: `Idno::site()->currentPage()->uploads($name)` returns a list of `Upload` (one file is a list of one, a list is each of its files with its own state, a slot with no file is left out). On a controller's page it comes from `PageContext::files($name)`; on a legacy page from `new FileBag($_FILES)` through the same rules (`Upload::listFrom()`), the one place a superglobal is read for files. `PageContext::attachUpload($name, Upload::serverFile($path, $name, $type))` (and `ControllerPage::attachUpload()`, which delegates to it) adds a file the site itself obtained (Micropub fetches photos, video and audio from addresses, and aliases `video`/`audio` as `media`); `files($name)` returns the request's own files followed by the attached ones; a path a request names is never an upload. `PageContext::legacyPage()` is the page object the page lifecycle made for the request (`LegacyPageLifecycle::begin()` sets it), which a service passes to events whose listeners were written for a legacy page. `Upload` also carries `type` (the media type the client declared, kept only when well-formed, lower case, no parameters, at most 255 bytes, else ''; used only where `$_FILES[...]['type']` was, never to decide how a file is served) and `error` (PHP's `UPLOAD_ERR_*` code of a file that was not received, for the message a page shows). `Idno\Core\Input::getFiles()` is kept, deprecated, for third-party code. Photo (`photo`), Media (`media`), `User::saveDataFromInput()` (`avatar`), Styles' import and the Micropub endpoint use it. A new photo post with no file chosen says no file was sent; a `photo[]` list with none chosen now does too.
- A controller reads an uploaded file with `PageContext::file($name): Upload` (never `$_FILES`; the request carries the files PHP received for a multipart POST, and a PUT,
  PATCH or DELETE body carries none). `Upload` has a `state` (`UploadState`: `Received`, `Missing`, `TooLarge`, `Failed`), the temporary `path`, the client's `name` and the `size` on disk
  (a zero-byte file is `Received` with size 0: the page decides what that means). The name is a label, never a path: control characters (C0, C1, NUL), line and paragraph separators and
  direction overrides and isolates removed, only the part after the last `/` or `\`, empty when that is nothing or only dots or spaces, at most 255 bytes. Only a file PHP received through HTTP is
  `Received`: a path named in a field is `Failed`; a list of files under the name, no file, a chunked request PHP could not size and `file_uploads` off are `Missing`; `UPLOAD_ERR_INI_SIZE` and `FORM_SIZE` are
  `TooLarge`, the other PHP errors `Failed`. A body over `post_max_size` is thrown away whole by PHP, so it is not seen here: see the form token rule under "Security" (docs/agents/security.md) (`Tests/Unit/Http/Page/PageContextUploadTest`).
- Do not assume a clean header slate: the legacy application boots before routing, and
  the headers it has already set (`Set-Cookie`, `Expires`, `Link`, a
  `Cache-Control`, `Pragma: no-cache`) are sent with your response, alongside the response's own headers
  (so there can be two `Cache-Control` headers). That is still true of every controller that is not a site page. For a
  site page (`#[SitePage]`) `Idno\Legacy\LegacyHeaderReconciler` reconciles the response with what PHP queued for it: the
  `Cache-Control`, `Pragma` and `Expires` of the session are PHP's and the response's own are taken off it, so one `Cache-Control` line
  goes out; a page that wants other caching calls `PageContext::setCaching()` (see "Kernel and services" (docs/agents/kernel-and-services.md)); `Last-Modified` is the
  response's. Symfony's debug-mode `X-Robots-Tag: noindex` is taken off such a page's response, unless the page set a tag itself.
- Mark it `#[AsController]` (or register it as a service) when it needs constructor
  injection; services are autowired from the container.
- A controller that draws a page of the site marks the class or the method with `#[Idno\Http\Page\SitePage(name: <the legacy page class>, ...)]`:
  `PageRequestListener` then runs the page's lifecycle around it (the events plugins listen to, the template type, the walled garden, the
  refusal of an API request on an account page, the standard headers; see "The page lifecycle" below) and gives the controller a
  `PageContext` argument. The fixture is `Tests/Fixtures/SitePageFixtureController` (`/_test/site-page/{state,public,account}`); a test records the
  page events with `IDNO_TEST_RECORD_PAGES` (`Tests\Fixtures\PageEventRecorder`).
- A controller draws a site page through `Idno\Http\Page\PageRenderer` (injected; never `drawPage()`, which echoes and exits):
  `page($context, ['title' => ..., 'body' => $renderer->template('pages/x', [...])])` returns the Response, `notFound()`, `gone()`, `denied()`,
  `error()` and `redirect()` the error pages and the forward (see "Drawing a site page" below). A template drawn only through
  `->template('name', ...)` counts as drawn for `NonHtmlReachTest`.
- WRITING A SITE PAGE. A controller holds its page's logic itself: it is `#[AsController]`, takes what it needs from the site as INTERFACES
  (`SiteIcons`, `WebfingerDirectory`, `MentionCandidates`, `SignIn`, `Permalinks`, aliased in `config/services.php` to their `Idno\Legacy\` implementation) and its legacy-only collaborators as service closures
  (`#[AutowireServiceClosure]`), so it is built and unit-tested without the legacy application. The small endpoints are the simplest worked example (`SiteFilesController`, `MentionSearchController`, `CurrentUserController`).
  A separate page service is written only for logic that something besides the controller also uses (`Home\HomePages` behind `HomepageController` is the pair that is left). A controller that is also a webmention receiver (`PermalinkController`, `ShortlinkController`, `ProfileController`) implements `ReceivesWebmentions` and carries the `#[AsTaggedItem(index: <the page's name>)]`. A method of it is `#[Route(...)]` plus `#[SitePage(...)]` and takes the request's
  `Idno\Http\Page\PageContext` (a controller argument typed so; `PageContextResolver`) and returns a `Response`:

      #[Route('/{lead}about{slash}', name: 'idno_about', requirements: ['lead' => '/?', 'slash' => '/?'], defaults: ['lead' => '', 'slash' => ''], methods: ['GET', 'HEAD', 'OPTIONS'])]
      #[SitePage(name: 'Idno\Pages\About')]
      public function about(PageContext $page): Response
      {
          return $this->renderer->page($page, ['title' => 'About', 'body' => $this->renderer->template('pages/about', [])]);
      }

  `name` is the label its body class and page events carry (for a page that was a 1.x class, that class's name, so themes and plugins that know it
  keep working); the attribute registers nothing in the route table (`SitePageFixtureController` is the same).

  The arguments of `#[SitePage]` (`Idno\Http\Page\SitePage`): `name` (the page class a template, the body class and the page events' `page_class` know the page by: for a deleted class,
  its name), `publicOnPrivateSite` (served to a visitor of a walled garden; the default refuses
  them), `accountPage` (under `/account/`: a signed API request is refused with the 403; it is a settings page too), `settingsPage` (under `/admin/`: holds stored secrets, so its Markdown form is a title and one line and a JSONP request is answered as HTML), `defaultType` (the template type when the request
  names none: `rss` for the feeds), `methods` (the methods the page serves, `['GET']` by default; HEAD is served when GET is listed and OPTIONS always; a method not listed is a 405, so a page that adds POST, PUT, DELETE or PATCH
  lists `GET` again: `['POST']` alone serves no GET) `markdownPermalink` (the page is a post's permalink and answers its `.md` form) and `notFound` (the fallback's: every method is the site's 404 page, once the page is begun; no other page sets it). The route follows the convention (`{lead}`,
  `{slash}`, the methods the page declares plus HEAD and OPTIONS, `utf8: false` where a parameter may hold any byte: `PageRoutesTest`). A route under `/account` MUST set `accountPage` and one under
  `/admin` `settingsPage` (or `accountPage`): the flags default to off, so a forgotten one would leave the page open, and `SitePageRoutesTest` fails for the route that forgets it.
  FORM TOKEN: a site page that lists a state-changing method has the session's form token checked by its lifecycle before `page/<method>` fires (a signed API request needs none, as for a legacy
  page), so it carries NO `#[IsCsrfTokenValid]`; that attribute is for plain controllers.
  FORM TOKEN EXEMPTION: a page that other servers post to (a webmention endpoint, a WebSub callback) cannot have a form token. It says so with `#[SitePage(formTokenReplacedBy: '<what authenticates its
  state-changing requests instead>')]`: a non-empty sentence (`SitePage`'s constructor throws `\InvalidArgumentException` for an empty one, for one with `accountPage` or `settingsPage`, and for a page whose `methods`
  lists no POST, PUT, PATCH or DELETE). For such a page's state-changing method (`SitePage::changesStateWithoutFormToken()`; GET, HEAD and OPTIONS are untouched) `PageRequestListener::onController()` makes
  the request nobody's BEFORE the page is begun: `PageLifecycle::beginStatelessRequest()` (`Session::beginStatelessRequest()`, the ONE switch) which also clears Symfony Security's token (`security.token_storage`, fetched from the container only when such a request arrives with the legacy application booted: the firewall had already
  put the cookie's user there), so `Security::getUser()`, `is_granted()` and `#[IsGranted]` see nobody. THE SESSION: the browser's PHP session is let go of at the switch, so nothing later reads or writes it. A session the request STARTED (no cookie) is destroyed there; one it
  CARRIED is released without being written (`session_abort()`); `$_SESSION` and the user held in memory are emptied; the session's own `Set-Cookie` line is taken off the response; the request's API flag is
  set with NO user, so `currentUser()` is false until the page itself calls `authenticateStatelessly()`. So a page drawn in the shell, the 403, 404 and 500 pages, a forward and the form token printed in a form
  neither show the browser's waiting messages, nor write the session back, nor print its token (the token storage falls back to the process's own), nor send its cookie, and the browser's session, its id, its
  form token and its waiting messages are exactly as they were on its next ordinary request. A message the exempt page adds is held in memory and lost. This holds from `page/ready` on: what the boot did before the
  switch (authenticating the cookie's user, `user/auth/success` for it) has happened. `page/ready` and every later event, the template (`is_logged_in()`), `is_granted()` and the controller see nobody, and a
  signed API request is nobody too; the walled garden asks about nobody (the page must be `publicOnPrivateSite` to be served there). Being an API request has its own consequences: a forward is answered as
  JSON (`{"location": ...}`), not as a redirect. `enter()` skips the token because the request is an API request (`requireFormToken()`), never because of the attribute, and throws a `\LogicException` for an
  exempt page's state-changing request that the switch has not made nobody's (`LegacyPageLifecycleTest`). An exempt action never carries `#[IsGranted]` (`SitePageRoutesTest::testNoExemptActionCarriesIsGranted`), and every
  exemption is listed with its exact sentence in `Tests/Kernel/fixtures/form-token-exemptions.php` (`Tests/Kernel/FormTokenExemptionsTest` reads every class of `Idno/`, `IdnoPlugins/` and `Tests/Fixtures/` that names an exemption (a method's attribute, a class's for its routed actions, an invokable
  controller, a page no route reaches as `Class::*`) and every route of the container's route collection, and
  fails for an exemption that is not listed or a listed one that is gone): adding one is a reviewed change. The fixture is `SitePageFixtureController::tokenless()` (`/_test/site-page/tokenless`), pinned over HTTP by
  `Tests/Characterisation/FormTokenExemptionTest`. A page that needs a user authenticates a credential of its own and calls `authenticateStatelessly()`. A MEMBER OR AN ADMINISTRATOR: the lifecycle has no gatekeeper of its own; a site page asks with `#[IsGranted('ROLE_USER')]`
  or `#[IsGranted('ROLE_ADMIN')]` on the method, as any controller does. The page is begun and entered first (`page/ready`, `page/head` and `page/get` have fired, as before a legacy
  page's gatekeeper ran), and the refusal is the page's own 403, drawn as every refusal of a site page is (below: `PageExceptionListener`). No core site page needs one;
  `SitePageFixtureController::drawGranted()` is the fixture and `WhoAmIController` shows the attributes on plain controllers.
  WHAT EVERY ACCOUNT AND ADMIN PAGE SHARES. Three small things, none of which names the legacy application: `Idno\Http\Page\SessionMessages` (`add()`, `addError()`, `addAtStart()`: a message for the next page the browser loads; the text is markup, so a caller escapes what a person supplied; `Idno\Legacy\LegacySessionMessages`),
  `Idno\Http\Page\SiteAddresses` (`configuredUrl()`: the configured `url`, `Config::getURL()`; `displayUrl()`: the site's address as shown, whose scheme follows the request, `Config::getDisplayURL()`, with its trailing slash; `back($page)`: the request's `Referer` through
  `RedirectTarget::sanitize()`, else the site's address; `Idno\Legacy\LegacySiteAddresses`) and the permission `Idno\Security\SitePermission::WRITE` (`#[IsGranted(SitePermission::WRITE)]`: a signed-in member the site lets write, decided by `Idno\Security\CanWriteVoter`, see "Security architecture" (docs/agents/security.md)).
  A controller takes the first two by constructor injection instead of an interface method of its own for a message or an address (`SessionPages`, `RegistrationPages` and `PasswordResetPages` do). Each adapter is a private container service, aliased in `config/services.php` (a kernel test constructs the adapter with `new`).
  Draw through `PageRenderer` only (`page()`, `template()`, `notFound()`, `gone()`, `denied()`, `error()`, `redirect()`), never `drawPage()`, `header()`, `echo` or `exit`; set what the page is
  about on the context (`setOwner()`, `setPermalink()`, `addHeader()`); caching is asked ONLY with `PageContext::setCaching()` (a `Cache-Control`, `Pragma` or `Expires` on the `Response`, and Symfony's
  `#[Cache]`, are refused in debug mode and ignored otherwise). A plugin replaces the home page with the event `homepage/replace`, not a route. A legacy `Page` class still works for a third-party plugin.
  `PageContext::addHeader()` refuses the three caching names.
- ASKING FOR CONDITIONAL REQUESTS. A site page whose answer has a last change (a permalink, a file) calls `PageContext::answerConditionally(int $lastChange)` and sends the date with
  `PageContext::setLastModified(int $timestamp)` (`addHeader('Last-Modified', HttpDate::format($timestamp))`); `ControllerPage::lastModifiedGatekeeper($timestamp)` and `setLastModifiedHeader()` are the same two calls for code
  that asks the current page, and the gatekeeper asks only for a `$timestamp` that is a positive number (a record with no `updated` gives null or 0, has no change to compare with and is always sent, as the legacy page
  did). When the request's copy is current the call STOPS THE PAGE THERE, as the legacy gatekeeper sent `304 Not Modified` and `exit`ed: it throws `Idno\Http\Page\PageNotModified` (a small final class like `PageRedirect`, with a pure
  `toResponse()`: an empty 304), which `PageRequestListener::onException()` answers beside a redirect (`allowCustomResponseCode()`; logged and reported as nothing) and writes as the legacy
  304 and then ends the request. Nothing after the call runs: nothing is drawn (a 304 costs no draw), the session's pending messages are not used up and a streamed or file body is never begun. So a page calls it AFTER its own access
  checks (the walled garden, the API refusal and `#[IsGranted]` have run before any controller; the entity's `canRead()` and the draft rule are the page's), exactly as a legacy page called the gatekeeper: a viewer who may
  not see the page is refused before it, and never told the page is unchanged. A listener of the page's own events must not ask (`page/get` fires before the controller, so before the page's own `canRead()`: it would tell a viewer who may not see the page that it is unchanged). A page that never calls it never gets a 304 (the home page, the profile and the feeds). When the copy is not current nothing is thrown and the page
  goes on. The condition (`ConditionalRequest::notModified()`, pure): a GET or HEAD with no `If-None-Match` (which makes `If-Modified-Since` ignored: RFC 9110 section 13.1.3) whose `If-Modified-Since` is an HTTP-date
  (`Idno\Http\Page\HttpDate::parse()`: IMF-fixdate, RFC 850 or asctime, in GMT, exactly: never `strtotime()`, which reads `tomorrow`) NOT BEFORE the last change. The 304 has the headers of any answer (the session's caching
  lines, `Link`, the standard headers and what the page asked for before the call) and, as the legacy 304, none that its draw would have sent (`Access-Control-Allow-Origin`): it equals the legacy recording line for line.
  A page that serves a range (a file) asks before it opens the stream: the condition is judged before a range (RFC 9110 section 13.2.2). DELIBERATE: the legacy `Page::lastModifiedGatekeeper()` answered 304 when the request's
  date was NOT AFTER the change (`strtotime($ims) <= $timestamp`), the wrong way round: a client holding a copy from before the change was told it was current, and one holding a newer copy was sent the page. Also stricter than the legacy gatekeeper, which answered 304 to any method and with an `If-None-Match` present: only a GET or HEAD with none is answered now (RFC 9110).
  `HttpDate::format()` is the one date formatter (`Time::timestampToRFC2616()` delegates to it). Pinned by `Tests/Unit/Http/Page/ConditionalRequestTest`, `HttpDateTest`, `PageNotModifiedTest`, `PageContextTest` and
  `Tests/Kernel/ControllerPageTest`, and over HTTP by `Tests/Characterisation/ConditionalSitePageTest` against a recording of the legacy page's 304 (`Tests/Characterisation/fixtures/answers/conditional/`) and against the
  legacy fixture page itself: the controller path, the current page's gatekeeper, a page with no date, a pending session message that survives a 304 and a streamed response that is never sent.
- The kernel's own handling of requests: the controllers' routes match in a kernel with no legacy application, an exception before
  routing or from a controller that is not a site page is logged once, and the body of a request is not consumed (`Tests/Kernel/`).
- A test-only route goes in `Tests/Fixtures/` (loaded by `config/routes/test/fixtures.php`
  in the `test` environment only). `Tests/Fixtures/PingController` (`/_test/ping`) is the
  example; `ThrowingController`
  (`/_test/throw`) throws, for `Tests/Kernel/KernelExceptionTest`.
  The routes the outbound-HTTP tests use (`Tests/Characterisation/WebserviceWireTest`,
  `OutboundFlowsTest`, `TestRoutesTest`), each answering any method with `Cache-Control: no-store`:
  `/_test/echo` (JSON: `method`, `query`, `headers` with lower-case names, `content_type`, `body` as
  base64, `fields`, `files` with `field`, `name`, `type`, `size`, `sha256`; the description is
  `RequestDescription`); `/_test/redirect/{status}?to=<path>` (301, 302, 303, 307 or 308, to this
  site's own URL plus `to`, default `/_test/echo`; a `to` that does not start with `/_test/`, or holds
  a space or control character, is answered 400); `/_test/slow?seconds=N` (sleeps at most 30);
  `/_test/stream?bytes=N` (chunked, no `Content-Length`) and `/_test/sized?bytes=N` (the same body with
  a `Content-Length`), at most 20 MB; `/_test/gzip?bytes=N` (`Content-Encoding: gzip`, the gzip of N zero
  bytes, at most 50 MB decoded and a few dozen kilobytes on the wire); `/_test/sink/{name}` (appends the request, in `/_test/echo`'s
  shape, to a file of its own and answers 202) and `/_test/sink/{name}/log` (the recorded requests as
  a JSON list, then the file is emptied), with `name` matching `[a-z0-9-]{1,40}`; and
  `/_test/page/{name}` (an HTML page advertising `/_test/sink/{name}` as its webmention endpoint);
  `/_test/server` (JSON: `env`, `debug`, `opcache`: how the server that answers is set up; `ServerProbeController`); and
  `/_test/mail/log` (the mail the site has sent, recorded by `RecordingMailTransport`, as a JSON list
  oldest first, then emptied; see "Mail" (docs/agents/mail.md)). The
  sink's files are in `<sys_get_temp_dir()>/idno-test-sink-<first 12 hex digits of the SHA-256 of the
  checkout's real path>/`, made on demand (CI's servers do not use the rig, so the rig's directory
  may not exist), and are written under `LOCK_EX` because the web server has several workers. A test
  takes the site's URL from the configuration (`$this->site()->baseUrl()`), never a fixed address,
  and asserts named headers only, never the complete set a request carried.

### Site pages, routed pages and legacy pages

A core site serves pages two ways, and never runs an `Idno\Common\Page`:

- A SITE PAGE: a controller action with a `#[Route]` and a `#[SitePage]` (above). Every page of core but the routed ones below, and every page of a
  bundled plugin (in its `Http/` folder), is one. A plugin's controller can be a Markdown permalink too: StaticPages' `/pages/{slug}` is
  `#[SitePage(markdownPermalink: true)]` on a route whose slug requirement takes an optional `.md` after the slug (`[^/.]+(?:\.md)?`).
- A ROUTED PAGE: a controller action with a `#[SitePage]`, `#[Idno\Http\Page\RoutedByLegacyTable(route: 'idno_<name>')]` (`#[\Attribute(TARGET_METHOD)]`; a
  name matching `idno_[a-z0-9_]+`, refused otherwise) and NO `#[Route]`, for an address the site decides at run time: content types and plugins
  register their own patterns for it at boot, which a compiled route cannot say. The route table (`Idno\Core\PageHandler`, `site()->routes()`) holds
  the pattern under a placeholder class that names the action in its own public constant `ACTION = [Controller::class, 'method']`. The placeholders:
  `Idno\Pages\Entity\View` (a post's permalink, `PermalinkController::view`: GET shows the post, POST saves its form, DELETE deletes it; it implements
  `Idno\Common\MarkdownPermalink`), `Idno\Pages\User\View` (the profile, `ProfileController::view`: GET, and POST for the edit form), and under
  `Idno\Legacy\Placeholder\` `AnnotationView`, `AnnotationDelete`, `AnnotationOtherLayout`, `PermalinkOtherLayout` (registered by core in
  `Idno::registerPages()`) and `ContentEdit`, `ContentDelete` (registered by a content type's plugin through `addContentEditRoute()` and
  `addContentDeleteRoute()`, which also record the content type of each pattern: see docs/agents/pages/content-editing.md). A content type registers
  its permalink as before: `addRoute('/entry/:id/.*', '\Idno\Pages\Entity\View')`. `Entity\View` and `User\View` are not `final`, so a 1.x class that
  extends one still loads; such a subclass declares no `ACTION` of its own, names no action and serves nothing (its address is the 404). Each routed
  action is named by exactly one class. `debug:router` does not list routed actions.

THE FALLBACK. `Idno\Http\Controller\FallbackController` is the lowest-priority route, `idno_fallback` (`/{path}`, any path, any method, priority -1000,
`utf8: false`), a `#[SitePage(name: 'Idno\Pages\Homepage', publicOnPrivateSite: true, notFound: true)]`: the name the site's 404 page has always carried, so
its body class (`idno_pages_homepage`) is what themes and recorded answers know. `Idno\Legacy\LegacyRoutedPages` (`kernel.request`, priority 29; it acts
only when the legacy application booted, for a main request whose `_route` is `idno_fallback`, and fetches the table through a service closure) asks
`PageHandler::choiceFor($table, $request)` once (`routedFor()` for `toroPath()` and the REAL method: the class, the captured arguments, the `.md` rule;
kept on the request as `_idno_legacy_choice`, with what it was asked in `_idno_legacy_subject`). When the class declares `ACTION` ITSELF (a subclass
inherits the constant and is no page of that action), the action carries `#[RoutedByLegacyTable]` and its `#[SitePage]` allows both the real method and
the method an override header names, it sets `_controller`, `_route` (the attribute's), `_route_params` and `argument0`, `argument1`... (the captured
groups, in order: `PageContext::arguments()` reads them), `_idno_legacy_routed` and `_idno_markdown_suffix`, and removes `path`. From there the request
is a site page. It routes nothing for an address a controller's route takes in another method (`Idno\Http\ControllerAddresses`: the router is asked
for GET, POST, PUT, PATCH and DELETE, a disabled plugin's route not counting, about every spelling the table can resolve to the same page:
`ControllerAddresses::spellingsOf()`, the path info and `toroPath()` less the base URL, each raw and decoded once, slash runs made one, with one trailing
slash more or less; `Tests/Kernel/ControllerAddressesTest`), so no pattern of core's or a bundled plugin's table can take a controller's address: by
construction, the table is not asked for it. So a POST of `/profile/ada/edit/` (the form's address, GET only) is the
404 page and not the profile's friendly content path that a pattern of the table matches; `LegacyRouteLookup` answers such an address the same way.
Anything else stays the fallback's: `PageRequestListener` sees `notFound`, begins the page (`page/ready`, the template type from the
request: `PageLifecycle::detectTemplateType()`) with no method check, walled garden, form token or page event of its own, and the action throws
`NotFoundHttpException`, which `PageExceptionListener` draws as the site's 404 page, for every method (OPTIONS too). A malformed `Host` is refused by
Symfony before routing (its 400). `PluginRouteGate` hands a disabled plugin's route to the fallback, so its address is answered the same way.

- The route convention, checked by `Tests/Kernel/PageRoutesTest` for every site page route in the container's route collection but the fallback (the check
  itself, `Tests\Unit\Http\PageRouteConvention`, is pure): the path is `/{lead}<rest>{slash}` (`/{slash}` for the root) with
  `requirements: ['lead' => '/?', 'slash' => '/?']` and `defaults: ['lead' => '', 'slash' => '']`; the methods are exactly those the page declares plus
  HEAD (with GET) and OPTIONS (`SitePage::allowedMethods()`); a route whose last parameter may hold any byte (a requirement that is not a plain ASCII
  class) sets `utf8: false`, as the fallback does. `{lead}` and `{slash}` make one route answer `/x`, `/x/`, `//x` and `//x/` with no redirect (the
  optional slashes are captured, so Symfony's trailing-slash redirect never applies); Symfony also lets ONE more trailing slash match (`/x//`).
- A method the route does not list never matches it: the request reaches the fallback, which is the 404 unless the table routes it. A controller that
  serves a state-changing method lists it in `#[SitePage(methods: [...])]` and in its route.
- The `.md` suffix. A GET or HEAD whose path ends in `.md` is the Markdown form of a permalink where the table says so (`routedFor()`: the path as given
  matches a `MarkdownPermalink`'s pattern, or matches none and without the suffix matches one). A page that is the permalink of a post says
  `#[SitePage(markdownPermalink: true)]` and answers the form itself: `PageRequestListener` takes the `.md` off the last route parameter (`_route_params` and
  the request attribute are rewritten, so the controller reads the same slug in both forms), or takes `_idno_markdown_suffix` for a routed page;
  `PageContext::markdownSuffixRequested()` is set, and `LegacyPageLifecycle::enter()` (once the walled garden has let the visitor in) selects the
  `markdown` type (an explicit `?_t=` of another type wins). A route that takes no free parameter never matches `<path>.md`.
- A `markdownPermalink` page sends `Vary: Accept` on every answer to a GET or a HEAD (`PageRequestListener::onResponse()`: the HTML and the Markdown form, a
  refusal, a 304), and on none of these: the answer to OPTIONS; the refusal of a visitor of a private site (`PageRequestListener` marks the request,
  `NO_VARY`); a POST or DELETE. A visitor of a private site who asks `<permalink>.md` is refused in the type `_t` names (the HTML 403 page), not in Markdown.
- A site in a subdirectory. A site in `/blog` registers its patterns under it (`addRoute()` adds `IDNO_SUBDIRECTORY`, which the legacy bootstrap derives
  from `PHP_SELF`; `hijackRoute()` adds no prefix), Symfony's base URL is `/blog`, and the table is asked about the path with it (`toroPath()` and
  `REQUEST_URI` carry it). `?_t=` types are the page's (`?_t[]=x` asks for no type).
- `PageHandler` keeps the run-time table only: `addRoute()`, `hijackRoute()`, `addContentEditRoute()`, `addContentDeleteRoute()`, `addPublicRoute()`,
  `routedFor()`, `choiceFor()`, `recordedChoice()`, `toroPath()`, `isAccountPage()`, `isSettingsPage()`, `isRoutePublic()`, `getRoute()` and array access.
  `addPublicRoute()` takes a class or a site page's name, which need not be a class (the home page's, `Idno\Pages\Homepage`, is not one any more:
  `StaticPagesHomepageMatrixTest` holds a plugin's `addPublicRoute()` of it opening the home page of a private site).
  Its lookup is the old router's (Toro's) own algorithm (the exact key first, then the patterns in registration order), pinned against Toro itself by
  `Tests/Unit/Markdown/RouteLookupTest`. A plugin's controller needs nothing in the table: its `#[Route]` matches before the fallback.

**The Legacy pages plugin.** `IdnoPlugins/LegacyPages` ("Legacy pages", bundled, off on a new site and not in the rig's plugin list; the copy of a 1.x site and the MongoDB import switch it on once, `Idno\Upgrade\LegacyPagesPlugin`, see `docs/agents/upgrade.md`) serves the
`Idno\Common\Page` classes a plugin written for 1.x registers with `addRoute()` or `hijackRoute()`. Core has no branch, hook or registration for it; it
attaches through ordinary seams:

- `Service/LegacyPageRouting` (`kernel.request`, priority 30: after the router and `PluginRouteGate`, before `LegacyRoutedPages`; a plugin listener, so it
  runs only while the plugin is on, and does nothing when the legacy application is not booted) hands a request to `Http/LegacyController` (route name
  `plugin_legacypages_legacy`) when the table holds a `Page` subclass for its address: for a fallback request, the table's choice (`choiceFor()`); for a
  request a `#[SitePage]` controller matched, the choice for each spelling of the path (`LegacyPageRouting::spellingsOf()`: the path Symfony matched with
  the subdirectory, raw and decoded once, and `toroPath()`, each with slash runs made one), so a legacy page registered for an address a core or plugin
  controller serves takes it, as in 1.x. An address a controller serves (in the request's method, or in another: `ControllerAddresses`) is taken only
  when the choice's pattern names the path (`LegacyPageRouting::isLiteralFor()`: the exact key, or a pattern that is the path give or take its optional
  trailing slash and escapes, as `hijackRoute('/session/login')` or `addRoute('/feed.xml')`); a wildcard pattern (`/(.*)`, `/:id/?`) serves only the
  addresses no controller serves (`LegacyPagesTest::testABroadPatternTakesNoAddressAControllerServes`). A placeholder is never a legacy page.
- `LegacyController` returns a `Router\LegacyResponse`: a streamed response that sends no status line and no headers of its own, whose callback runs
  `Router\LegacyDispatcher::dispatch($choice)`. The dispatcher gives Toro the ONE entry the choice names (also `/` under the site's subdirectory), registers
  the 1.x `404` hook (`BarePage::noContent()`) and the `before_handler` hook that refuses a signed API request on an account page
  (`BarePage::deniedContent()`), and calls `\Toro::serve()`. The page reads the superglobals and writes with `header()`, `echo` and `exit`; its form token
  check, gatekeepers, walled garden, stateless rules and exception handler (`Page::exception()`, the 500 page) are `Idno\Common\Page`'s own, unchanged. The
  response pushes the request on Symfony's `RequestStack` while the callback runs, so `current_url()`, `current_path()` and `referrer()` answer in its
  templates. Only the first kernel booted in a process can dispatch (the dispatcher refuses a table that is not `Idno::site()->routes()`). `Router/` is
  outside the folders the plugin rules scan (`Http/`, `Service/`, `Console/`), because legacy code there calls `header()` and `exit`.
- With the plugin off, a registered Page class is unreachable: its address is the fallback's 404.
- Not supported even with the plugin on: subclasses of the old shells (`Idno\Pages\Homepage` is gone; a subclass of `Entity\View` or `User\View` is no page),
  the `.md` suffix for a legacy page, webmentions to a legacy page (`webmentionContent()` is never called), `PageHandler::hook()` and `serve()` (a page
  calls `\ToroHook::add()` itself), `reserveForController()`, and registration order against core pages (a legacy page whose pattern matches a core
  address takes it while the plugin is on). The plugin's tests are in `IdnoPlugins/LegacyPages/Tests/`, on a private site with the plugin enabled.

`Idno\Legacy\` is where the shims between the kernel and the legacy application live
(`LegacyBootstrap`, `LegacyServiceFactory`, `LegacySiteSettings`, `FatalErrorPage`,
`VerbatimLogFormatter`, `NotInstalledException`, for the site pages controllers serve `ControllerPage`, `BarePage`, `LegacyRoutedPages`, the placeholders,
`LegacyPageLifecycle`, `LegacyPageDrawer`, `LegacyHeaderReconciler` (with `HeaderQueue` and `PhpHeaders`) and the adapters `LegacyHomeStream`, `LegacySiteIcons`, `LegacyWebfingerDirectory` and
`LegacyMentionCandidates`, and for storage `LegacyRecordStoreFactory`,
`LegacyRecordDefaults`, `LegacyAccessContext`, and the `db()` service of SQL sites,
`RepositoryDataConcierge`, with `LegacySqlMaintenance`). They
exist to be removed as the legacy code is replaced. New code must not depend on anything
in `Idno\Legacy\`; depend on the interfaces in `Idno\Config\` and on injected services.
The only classes outside `Idno\Legacy\` (and outside the legacy `Idno\Core`, `Idno\Common`,
... code) that reference it in code is `Idno\Kernel`, for wiring (others name an adapter in a docblock only);
the entry points (`index.php`, `bin/console`, `Idno/start.php`) and the kernel configuration
(`config/services.php`, `config/routes.php`, `config/packages/monolog.php`) wire it too. No
other new code may.

A page a controller draws has a current page too (`Idno::site()->currentPage()`), because templates, helpers and plugins ask it for
the request's input, address, entity, owner, assets and status (`Idno\Core\Idno`, `DefaultTemplate`, `LegacyTemplateHelpers`,
`Syndication`, `Webmention`, the bundled plugins' entities all do), and a controller serves no `Page`. An attribute and a per-request
context in `Idno\Http\Page\` and two shims in `Idno\Legacy\` (all `final`, excluded from the container scan) provide it; the home page, the feeds, the search,
the tag pages and the small public endpoints are served through them (and the fixtures of the tests):

- `Idno\Http\Page\SitePage` (an attribute on a controller class or method; the method's wins; `SitePage::of()` takes an object, a
  `Class::method` string, an `[object|class, method]` array or an invokable, cached per class and method; a method that does not exist has the class's attribute) says which legacy page the
  controller serves: `name` (the page class: the body class and, through the controller wiring, `page/get`'s `page_class`; `Page::pageClassName()` is what the body class reads, and a legacy event carries `get_called_class()`, the same for a page that is its own class), `shell` (the class `name` is kept as a shell whose legacy
  routes it shadows; false when the class was deleted), `publicOnPrivateSite`, `accountPage`, `settingsPage`, `defaultType`, `methods` and `markdownPermalink` (a permalink that answers its `.md` form: see "Site pages, routed pages and legacy pages" and "Markdown output" (docs/agents/templates.md)).
  `Idno\Http\Page\PageContext` (not a service; the request's attribute `_idno_page`, `PageContext::of()` throws without one, `has()`,
  `attachTo()`) is the state a legacy page kept in its properties and the superglobals, for one request: `input()` (`requestField()`, a POST field over a
  query field, never a cookie; then `dataField()`: what `setInput()` set, then the fields of a `json` input and of the body of a request
  whose REAL method is not GET (an override header does not hide a body), the earlier winning, as `Page::parseJSONPayload()` merged them), `isXhr()` (`X-Requested-With`), the permalink flag, entity, owner, assets per class,
  status (200), the `.md` suffix flag, a recorded redirect and the work to do after the response, headers (`addHeader()` replaces, or adds with `$replace` false, the name in any letter case; never for `Cache-Control`, `Pragma` or `Expires`), caching (`setCaching()` takes the
  lines of `Cache-Control`, `Pragma` and `Expires`, a string or a list for each, and replaces the lines of the names it sets and no others, so the
  router's XHR lines and then `setNoCache()` add up as they did; `ownsCaching()` says the page asked; `cachingLines()`), `requestUri()` (the raw `REQUEST_URI`, which `Page::currentUrl()` uses) and `arguments()`
  (the route's parameters but `lead`, `slash` and the framework's `_*`, in order, or what `setArguments()` set). `PageContextResolver` gives a
  controller argument typed `PageContext` that of the request. `PageRedirect` (a `\RuntimeException` with the `location`, an optional `body` that an API request gets in place of a redirect, and the `status`, 302
  unless a 307 keeps the method) is what a page throws where a legacy page forwards and exits.
- `Idno\Legacy\ControllerPage` (a `Page`) answers what the legacy application asks of the current page from the context, and
  answers as `Page` does (`Tests/Kernel/ControllerPageEquivalenceTest` asks a real legacy page and a controller page the same questions
  of 36 requests: queries, an encoded plus, HEAD and PUT, `X-Forwarded-Proto`, `HTTPS`, port 443, XHR, a referrer, a malformed Host, a
  subdirectory install, `?_t=` types, POST over query, a `json` field, tables of `Accept` headers): `getInput()` is `Page::getInput()` line for
  line (the request's field, else a non-null default, goes through the filter; only when that is null is `setInput()` or the JSON payload read,
  so a non-null default hides them; the filter runs again on the result when the first answer was empty), `setInput()`, `xhr()` and `$xhr`,
  `$arguments`, `response()`/`setResponse()`, the entity, permalink, owner (false when none) and assets (false when none) accessors,
  `currentUrl()` (the configured `url`'s scheme, host and port plus the raw request address, so `doesPathMatch()` and `matchUrl()` work),
  `referrer()`/`getReferrer()` (the `Referer`, ''), `isAcceptedContentType()` (the request's `Accept`, else, when it is absent or empty, `REDIRECT_HTTP_ACCEPT` from the request's server bag, with the old
  algorithm, quirks included: a space after a comma stays in the key and a tie takes 1 off the quality), `isSecure()` (`Page::isSSL()`'s rule read
  from the request), `setNoCache()` (`Cache-Control: no-store, no-cache, must-revalidate, max-age=0` and `Pragma: no-cache`: the legacy page's
  third header, `post-check=0, pre-check=0`, is not sent), `setLastModifiedHeader()`, `pageClassName()` (the attribute's `name`);
  `getIcon()` and `forwardToLogin()` work through those. The one deliberate difference in input: a cookie is never input (a legacy page's
  `$_REQUEST` held cookies where PHP's `request_order` let it). Where a legacy page exits it throws what the response is made from:
  `deniedContent($title)` `AccessDeniedHttpException` (the title is its message), `noContent()` `NotFoundHttpException`, `goneContent()`
  `GoneHttpException` (each after setting the status), `forward()` a `PageRedirect` with the location `Page::forward()` computes (the template
  type, when it is not the default, in `_t`; the session closed first, as `finishEarly()` did; `forward_trace` logged and sent as
  `X-Idno-Forward-Trace`; a POST, PUT or DELETE sent as an XHR request cannot be redirected, so it is ENDED instead: `forward()` with `$exit` true throws `Idno\Http\Page\PageEnded`, which the listener answers as an empty response at the page's status (a legacy page's `forward()` exits there, with no `Location`), and with `$exit` false it returns; an API request gets the JSON
  `{"location": ...}` in the redirect's `body` instead of a `Location`), `exception()` rethrows (the controller
  wiring must not leave the exception handler `Page::init()` installs pointing at a `ControllerPage`); `forward($location, false)`, which a
  legacy page used to send the redirect and carry on, records the redirect on the context and returns, and `PageRequestListener::onResponse()`
  puts it on whatever the page answers (a 200 becomes the redirect; an API body is put before the page's); `AfterResponse::run()` for a
  controller page registers its work on the context (`PageContext::afterResponse()`) and forwards, the listener runs it on `kernel.terminate`
  (no time limit; a failure goes to `reportException()`), and the PageRedirect is turned into the response by `PageRequestListener::onException()`
  (`kernel.exception`, priority 10, which calls `allowCustomResponseCode()`: without it Symfony makes a 500 of the 200 an API request's forward or
  the empty answer of work after the response is; `Tests/Kernel/PageRedirectKernelTest` goes through the real kernel; a forward that went on, then one that exits: the second wins); `lastModifiedGatekeeper($timestamp)` answers a conditional request through the context (`PageContext::answerConditionally()`: a current copy stops the page with `PageNotModified`, as the legacy gatekeeper sent a 304 and exited; see "Adding a route") and
  `data()` is always empty (the context reads a JSON payload on demand). The Markdown members work from the request: `wantsMarkdown()` (the
  request's `Accept`, `format`, `_t` and the context's suffix flag), `sendVaryAccept()` (a `Vary: Accept` added to the context),
  `selectMarkdownIfWanted()`, and `drawMarkdown()`, which RETURNS the document (a legacy page echoed it and exited) and records the Markdown
  headers on the context; the canonical `Link` is kept apart (`PageContext::addHeaderOnSuccess()`) and added by the response listener only to a response whose
  status is 200, whatever the page's own status was, and the session's messages are used up as `drawPage()` did (`drawPageWithoutSideEffects($echo, $shell, true)`).
  `DefaultTemplate` reads the page's status (`pageStatus()`), not `http_response_code()`, for a `ControllerPage`. Every other member that would read the process's request, send a header, set the status,
  echo or exit throws a `\LogicException` naming it (`get()`, `post()`, `put()`, `delete()`, `head()`, their `_xhr` forms, `options()`,
  `webmention()`, `parseJSONPayload()`, `flushBrowser()`): the router's dispatch, which a controller replaces. `Tests/Kernel/ControllerPageMembersTest`
  walks every public method `Page` declares and fails for one that `ControllerPage` neither overrides nor lists as pure (with the reason; the list's
  methods are token-scanned for `header()`, `http_response_code()`, `echo` and `exit`; the static `isSSL()`, `getallheaders()`, `getBearerToken()` read
  the process's request and are called by class name, never through a page). Its constructor does not run Component's (no `init()`, no
  event hooks, no `page/ready`, and it does not make itself the current page): whoever draws the page does. A `null` context is a request for `/` served as the home page.
  `PageHandler::isRoutePublic()` (which takes a class name or the page), `isAccountPage()` and `isSettingsPage()` answer a `ControllerPage` from its
  attribute OR what was registered with the legacy router for the class it stands for (its `name`: `addRoute()` under
  `/account/` or `/admin/`, `addPublicRoute()`, `hijackRoute()` and the public flag of `addRoute()`), so a flag left off the attribute never opens what a
  registration closed and a plugin's opt-in keeps applying (an account page is a settings page, as a route under `/account/` is), and
  `Session::publicGatekeeper()` passes the page to `isRoutePublic()`. A route under `/account` or `/admin` whose controller is a site page must
  carry the flag: `Tests/Kernel/SitePageRoutesTest` scans every route (`{lead}`, `{slash}` and a leading subdirectory placeholder
  accepted) and fails for one that does not. The refusal of an API request on an account page is the lifecycle's `refusesApiRequest()`,
  which asks the attribute's own `accountPage` and `isAccountPage()` of the current page (`SitePageLifecycleTest` proves it for a flagged controller, `ControllerPageTest` for a
  class only the router knows). `Page::pageClassName()` is `static::class`, and `getBodyClasses()` builds the page's body class from it.
- `Idno\Legacy\BarePage` is a page with no content, for an answer no page produced (the 404 page and the 403 for an API request on an account page of the Legacy pages plugin's dispatcher, the 403 of
   `LegacyForbiddenPage`, and the stand-in current page of tests): it runs `Page::init()` as
  the home page did, and carries the home page's body class (`pageClassName()` is `Idno\Pages\Homepage`: the golden `not-found.html`).
  A test that listens for an event removes its listener (`Idno\Core\EventDispatcher::removeListener()`). Pinned by `Tests/Unit/Http/Page/PageContextTest` and `SitePageTest` (unit tier) and `Tests/Kernel/ControllerPageTest`.
- The page lifecycle of a controller (`Idno\Http\Page\PageLifecycle`, an interface; `Idno\Legacy\LegacyPageLifecycle` the adapter, aliased
  and public in `config/services.php` so that a test can ask whether it was built): what a legacy page did around its handler, in the same
  order. `PageRequestListener` (`#[AsEventListener]` on `kernel.controller` at priority 0, so before Symfony's attribute listeners (`ControllerAttributesListener`, which runs `#[IsGranted]` at -10000);
  constructor: the kernel and the lifecycle as a SERVICE CLOSURE) does nothing unless the request is the main one, `Kernel::legacyBooted()` and
  `SitePage::of($event->getController())` is not null: a plain controller, a sub-request, `/_upgrade/step`, a `bootLegacy:
  false` kernel and a kernel with the schema gate closed never build the lifecycle and install no PHP error handler
  (`Tests/Unit/Http/Page/PageRequestListenerTest`). In this order:
  1. A method the page did not declare is refused (`MethodNotAllowedHttpException`, 405) before anything is begun or fired. A page serves GET (and
     HEAD with it) and OPTIONS unless `#[SitePage(methods: [...])]` names more (`SitePage::allows()`); the route's `methods` must include
     `OPTIONS` (Symfony would answer 405 where a legacy page answered 204) and the declared methods.
  2. The `PageContext` is built and attached to the request, and `begin()` runs (`Page::init()`: the `defaultType` of the attribute set as
     input `_t` when the request names none, the template type from `_t` (`TypeChain::requested()`, requestable and existing types only), the
     current page made a `ControllerPage` whose XHR flag is still off, `$_SERVER['HTTP_REFERER']` made non-empty, `Idno::embedded()`, `page/ready`; PHP's own
     `X-Powered-By` is removed while headers are not sent, because the response adds the page's beside it). Then, for an XHR request that is not a GET, a HEAD or an OPTIONS (the router's
     `<method>_xhr` handlers sent them; an XHR GET and the HEAD that answers like it get the headers of the same request that is not XHR, which is a stated
     difference from the legacy router, pinned in `CachingHeadersTest`, `PortedPagesTest` and `SitePageLifecycleTest`), what the legacy router sent: `Content-Type: application/json` as a default only (the
     page's own type wins, as the shell's replaced it), `Last-Modified` now, and, as the page's caching (`setCaching()`, so the page owns those three
     names from here), `Expires: Mon, 26 Jul 1997 05:00:00 GMT`, TWO `Cache-Control` lines (`no-store, no-cache, must-revalidate` and `post-check=0,
     pre-check=0`) and `Pragma: no-cache`, in place of the session's lines (`LegacyHeaderReconciler` sends them).
  3. `refusesApiRequest()` (an `accountPage`, or a page the router registered as one, and `Session::isAPIRequest()`: the warning `API request
     to an account page refused: <name>` and the template type from `Accept`), for OPTIONS too, as the router's check ran for every method.
  4. OPTIONS: the controller is replaced by one answering 204 with `Access-Control-Allow-Methods: GET, POST, HEAD, OPTIONS, PUT, DELETE` and
     `Access-Control-Max-Age: 86400`, as `Page::options()` did. Nothing more.
  5. `mayView()` (`publicGatekeeper()`'s rule: a public site, or a logged-on visitor, or `publicOnPrivateSite`).
  6. `enter()`: the XHR flag is set (so `page/ready` saw it off, `page/head` sees it on, as for a legacy page), `autodetectTemplateType()`, then
     for GET `page/head` with `['page' => <the current page>]` and `page/get` with `['page_class' => <the attribute's name>, 'arguments' =>
     <the context's>]`; for HEAD `page/head` with the `page_class` and `arguments` and NO `page/get`, as a legacy HEAD (the controller still runs,
     for its headers; Symfony strips the body). For a declared POST, PUT, DELETE or PATCH: `page/head` with the page, then the session's form
     token is checked (a signed API request needs none) and only then `page/<method>` fires: a POST without it logs `Invalid token.`, adds the
     session message and forwards (a `PageRedirect`; an XHR page is refused instead), the others throw `AccessDeniedHttpException` ("The page you were on
     timed out."), an ordinary refusal: the site's 403 page, never reported (no critical line, no `oopsAlert()` mail), so a stranger's PUT
     cannot make the site mail its administrator (as a legacy page's `put()` and `delete()` refuse it, with `refuseWithoutToken()`); a legacy page fired
     `page/post` before it checked, which a listener may no longer see for a request that fails.
     Stated differences from a legacy page: an XHR POST, PUT or DELETE with a bad form token is
     refused with a 403 (a legacy page's `forward()` ends such a request with an empty answer at the status the page set, 200 when it set none, since a script's request cannot be redirected); PATCH can be
     declared on a controller's page and then gets the token check and `page/patch` (a legacy page had no PATCH: the router answered 404); and a method
     the page did not declare is a 405 with an `Allow` header (every legacy page had `post()`, `put()` and `delete()`, so PUT and DELETE reached the
     handler's defaults and only PATCH was a 404).
  EVERY refusal of a site page is drawn ONE way, as a legacy page's `deniedContent()` was: `PageExceptionListener` answers it with `PageRenderer::denied()` (the
  site's 403 page in the page shell for the web types, the JSON shell for `json`, the type's own form otherwise; the session's messages shown and used up; the session's
  caching lines; the headers of the type and the page's own; nothing logged as an error), whatever refused it: a refusal of an API request (step 3, Symfony Security's
  `AccessDeniedException`, with the session message `Account pages are not available to API requests.` the legacy router's refusal added; the type autodetected, so a
  signed request is answered in JSON), the walled garden's (step 5, an `AccessDeniedHttpException`, the type from `_t` only: `publicGatekeeper()` ran before `Accept` was
  read), `#[IsGranted]` on the method (after `page/get`, as a legacy gatekeeper ran in the handler) and the page's own `deniedContent()`. `DeniedResponder` answers only
  controllers that are not site pages. Steps 3 and 5 run no `page/head` or `page/get`. The one difference from a legacy refusal of an API request: the 403 is drawn in the
  page itself (the legacy router built a second page, which said `page/ready` again). `SitePageDrawingTest::testEveryRefusalOfASitePageIsDrawnAsALegacyPagesDeniedContent`
  compares each, status, headers and body, with the legacy refusal of the same caller in the default, json and markdown types.
  On the response (`kernel.response`, priority 16, before the reconciler) of a site page the listener adds `standardHeaders()` (`X-Powered-By: https://idno.co`,
  `X-Clacks-Overhead`, `X-Idno-Build-Fingerprint`: none when `IDNO_UNIT_TEST` is defined, as `init()` sent none), the context's default headers
  (only where the response has none of the name), the context's headers (a name replaces the controller's unless the page began it with
  `addHeader(..., $replace: false)`: `PageContext::replacesHeader()`; `Link` is added). The caching the page asked for is NOT put on the response: see the header rule.
  `LegacyPageLifecycle::reportException()` is what a legacy `Page::exception()` reported (one critical line `<message> [<file>:<line>]`, the
  `error.exception` statistic, `Logging::oopsAlert()`) and never throws; `PageRequestListener::onTerminate()` calls it for work after the response
  that fails. Pinned by `Tests/Characterisation/SitePageLifecycleTest` (over HTTP, on `Tests\Fixtures\SitePageFixtureController`: the routes
  `/{lead}_test/site-page/{state,public,account,typed,args/{word},post,patch,undeclared}{slash}`, in the convention of a page's routes),
  and `Tests/Kernel/LegacyPageLifecycleTest`. `Tests/Kernel/SitePageRoutesTest` scans the real route collection for a
  site page under `/account` or `/admin` without its flag.
- Errors on a site page (`Idno\Http\Page\PageExceptionListener`, `#[AsEventListener]` on `kernel.exception` at priority 2, a service in a scanned
  directory; constructor: the kernel, and the renderer and the lifecycle as SERVICE CLOSURES). It does nothing, and builds nothing, unless the request is the main one,
  `Kernel::legacyBooted()` and the request carries a page context (`PageContext::has()`): the fallback, `/_test/*` routes, `/_upgrade/step`, a `bootLegacy:
  false` kernel and a closed schema gate never fetch the renderer or the lifecycle (`PageExceptionListenerTest`). Priority 2 puts it above the firewall's exception listener (1), which answers the Security exceptions of every controller that is not a site page,
  and above Symfony's `ErrorListener` (0), which logs: a response set here
  stops propagation, so Symfony never logs a site page's exception (no `request.ERROR` or `request.CRITICAL` line for it). What it answers, in the request's template
  type, each with `allowCustomResponseCode()` so that the kernel keeps the status:
  - `NotFoundHttpException` (what `ControllerPage::noContent()` throws): `PageRenderer::notFound()`; `GoneHttpException` (`goneContent()`): `gone()`;
    `AccessDeniedHttpException` (`deniedContent($title)`, its message the title, and the walled garden's refusal): `denied()`; each logs nothing.
  - a Security exception (`AccessDeniedException`: `#[IsGranted]`, the lifecycle's API refusal; `AuthenticationException`, a failed `#[IsCsrfTokenValid]` among them):
    `denied()` with no title, as `deniedContent()` with none; nothing logged, nothing reported.
  - a `PageNotModified` (`answerConditionally()`) never reaches it: `PageRequestListener::onException()` answers it with its 304 before this listener runs, logging and reporting nothing.
  - a `PageRedirect` (`forward()`) never reaches it: `PageRequestListener::onException()` (priority 10) answers every one of a main request first, with
    `PageRedirect::toResponse()`, logs nothing and forgets a forward the page made and went on from. A forward the page made and went on from is carried by the
    page's own response by the same rules (`PageRedirect::statusWithLocation()` and `PageRedirect::contentType()`, the JSON type, the one deliberate addition: a legacy page sent none).
  - any other `\Exception`: `PageLifecycle::reportException()` FIRST (what `Page::exception()` reported: one critical line `<message> [<file>:<line>]` from the site's
    logger, the `error.exception` statistic, `Logging::oopsAlert()` under the same conditions), then `PageRenderer::error()`: status 500, `pages/500`, which shows the
    exception's message only when `ExceptionMessage::forVisitor()` says so (friendly, or `debug`), and for `json` and `jsonp` the shells' `exception` object. So a 500 is logged
    once, by the site's logger, as a legacy page's was.
  - an `HttpExceptionInterface` with a 5xx status (a `ServiceUnavailableHttpException` a page chose to throw) is a failure of the page like any exception: reported once and drawn as
    the 500 page at its own status (`PageRenderer::error($context, $e, $status)`), carrying the headers the exception asks for (`getHeaders()`: `Retry-After` of a
    503), on the plain-text answer too. Any other HTTP exception below 500 (a bad request, a method not allowed) is left to Symfony,
    which logs and answers it as it does for any controller.
  - an `\Error` (a `TypeError`, a call on null): Symfony dispatches nothing for it, so `PageRequestListener::onControllerArguments()` (`kernel.controller_arguments`, priority
    -10100: after the attribute listeners such as `#[IsGranted]` (-10000), which read the controller's own signature) replaces the controller of a site page, for the main request with the
    legacy application booted, by one that calls it with its resolved arguments and throws `Idno\Http\Page\PageError` for an `\Error`, carrying the original as `previous` and as
    `$error`. The listener unwraps it, so the logged class, message, file and line are the ORIGINAL error's, and the answer is the same as for an exception: reported once and drawn as the
    500 page (the message under `ExceptionMessage::forVisitor()`'s rules: an `\Error` is technical, so shown only when `debug` is set). Other controllers and the Legacy pages plugin's legacy pages keep
    today's behaviour, an `\Error` ends at `FatalErrorPage`. The wrapper is given the attributes the controller had, less `#[Cache]` (refused above), so the
    attribute listeners of the phases after it still see them. An `\Error` thrown by a listener of the page's own events while the page is begun or entered
    (`PageRequestListener::onController()`: a plugin's `page/head` listener) is carried as a `PageError` too. Not covered: an `\Error` thrown by an argument resolver or by
    another Symfony listener (it ends at `FatalErrorPage`).
  - a Security exception anywhere in the chain of `previous` exceptions (`AccessDeniedException`, `AuthenticationException`) is the refusal it is, as the firewall's own listener reads the chain. So an exception that merely WRAPS a Security exception (a Twig `RuntimeError` around an
    `AccessDeniedException`) is answered as the refusal, a 403, and is neither reported nor mailed nor drawn as the 500 page, exactly as for any Symfony controller;
    but it is logged once, as a warning that names the wrapping exception's class (never its message or anything of the request), so that a real fault whose
    chain holds a refusal is not silent (the listener takes the site's logger as a service closure; `PageExceptionListenerTest`,
    `SitePageDrawingTest::testAWrappedRefusalIsARefusalAndIsLoggedOnceAsAWarning`).
  - when drawing the answer throws (a template, a plugin's extension of the shell), the answer is a plain-text response of the same status (the status's own words, `Cache-Control:
    no-store`; for the 500 nothing of the exception), and the drawing failure is reported once; no second error page is drawn, so nothing loops.
  `framework.handle_all_throwables` stays FALSE (see "Kernel and services" (docs/agents/kernel-and-services.md)): turning it on would also change what an `\Error` in any `kernel.request` listener of any request becomes,
  which the controller wrapper above avoids. Differences from a legacy page's error: a 5xx HTTP exception is drawn at its own status (a legacy page's exception handler always sent 500).
  Other differences from a legacy page's error, each pinned in `SitePageDrawingTest` (the one in the structured data's `url` is normalised in the comparison and nothing else): a legacy
  500 page was drawn after its request had left the request stack, so the `url` of its structured data was empty and a page under `/admin` or `/account` that threw was drawn in
  the account shell; a controller's 500 page says its address and is drawn in the shell of its directory. An exception after output began is answered as before (the output
  stays, the page follows it, the status is what PHP could still change). Pinned by `PageExceptionListenerTest` (unit tier), `SitePageDrawingTest` (`testErrorPages`:
  the 404, 410, 403 and 500 against a real legacy page for the same case, thrown directly and through the current page as legacy code calls it, in five template types, as
  a visitor and a member, in the settings directories; `testARedirectAndA404LogNothing`, `testA500LogsOneCriticalLine`,
  `testAnExceptionThrownAfterOutputBeganIsAnsweredAsALegacyPageDid`, `testAPageThatCannotBeDrawnEndsAsPlainTextAndIsReportedOnce` (one `Content-Type`),
  `testAnErrorIsTheSites500PageAsItIsForALegacyPage`, `testNothingTechnicalIsShownWhenDebugIsOff` (a site with `debug` off: a friendly exception, a technical one, a 5xx and an `\Error`, in the web page, JSON, JSONP and Markdown types, the same as a legacy page, nothing technical shown), `testAServerErrorExceptionIsTheSites500PageAtItsStatus`, `testAClientErrorExceptionIsSymfonysAndNotReportedAsAFailure`, `testAnErrorAndAServerErrorAreMailedToTheAdministratorAsAnExceptionIs`,
  `testAWalledGardenRefusalIsTheDrawn403`: the caching lines of the refusal, line by line) and `SitePageLifecycleTest::testAWalledGardenRefusalIsTheDrawn403AndIsNotLoggedAsAnError`. The `throw-*` cases of the two
  fixtures (`LegacyDrawPage`, `SitePageFixtureController`) stay identical.
- A page's messages and form errors go through `Idno\Templating\TemplateTranslation` (`translate()`, `plural()`; injected, never `Idno::site()`), whether they are left for
  the next page (`SessionMessages::add()`, `addError()`, `addAtStart()`) or drawn in this one; a legacy class translates with `Idno::site()->language()->_()`. Text a person
  or another site supplied is a substitution into the translated sentence and is escaped where it is printed. `Tests/Unit/Translation/UntranslatedMessagesTest` fails for a message that starts with English: a call of `add`, `addError` or `addAtStart` on the `$messages` list in `Idno/Http/`,
  `Idno/Install/` or a bundled plugin's `Http/` and `Service/` (and of the legacy session's `addMessage()`, `addErrorMessage()` and `addMessageAtStart()` anywhere in core and the
  bundled plugins) whose first argument is a string literal, the start of a concatenation or of a `sprintf()` format, or a string with a variable in it; and for a page's code that
  translates a bare variable (`translate($text)`) where the variable is not a parameter marked `#[Idno\Translation\TranslatedText]`. The mark is how a helper (`say()`, `escaped()`,
  `error()`) that translates the text it is given is read by `build-lang` (`PotGenerator::markedHelpers()`: the literals the calls in the same file give for that parameter are extracted), so a
  string passed to a helper is in the catalogue; a text kept in a variable is translated where it is made (a `translate('...')` in each branch). The allow-list
  (`Tests/Unit/Translation/fixtures/untranslated-messages-allowlist.php`) is for text that is the same in every language.
- Drawing a site page into a Response (`Idno\Http\Page\PageRenderer`, a service in a scanned directory, public because `ControllerPage::forward()` takes the
  forward rule from it; it depends on the interfaces `PageDrawer` and `Idno\Templating\TemplateTranslation`, so that a test can double it, and
  `Idno\Legacy\LegacyPageDrawer` implements `PageDrawer` over `Idno::site()`, built when the renderer is and reading the application only when something is
  drawn). `page($context, $vars, $status = 200, $shell = 'shell')`: the status is the context's when the caller passes 200 and the page set another
  (`setResponse()`), and the context is given the status it ends with, because templates read the page's status (`http_status()`); the body and the headers
  come from `PageDrawer::drawPage()`, which sets the variables on the SITE's template object (so `leaked_user()`, a JSON page's printed variables and a
  template that reads what an earlier draw left behave as on a legacy page), puts `http_response_code($status)` in place for the draw (the Markdown shell reads
  it) and back afterwards (a process that had none, the CLI's, has none again: `header('HTTP/1.1 0')`, PHP having no call that unsets it; and once the output has begun nothing is set, because PHP warns), and calls `DefaultTemplate::renderPage($status, $shell)`: `drawPage()`'s work (the
  shell chosen, with the `/admin` and `/account` overrides; the session's messages taken and flushed, so they are shown once; the session closed; the headers of the
  template type worked out BEFORE the draw, as `sendShellHeaders()` did; the private settings-shell flag reset afterwards) with the headers returned as `[name, value]`
  pairs instead of sent and the shell returned instead of echoed. The headers the DRAW sent itself with `header()` (a plugin's extension of `shell/headers`, a
  third-party shell: the extension point `shell/headers` still is) are taken too, and so is what the draw does to the type's own: under a web SAPI `LegacyPageDrawer` sends
  the type's headers into PHP's list at the moment `drawPage()` sent them (`DefaultTemplate::renderPage()`'s `$sendHeaders` callback: after the session is closed, before the
  shell is drawn), reads `headers_list()` before and after, and `Idno\Http\Page\AddedHeaders::between()` (pure) works out the lines that are new and whether each replaced a
  header of its name (it did when PHP's line is gone), was added beside it, or, with none held, replaces unless `ShellHeaders::replaces()` says the name is added (`Link`); the
  new lines are removed from PHP's list (what PHP held of those names put back) and carried on the `DrawnPage`, each with its replace flag as a third element: so a
  third-party shell's own `Content-Type` wins over the type's declared one, a plugin's `Access-Control-Allow-Origin` replaces core's, one added beside it is sent after it, a
  `header_remove()` of one of the type's headers takes it off, and nothing is sent twice. The read-back is in a `finally`: a draw that fails leaves none of the headers it (or the type) sent in PHP's list, so the error page that answers is not given them. A status the draw set with `http_response_code()` is the response's
  (`DrawnPage::$status`) and a `Location` it sent is answered as PHP answers one (302 unless the status is a 201 or a 3xx: `PageRedirect::statusWithLocation()`). Under the CLI
  (no list) the type's declared headers are the response's, unchanged (`SitePageDrawingHeadersTest`, a site with `IDNO_TEST_DRAW_HEADERS=1` and the templates of
  `Tests/Fixtures/DrawHeaders`). A cookie is never taken (PHP adds the session's), and where PHP keeps no list (the CLI) there is nothing to take: that is observed over HTTP, a
  `php -S` of the test's own. The response takes each pair with its flag (without one, `ShellHeaders::replaces()`: every name replaces but `Link`), so a repeated
  header keeps its order, and `Content-Length` is the length in bytes of the body, as a legacy page sent it (a HEAD answer keeps it: it is the GET's);
  `PageRequestListener::onResponse()` works the length out again, last, when the response has one or work is registered after the response, so that a forward's body put
  before the page's is counted (the one place it is computed after any redirect body). Not set by the renderer: the standard and caching headers (the listener's).
  `template($name, $vars)` draws one template with the variables set the same way. `notFound()` (`pages/404`, title `t("This page can't be found.")`), `gone()`
  (`pages/410`, `t("This content isn't here.")`), `denied($context, $title = '')` (`pages/403`) and `error($context, $e)` (`pages/500` with `exception`, title
  `Exception`) set the context's status (404, 410, 403, 500) and draw the body before the shell, as `noContent()`, `goneContent()`, `deniedContent()` and `exception()`
  did; they log and alert nothing (`reportException()` is the listener's: a caller that uses `error()` alone gets no report). The forward has ONE rule,
  `PageRenderer::forward($context, $location, $end, $status, $frames)` (what `Page::forward()` did): null for an XHR POST, PUT or DELETE (the page cannot be redirected: its caller, `ControllerPage::forward()`, ends the page with a `PageEnded` when it was to end,
  and goes on when it was not); an empty location is the site's address (`PageDrawer::displayUrl()`); a template type other than `default` is carried in `_t` (`PageDrawer::urlWithVar()`, the template's
  own `getURLWithVar()`); the session is closed first when the page ends (`PageDrawer::finishSession()`, `finishEarly()`); the trace when the site sets `forward_trace`
  (`PageDrawer::forwardTrace()`: `X-Idno-Forward-Trace` on the context, `trace` in the JSON); and an API request, decided by the SESSION's flag (`PageDrawer::isApiRequest()`,
  `Session::isAPIRequest()`, which stays true when a stateless credential left the request anonymous, a blocked member's signed request) is not redirected but given
  the JSON `{"location": ...}` at the page's status. It returns a `PageRedirect`, made into the Response without deriving anything again by
  `PageRedirect::toResponse()` (a pure method, the ONE place it is built: `PageRequestListener::onException()` answers a thrown redirect with it too, so the two never differ:
  a `Location` and an empty body at PHP's status for a `Location`, or the JSON body with `Content-Type: application/json`: the legacy page echoed the JSON with no type of its own,
  so `text/html`, the one difference); `redirect($context, $location = '', $status = 302)` is `forward(...)->toResponse()` (an empty answer at the page's status where the forward does nothing),
  and `ControllerPage::forward()` is the same `forward()`, so a thrown `PageRedirect` and a returned redirect never differ. A forward keeps the status the page set when PHP would keep it (a 201 or a 3xx: pinned by `SitePageDrawingTest::testAForwardOfAPageThatSetA201KeepsIt`), else it is the `$status` asked for (302). `PageDrawer` has methods beyond drawing for this
  (`isApiRequest()`, `finishSession()`, `forwardTrace()`, `displayUrl()`, `urlWithVar()`). A page under `/account/` that a VISITOR sees (the registration page) must not be drawn in the settings shell that `drawPage()` chooses
  for an address under `/account/`: `PageRenderer::pageInExactShell($context, $vars, $status, $shell)` draws it in the shell named, through the separate interface `ExactShellDrawer` (`LegacyPageDrawer` implements it beside `PageDrawer`, which is
  not changed, so its test doubles stay as they are; a renderer built without one throws a `\LogicException`): `DefaultTemplate::renderPage(..., exactShell: true)` skips the directory and settings-page override for the `default` type ONLY, so every other
  type is chosen as for any page (a JSONP request of such an address is still answered as the HTML settings page, never as a script). The answer says no `Content-Length`, as the legacy page that drew the shell by itself (`echo`, then `exit`) did
  not. `PageRenderer::templateOnACopy()` (also `ExactShellDrawer`) draws a body with its variables on a COPY of the site's template object, for values that are credentials (an invitation's code), which the JSON and JSONP output of a page would print
  from the site's own object. Pinned by `Tests/Unit/Http/Page/PageRendererTest` and `AddedHeadersTest`
  (doubles), `Tests/Kernel/LegacyPageDrawerTest` (the CLI's status) and, over HTTP on a private site, `Tests/Characterisation/SitePageDrawingTest`: a REAL legacy page
  (`Tests\Fixtures\LegacyDrawPage`, registered in the test environment by `TestEventHooks` on `plugins/loaded` at `.../draw-legacy`, with a class of its own under `/admin/`
  and `/account/`) and the fixture controller (`.../draw-new`, `Tests\Fixtures\SitePageFixtureController`) do the same for each `case` (`draw`, `drawmessage`, `permalink`,
  `notfound`, `gone`, `denied`, `error`, `technical`, `redirect`, and the `throw-*` cases that stop the page by a call or an exception: see "Errors on a site page") and the two answers are compared whole: the status, every header by name with a repeated header's values in
  order, and the body, in every template type (`default`, `json`, `jsonp`, `rss`, `jsonfeed`, `kml`, `markdown`, `activitypub`), as a visitor and a member, in the two
  directories that have a shell of their own, by `Accept` and as an XHR request, for a HEAD, and for a signed API request (also of a blocked member). What the
  comparison treats as the same: the name of the page in its own address (also in the base64 of a `fwd` link, and the class in the body's classes), a stack trace, the
  transport's headers (`Date`, `Server`, `Connection`, `Transfer-Encoding`), a cookie but for the session id and its date, `Content-Length` as the length of its own body (and
  present for a HEAD, where it is the GET's), the space after the `;` of a media type. Every other header is compared line by line, in the order sent (`Cache-Control` included: one line, the
  session's, never the second a response computes, and no `X-Robots-Tag`). The cases `cached` (`Last-Modified` set through the context, a fixed time) and `no-cache`
  (`setNoCache()` through the current page) carry the caching rule. Keep a case of the two fixtures
  identical.

- The headers of a site page (`Idno\Legacy\LegacyHeaderReconciler`, `kernel.response` priority 8, after `PageRequestListener::onResponse()` (16) and before Symfony's
  `ResponseListener` (0); it does nothing unless the request is the main one, the legacy application booted, the request has a `PageContext` (a legacy page's request has none); `reconcile(Response, PageContext, bool $knownType)` is the same rule for a caller that has a response in hand). A legacy page's caching headers
  are PHP's: the session's cache limiter queues `Expires: Thu, 19 Nov 1981 08:52:00 GMT`, `Cache-Control: no-store, no-cache, must-revalidate` and `Pragma: no-cache`
  at `session_start()` for every request, a visitor's too, a page adds `Last-Modified` with `header()` (the newest listed post's `updated` on a stream) and sends no
  `ETag`; the legacy router sends its own lines for an XHR request of a legacy page (a page a controller serves answers an XHR GET and HEAD with the lines of the same request that is not XHR) and `setNoCache()` two `Cache-Control` lines and `Pragma`. A Symfony `Response` always has a
  computed `Cache-Control` (sorted, `no-cache, private`, or `private, must-revalidate` once `Last-Modified` or `Expires` is set; `ResponseHeaderBag` recomputes it
  whenever one of those is set) and a `Date`, and `Response::sendHeaders()` sends every header but `Content-Type` with `header($line, false)`, after what PHP holds:
  without a rule a page sends two `Cache-Control` lines. The rule: (1) `Cache-Control`, `Pragma` and `Expires` are never the response's (taken off it, however it came by
  them), and PHP's lines are sent as PHP queued them; (2) for a name the page asked for with `PageContext::setCaching()` (`ControllerPage::setNoCache()` does), PHP's
  lines of that name are removed and exactly the lines the page asked for are queued with `header()`, the first replacing, the others added: so `Cache-Control` may
  be two lines, and `Expires` stays the session's after `setNoCache()`, as it did; where PHP keeps no header list (the command line, or after output began: every
  in-process test) the response carries what the page asked for, one line a name; (3) `Last-Modified` is the response's when it has one (PHP's queued line is
  removed), else PHP's stands; (4) a response with no `Content-Type` and a type that declares none (a third party's) takes the `Content-Type` PHP queued, because a response
  with none is given `text/html` when it is prepared and sends it replacing PHP's; (5) everything else (`Link` from `page/head` and the plugins, `Vary`, `X-*`), `Date`
  and `Set-Cookie` is left alone, the response's lines beside PHP's, so `Link` values add up; (6) nothing else is the page asking for caching: a `Cache-Control`, `Pragma` or `Expires` that is merely on the response (a controller set it, or a `BinaryFileResponse` did:
  it sets `public` by itself) is NOT honoured, so a page is never made more cacheable than the session's lines by accident. It is taken off the response like the computed one; in
  debug mode a value the framework did not set itself (the three `Cache-Control` values a response computes and a `BinaryFileResponse`'s `public`) is refused with a
  `LogicException` naming `PageContext::setCaching()`, and otherwise it is ignored and one warning is logged for the process. `PageContext::addHeader()` refuses the three names too. A site page's refusal or file response must not set `Cache-Control`, `Pragma` or `Expires` on the Response object (a port of the legacy file page's admin-only 403, which sent `private, no-store` itself, asks through `setCaching()`); the two answers the site makes itself are exempt, with their `no-store` replaced by the session's lines: a refusal (`DeniedResponder`) and the plain 500 that `PageExceptionListener` answers when the error page cannot be drawn (both mark the request with `DeniedResponder::ATTRIBUTE`), so in debug mode a page whose error page fails still answers a 500 and never an exception.
  A file-serving site page asks the supported way for what the file page sent before it moved to a controller (`FileController`, below): a public file `Pragma: public`, `Cache-Control: public` and a
  30-day `Expires`; a restricted one `Cache-Control: private, no-cache`; an administrators' one `Cache-Control: private, no-store` and `Pragma: no-cache`; `Last-Modified` is the
  entity's, through `addHeader()` (it replaces the one `BinaryFileResponse` sets from the file's date); `ETag` is none unless the controller sets one; `Accept-Ranges`, range
  answers and `Content-Disposition` are the `BinaryFileResponse`'s (`SitePageDrawingTest::testAFileASitePageServesKeepsWhatTheLegacyFilePageSent`). The rule runs again at priority -20,
  for whatever sets caching on the response after the first pass. Symfony's `#[Cache]` is refused on a site page in debug mode (`PageRequestListener`: a `LogicException`) and ignored
  otherwise: the controller wrapper is not given the attribute, so its listener never runs; a refusal's own `no-store` (`DeniedResponder`) is not an ask either;
  (7) an empty answer (an OPTIONS 204) is sent the `Content-Type` PHP's `default_mimetype` gives it, as a legacy page's was (a prepared empty response drops its type and
  switches the default off for the process: the setting is recorded before and put back by the second pass, and by `kernel.terminate` should something have stopped it); (8) `X-Robots-Tag: noindex`, which Symfony's `DisallowRobotsIndexingListener` (-255) adds in debug mode, is
  taken off a site page's response (priority -300) only if it was not on the response before that listener ran (`noteRobotsTag()`, -250), so a page that says `noindex`
  keeps it in every environment, and a legacy page never had the one Symfony adds; the responses of every other controller (`/_upgrade/step`, `/_test/*`) keep it and keep every header they have. A
  header a draw sends itself with `header()` for one of the three caching names stays in PHP's list (`AddedHeaders` never takes them): it is PHP's to send. The seam over
  PHP's functions is `Idno\Legacy\HeaderQueue` (`listed()`, `queued()`, `remove()`, `send()`; `PhpHeaders`), so the rule is tested against a recording double
  (`Tests/Kernel/LegacyHeaderReconcilerTest`) and over HTTP in `Tests/Characterisation/CachingHeadersTest` (the real pages, line by line, for a visitor and a member, written
  from what the site sent before any page was ported), `SitePageDrawingTest` (`cached`, `no-cache`, the `Link` lines, no `X-Robots-Tag`), `SitePageLifecycleTest` (XHR). Two differences from a legacy page remain, neither of them a caching header: the order of lines of DIFFERENT names (PHP's lines first, then the response's), and
  `Date`, which the response always carries and which therefore comes after PHP's lines, where the server wrote its own first. (OPTIONS had a third, its `Content-Type`:
  it is the same now.) Every call to PHP's header functions on the controller path (`LegacyPageDrawer`, `LegacyPageLifecycle`, the reconciler) goes through `HeaderQueue`
  (and `ini_get`/`ini_set` of `default_mimetype`: `HeaderQueue::defaultMimetype()`); `HeaderSeamTest` scans every file of `Idno/Http/` and the page-path adapters of `Idno/Legacy/` for a direct call, with only `PhpHeaders` allowed (the install redirect is `InstallGateListener`'s response); the drawer asks `listed()` again before it reads PHP's list back, because a draw may have flushed output.
