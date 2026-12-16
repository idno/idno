# Home page, feeds, search, tags and the small public endpoints

Reference for Idno's coding agents and contributors. The core rules are in `AGENTS.md`; read this file before you change code in this area, and update it in the same change when behaviour changes. Cross-references name the file that holds the section.

- THE FEED READER IS REMOVED. Following a FEED (a site's RSS, Atom or h-feed, to read its items in the site) never worked on a supported PHP, and nothing linked it: `Idno\Core\Reader::parseFeed()` and `getFeedDetails()` called
  `\DOMDocument::loadHTML()` statically, which is an `\Error` on PHP 8 (`@` does not stop it), so `/following/add/` and `/following/confirm/` answered the 500 page before any record was made and `/following/refresh/` read a collection nothing
  wrote to (`Subscription`, `Feed` and `FeedItem` redeclared the private property `$collection` that `Entity` keeps, so a save went to `entities` and a read to `reader`). It is deleted, not repaired: `Idno\Core\Reader` (and
  `Idno::site()->reader()`, the `reader` service), `Idno\Entities\Reader\Feed`, `FeedItem` and `Subscription`, the pages `Idno\Pages\Following\Add`, `Confirm`, `Refresh` and `Home` and the stream page `Idno\Pages\Stream\Home`, the
  templates `following/*`, `entity/FeedItem`, `entity/Subscription` and `content/feed/end` (the Twig files and their `classic` copies), the test route `/_test/hostile/feed`, the `simplepie/simplepie` dependency, and the follow
  bookmarklet's offer to subscribe to the followed person's feed (it follows the person and says so). The five addresses `/following/`, `/following/add/`, `/following/confirm/`, `/following/refresh/` and `/stream/` register nothing: each is in `omitted` in
  `Tests/Kernel/fixtures/core-routes.php` with its reason, and is the site's 404 page for every viewer and method. WHAT STAYS: following a
  PERSON (`User::addFollowing()`, the `follow` and `unfollow` events, `/account/settings/following/` and its bookmarklet at `/account/settings/following/bookmarklet/`, which `FollowController` serves, the `pubsub_pending`, `pubsub_self`, `pubsub_hub` and `pubsub_secrets` fields of a user) and WebSub for those follows (`Idno\Core\WebSub`, the callback controller), which never
  depended on these classes; the member's drafts page; the `reader` COLLECTION and its table `idno_reader` (the baseline migration creates it and is never edited: it keeps `access`'s index), the 1.x upgrade's copy of the 1.x `reader`
  tables into it (`LegacyDataCopier`, the progress label "Feed reader") and the MongoDB import's of the `reader` collection, because no record is deleted or migrated. WHAT HAPPENS TO A STORED RECORD of a removed class (an upgraded
  site's, in `reader`, or one a save of the old classes put in `entities`): it stays in the database untouched and is in the export archive's SQL dump; no code reads it. A lookup that meets it (`Entity::getFromAll()` and the
  listings built on it, the home page, the profile, a feed, the drafts page) skips it, because `EntityRepository::hydrate()` and `DataConcierge::rowToEntity()` give nothing for a class that does not exist; `getByUUID()` and
  `getByID()` give false, so its address `/view/<id>` is the 410 page; a count (`countFromAll()`, the drafts page's total) still counts the record, as it counts any record whose class is gone. A copy of a 1.x database stores its
  `type` as the class name (no alias is declared for the removed classes: `AttributeTypeMap::typeFor()` gives the name back). Pinned by `Tests/Kernel/RecordsOfClassesThatNoLongerExistTest` (rows of each removed class in both collections;
  the listings, pages and the record's address; the rows and the dump) and the copier's test of a 1.x `reader` row. The declared indexes `feed_url` on the three classes and
  the entity-level ones (`slug`, `shorturl`, `url`, `canonical`) those classes carried into `reader` are not declared any more, and an index is never dropped: a database made by an earlier build keeps `ix_feed_url`, `ix_slug` and
  the others on `idno_reader` (unused), and a database made now has only `access` there (the rig's databases need recreating, `composer test:down` then `test:up`, for a fresh one; `UpgradeCommandTest::CORE_INDEXES` and
  `EntityAliasesTest` expect `reader` to hold `access` alone). A third-party plugin that extends or names one of the deleted classes stops the site booting until it is disabled.
- `PageShell::delegate(\Closure $serve)` runs `$serve(PageContext): Response` on the request being served as a controller would. The context is built from the
  request on Symfony's `RequestStack` (which `LegacyResponse` pushes while legacy code runs; the process's request where there is none) and from what the shell
  holds: its `arguments`, the inputs it was given with `setInput()`, its owner, entity, permalink flag and status, and the `#[SitePage]` of the action the shell names (below)
  under `static::class` (`SitePage::withName()`: a copy with every other argument the same), so the body class and the page the events name are the subclass's
  and the flags are the action's. A `ControllerPage` over the context is the current page while `$serve` runs, and the shell again after (what
  the page learned, its owner and status, is copied back). The `Response` is written as a legacy page writes one: the headers the page asked for are put on it, the
  header rule (`LegacyHeaderReconciler::reconcile()`) keeps the session's caching lines, `http_response_code()`, each header with `header()` (through `PhpHeaders`),
  and the body is echoed; the headers the page asked for are put on the response by `PageContext::applyTo()`, the one rule the controller's response listener
  (`PageRequestListener`) follows too. EVERY response the shell writes then ENDS THE REQUEST (`exit`), as `drawPage()` (which echoed and exited) and `forward()` did,
  whatever its status: code a subclass puts after `parent::getContent()` (a second page, say), Toro's `after_handler` and `after_request` hooks and `kernel.terminate`
  never run after a page served through a shell, as they never ran after the legacy page (`HomepageShellTest::testAPageEndsWhereTheLegacyPageEnded`, with a subclass
  that draws after the parent; `PageShellTest::testEveryResponseTheShellWritesEndsThePage`). What `$serve` throws is the legacy
  exit: a `PageRedirect` is `$this->forward()`, `AccessDeniedHttpException` `deniedContent()`, `NotFoundHttpException` `noContent()` and `GoneHttpException`
  `goneContent()`, run with the shell as the current page, and a `PageNotModified` is the legacy 304 (written as any response is, then `exit`).
- A shell names the controller action that serves its page: `public const ACTION = [<controller class>, '<method>'];` (`PageShell::ACTION` is null: a shell with no action is a page with a name and no
  flags). `PageShell::actionPage()` reads the action of the SHELL (`static::SHELL`), never a constant a subclass declares, so a subclass carries the shell's flags and `ACTION` is no extension point;
  `contextFor()` takes `SitePage::of(<action>)?->withName(static::class)`. What decides each flag on the shell path: the ACTION decides `markdownPermalink` (the context's suffix flag from the router's `.md`,
  the `markdown` type, `Vary: Accept` on EVERY answer to a GET or a HEAD, sent once in `delegate()` before anything is answered: the 403, 404, 410, a forward and a 304 too; not on a POST or a DELETE), `accountPage` (`delegate()` refuses a signed API request
  with the legacy refusal, whatever route the shell or a subclass is registered on; the registrations under `/account/` are also refused by the router), `settingsPage` (the Markdown form is a title and one line, and
  JSONP is answered as HTML in the settings shell: `routes()->isSettingsPage()` of the `ControllerPage`, action OR registration, and `DefaultTemplate::shellForPage()` for an address outside `/account` and `/admin`),
  `defaultType` (the request's `_t` is set and the type selected in `delegate()`, after the router's `page/ready`, `page/head` and `page/get`, where a controller selects it before them) and `formTokenReplacedBy`
  (`PageHandler::serve()`: `PageShell::takesNoFormToken()` of the shell the router will serve, once, so a shell built for another purpose changes nothing); the REGISTRATION decides the walled garden
  (`publicOnPrivateSite` of the action never opens a shell: `Page::get()`'s `publicGatekeeper()` asks `isRoutePublic()` of the shell, which only `addPublicRoute()` or `addRoute(..., true)` makes public). A `MarkdownPermalink` shell (the router routes `<path>.md` to it) is
  served as the Markdown form. The `markdown` shell reads the suffix from the current page (`Page::markdownSuffixRequested()`, which a `ControllerPage` answers from its context, and the static router flag
  where there is no page), so the front matter's `link` of a page that is not a post leaves the `.md` off whoever serves it. `write()` prepares a `StreamedResponse` or a `BinaryFileResponse` against the request as
  the kernel's response listener and `Response::prepare()` do (the kernel's charset, `Content-Type`, `Content-Length`, a `Range` answered 206 with exactly its bytes, a refused range 416 with `Content-Range:
  bytes */<size>` and a `Content-Length` of 0), puts the headers through the same reconcile rule, ends the output buffers (`Http\Controller\File\FileStream::endOutputBuffers()`) and sends it with `sendContent()` (never held in memory:
  a 64 MiB file under `memory_limit=32M`), nothing of it for a HEAD (judged by the real method); any other response's content is echoed; then the request ends. (The controller's path leaves the file's
  own `Content-Length` on a 416, which no client can read: a difference the shell does not share.) `Idno\Pages\Homepage::ACTION` is `HomepageController::home` (`content()` has the same flags, and the feeds, the search and the tags are not
  shells), so a feed's `defaultType` never reaches the home page. `Tests/Kernel/ShellActionsTest` holds every shell of `Idno/Pages/` and `Tests/Fixtures/` to an action that exists, carries `shell: true` and names the shell, and every `shell: true` action to a shell that names it
  (or an action of the same flags but for `methods`); `Tests/Kernel/SitePageRoutesTest::testNoSitePageCarriesIsCsrfTokenValid` forbids `#[IsCsrfTokenValid]` on a site page.
- Constructing or serving a SUBCLASS of a shell (not the shell itself) logs one line for each shell in a process (the flag is keyed by the shell, so a subclass of one shell does not hide a subclass of another), through the site's logger at warning level: `Deprecated: <class>
  extends <shell>, which is a deprecated shell ...`, naming `docs/developers/plugins/upgrading.md`. No bundled plugin extends a shell: the StaticPages plugin's static home page is the `homepage/replace` event's
  (below), so a site with one logs nothing (`StaticPagesHomepageTest::testASiteWithAStaticHomePageLogsNoDeprecation`).
- Tests: `Tests/Kernel/PageShellTest` (in subprocesses on a private site: what the shell hands the service and what it writes, the four exits, the deprecation
  line once a process), `Tests/Characterisation/HomepageShellTest` (a hijacked subclass and one on its own route over HTTP, the headers, a malformed Host, the
  shell's page byte for byte the controller's), `Tests\Fixtures\ThirdPartyHomepage` (`IDNO_TEST_CLAIM_ROUTES=homepage-hijack|homepage-route`),
  `Tests/Characterisation/ShellFlagsTest` (`IDNO_TEST_FIXTURE_SHELL=1`: `FixtureShell`, its subclass `SubclassedFixtureShell` (`/_test/fixture-shell-sub/`), `FixtureAccountShell` and its subclass outside /account/, `FixturePublicShell` and `FixtureTokenlessShell` against the
  actions of `FixtureShellController` that serve the same pages: the Markdown form and `Vary` on every answer, the account, settings and walled garden rules, a streamed response, a file (whole, HEAD, a range, a refused range, 64 MiB under a 32M limit), the home page not being the feed, and a POST with no form token served as nobody).

**Feeds, search and tags.** The home page's stream under other addresses is `HomepageController` too, with no class of its own to keep: the three page classes that served the feeds, the search and the tags
are deleted (not shells: nothing ever extended them; `docs/developers/plugins/upgrading.md` has the table of every deleted class), and the legacy route table keeps a placeholder at each one's place. Each action is one call of
`HomePages` and its `#[SitePage(name: 'Idno\Pages\Homepage')]` gives the home page's body class and page events, so a feed or a tag page fires `page/ready`, `page/head` and `page/get` ONCE,
with `page_class` `Idno\Pages\Homepage` (one set of events and one set of `Link` headers for each request: `PageContractTest`). It is no shell (no shell is shadowed). The routes follow the convention (GET, HEAD, OPTIONS; `{lead}` and
`{slash}`; `Tests/Unit/Http/PageRouteConvention` exempts `idno_tag` from the trailing `{slash}` and from nothing else: the exemption requires no `{slash}` in the path, the path to end with its last parameter, and that parameter's requirement to take slashes; `PageRouteConventionTest` pins what it still fails on):
- `feed()`: `idno_feed_xml` (`/feed.xml`), `idno_feed` (`/feed`), `idno_rss_xml` (`/rss.xml`), `#[SitePage(defaultType: 'rss')]`: the stream drawn in the `rss` type unless the request names
  another (`?_t=json`; an `Accept` header does not choose, as before). It is not the root, so `homepage/replace` is not asked.
- `search()`: `idno_search` (`/search`): a 302 to `<url>?q=<urlencode(q)>` (`HomeStream::siteAddress()` is the configured `url`); a `q` that is not text (`q[]=x`) is an empty query (it was a
  500 page, `urlencode()` of an array).
- `tag()`: `idno_tag` (`/tag/<tag>`, requirement `[^\s]+` as the legacy pattern, `utf8: false`: a tag may be any bytes except white space, which a path cannot carry). The tag is read from the
  path AS SENT (`Request::getPathInfo()` is not decoded), one trailing slash is removed and the rest is `urldecode()`d ONCE, so `+` is a space and `%2B` a plus (`/tag/a%2Bb` is `#a+b`; it was
  `#a b`, decoded twice); the stream's query is `#<tag>` and wins over a `q` in the query string (it was the request's `q`), for every content type (`all`), and the page's own `q` (`PageContext::replaceInput()`, which wins over the request's field, where `setInput()` yields to it) is the tag, so a template that reads it shows the tag and never a stray `q`. A tag that is only slashes (`/tag//`) is the 404 page, a deliberate change: the legacy pattern `/tag/([^\s]+)\/?` matched it with the tag `/` and the page listed `#/`, and a tag `/` is not a tag.
`/tag/` and `/search/mentions.json` are not these routes. POST, PUT, PATCH and DELETE of these paths, and a request with a malformed `Host`, are the legacy router's: no page, its 404 page (a POST was
the invalid-token redirect home). A webmention to one of these addresses is `target_not_found` (it was `source_not_supported` or `target_not_supported`): the endpoint asks `WebmentionTargets` ("Webmention targets" (docs/agents/pages/webmention-and-websub.md) below) for the target's
page and there is none (`WebmentionToADeletedPageTest`). A plugin that `addRoute()`s the identical pattern, `hijackRoute()`s one that matches, or holds an exact key for one of these paths serves it, as it did when core's page was a class (mode
`feeds` of `IDNO_TEST_CLAIM_ROUTES`); one registered after core's with another pattern does not take the path, as before. A plugin that EXTENDS one of the deleted classes stops the site booting until it is disabled
(`docs/install/upgrade.md`, "What you and your members may notice").

**The small public endpoints.** `robots.txt`, the web app manifest, the service worker script, WebFinger, the mention search and the form token endpoint are controllers (`SiteFilesController`, `WebfingerController`,
`MentionSearchController`, `FormTokenController`), and the seven page classes that served those addresses (and `/bookmarklet.js`) are DELETED (the table is in `docs/developers/plugins/upgrading.md`)
(their `addRoute()`s stay, held by the placeholder `Idno\Legacy\ControllerRoute` where core registered them, WebFinger's in `Idno\Core\Webfinger::registerpages()`; `/bookmarklet.js` has none). WebFinger is the one page whose registration core makes AFTER the plugins: core's `addRoute()` of its pattern replaces in place the handler of a plugin's identical registration (and of a `hijackRoute()` of it made at plugin time), so a plugin does NOT take WebFinger that way, as before; only an exact key, a different pattern registered before core's, or a `hijackRoute()` made after core's registration takes it. Each is one call of a service in `Idno\Http\Controller\Discovery\` (`SiteFiles`, `Webfinger`, `MentionSearch`; the form token's logic is in its controller),
whose legacy-backed facts are interfaces (`SiteIcons`, `WebfingerDirectory`, `MentionCandidates`) implemented in `Idno\Legacy\` (`LegacySiteIcons`, `LegacyWebfingerDirectory`, `LegacyMentionCandidates`), so each service is
built and unit-tested without the legacy application (`Tests/Unit/Http/Controller/Discovery/`, `Tests/Kernel/LegacyWebfingerDirectoryTest`). Each `#[SitePage]` carries the deleted class's name (the page events' `page_class`) and is no shell (core registers the placeholder for each pattern as it
registered the class: `/robots\.txt`, `/chrome/manifest\.json`, `/service-worker(\.min)?\.js`, `/\.well\-known/webfinger/?`, `/search/mentions\.json`, `/service/security/csrftoken/?`); `publicOnPrivateSite` is
true for the manifest, the service worker and WebFinger, as `addRoute(..., true)` said, and false for `robots.txt`, the mention search and the token endpoint (a visitor of a private site is refused). Deliberate changes, each pinned:
`/bookmarklet.js` is gone (404: it answered an HTML fragment as `text/html`; the `entity/bookmarklet` template stays for the tools page); `/service-worker.js` AND `/service-worker.min.js` serve the committed `js/service-worker.min.js`
as `application/javascript` (the unminified address read `js/service-worker.js`, a gitignored build output, and was a 500 page wherever it was not built; a release without the shipped file is the 404 page: `SiteFiles::serviceWorker()`);
`/search/mentions.json` is `application/json` (was `text/json`; open to whoever may see the site, nothing but handle, name and avatar); the token endpoint reads no `url` (a missing one was a 500 page), answers the session's one stored
token (`FormToken::value()`) with `Cache-Control: no-store` through `setCaching()` (the session's `Expires` and `Pragma` stay as on every page, no `Last-Modified`), and still answers only an XHR request (the drawn 403 otherwise);
WebFinger answers a `resource` that is not text with the 404 page (was a 500 page), and `links` is always a list (`LegacyWebfingerDirectory`: the `webfinger` event's response when it is an array, else `[]`; it printed `true` when no listener returned a list); `robots.txt` is `text/plain; charset=UTF-8`; other methods and a malformed `Host` are the legacy router's 404 page; a webmention to any of these paths is
`target_not_found` (`WebmentionToADeletedPageTest`); an XHR GET gets the headers of the same request that is not XHR. A plugin that extends a deleted class stops the site booting until it is disabled (`docs/install/upgrade.md`,
`docs/developers/plugins/upgrading.md`). `Tests\Fixtures\LegacyPlainPage` (`/_test/legacy-plain`, `?throw=1` to fail) is the legacy page the lifecycle tests hold a controller's page to.

**Replacing the home page: the event `homepage/replace`.** (A sibling extension point, `homepage/types`, narrows which content types the stream lists: see "Which content types the home page lists" (docs/agents/pages/admin-pages.md).) A plugin that wants the site's root to be something other than the stream does not extend a shell or
`hijackRoute()` the root: it listens to the event `homepage/replace`, which `HomePages::home($page, root: true)` triggers FIRST, through `EventTrigger::trigger('homepage/replace',
['page' => $page, 'renderer' => $renderer], $keepResponse)` (an `Idno\Queue\EventTrigger` taken as a service closure, like the logger, so the service is built in a kernel with no
legacy application). `page` is the `Idno\Http\Page\PageContext` of the request and `renderer` the `Idno\Http\Page\PageRenderer`. The contract:
- A listener sets a `Symfony\Component\HttpFoundation\Response` as the event's response (`$event->setResponse($response)`) and that response IS the home page: the
  lifecycle (events, walled garden, headers, caching, `Last-Modified` from `PageContext::addHeader()`) is the controller's, as for any home page. Anything else a
  listener leaves or sets (the event's default `true`, `false`, `null`, a string, an array, an object that is no `Response`) is ignored and the stream is drawn.
- THE FIRST `Response` WINS. `HomePages` triggers the event with a rule for the response it keeps (`$keepResponse`: `EventTrigger::trigger()`'s third argument,
  `EventDispatcher::triggerEvent()`'s fourth, `Event::keepResponseWhen()`): once the event's response is a `Response`, a later listener's `setResponse()` changes
  nothing, so a later listener can neither replace it with its own page nor erase it by setting its default (`false`). A non-`Response` answer is replaced by a later
  one. An event triggered without the rule is as every event is: the last listener to set anything wins. A listener that sets `$event->forward()` makes `triggerEvent()`
  send `Location` and `exit` (every event does); a listener must not.
- A listener draws through the renderer it is given (`$renderer->page($page, ['title' => ..., 'body' => $renderer->template('name', [...]), 'description' => ...])`,
  `$renderer->redirect($page, $location)`, `denied()`, `notFound()`, `gone()`), never with `echo`, `exit`, `header()` or `drawPage()`: nothing is sent or ended by it,
  so the lifecycle's header rule and `kernel.terminate` still apply. It sets what the page is about on the context (`setOwner()`, `setPermalink()`,
  `addHeader('Last-Modified', ...)`) before it draws.
- ACCESS. Two rules, and a listener answers only the second. (1) The site's own rule runs BEFORE the event: the controller's lifecycle refuses a visitor of a private
  site (`walled_garden`) with the 403 page unless the home route is public (`addPublicRoute('Idno\Pages\Homepage')`: the question asked is about the home page's route, the
  page a plugin puts there is not asked about), so a replacement is never reached by a visitor the site refused. (2) The listener must respect the VIEWER's access to what
  it puts in place of the stream, because the replacement is served to everyone the first rule lets in: it checks `canRead()` (or the equivalent) for the viewer, and for
  a viewer who may not read it it returns nothing (no `Response`: the ordinary home page is served), not a refusal and not a redirect to `/` (which asks for the same page
  again: an infinite redirect for a visitor). So on a private site whose home route a plugin made public, a static page with public access is shown and one that is not
  public is not.
- Category addresses are English. A content type's slug (`ContentType::getCategoryTitleSlug()`: the `/content/<slug>/` address, the `idno-<slug>` class of its entries, the WebSub topic
  addresses, `getRegisteredCategorySlugs()` and HomepageTypes' form values) is built from its untranslated `$category_title` (else `$title`); only `getCategoryTitle()`, what is shown,
  is translated. Matching (`categoryTitleToClasses()`, which `categoryTitleToClass()` also uses) tries the English source and its aliases, then (for a reader whose language is not English) the reader's
  translated names, and only on a miss the translated name in each locale a catalogue ships (`Language::knownLocales()` with `inLocale()`), so an address someone followed or shared from a
  page in another language still finds its type. That last step reads every language's catalogues once for the process, into one map of every type's names (and aliases) in each language (nothing is kept
  by the value asked for: a request value is looked up as a non-empty string or finds nothing), and lets the catalogues go; a later miss is answered from the map. A home page choice saved from a page in
  another language is read through the same matching, so it applies to every reader and nothing is written when the page is drawn; the next save of the form stores the English slugs. There is no per-member copy of the choice.
  Pinned by `Tests/Characterisation/HomepageTypesPluginTest`.
- ROOT ONLY, decided by the caller. The one place that serves the site's root as the home page, `HomepageController::home()`, passes `root: true`; `content()`
  (`/content/<types>`), `feed()`, `search()` and `tag()` never ask, which is how the stream stays reachable. A subclass of the deprecated `Idno\Pages\Homepage` shell that a
  plugin registered for the root (`hijackRoute('/')`) is NOT replaced (the shell's handlers never offer the root): a plugin that took the root with its own page keeps it
  and a static home page does not override it. The decision does not depend on the path, so a site under a subdirectory and a request for `/index.php` are the
  root as the controller's route has matched them (`StaticPagesHomepageMatrixTest::testTheRootIsReplacedUnderASubdirectoryAndAtTheFrontController`).
  The event fires after the page's own events (`page/ready`, `page/head`, `page/get`) and before the stream is asked anything, and is counted by the site's statistics
  (`event.homepage/replace`) on each request for the root, whether or not a listener answers.
- A listener that throws fails the page as a page that throws does (the 500 page, the exception reported once); `home()` does not catch it, and a broken listener
  therefore cannot do worse to the home page than a broken page can. A listener that answers nonsense is ignored (above).
- Replaced: the StaticPages plugin's former home page class (a subclass of the shell that hijacked `` and `/`, and registered `/content/default/?` for the core page so the
  stream stayed reachable) is deleted. `IdnoPlugins\StaticPages\HomepageReplacement::respond(PageContext, PageRenderer): ?Response`, built by the plugin's
  `homepage/replace` listener (`Main::registerEventHooks()`, always registered: it asks for the setting at each request), answers: null when no home page is set; the
  page by id, else by slug; a page that is gone or is no `StaticPage` is unset (`Main::clearHomepage()`, which only an administrator's session can do) and null is
  returned, so the stream is served at once with no redirect; a page the viewer may not read (`Entity::canRead()`: its access, a draft that is not the viewer's, a group
  the viewer is not in) is null and nothing is unset; a page with a `forward_url` redirects a visitor (not an administrator) there; otherwise the page's owner,
  `setPermalink()` and `Last-Modified` are set on the context and the page is drawn in the shell with the title, the body `staticpages/page` and the short description.
  What differs from the subclass: the body class and the event data's `page_class` name `Idno\Pages\Homepage` (the page is the home page's, not a class of the plugin),
  the order of the lines of different names in the header block (the controller's order, as for every ported page), `OPTIONS /` and a forward carry `Content-Type` where the
  legacy lines read `Content-type` (header names are case-insensitive), and a home page the viewer may not read is the stream, where the subclass redirected to `/` (an infinite
  redirect for a visitor). Pinned by `Tests/Kernel/StaticPagesHomepageReplacementTest` (the answers, and that the plugin listens), `Tests/Unit/Http/Controller/HomePagesTest` (the event's
  data, the rule for the response it keeps, the root flag, a throwing listener), `Tests/Core/EventKeepResponseTest`, `Tests/Characterisation/StaticPagesHomepageTest` and
  `Tests/Characterisation/StaticPagesHomepageMatrixTest` (over HTTP: each kind of chosen page (public, members only, owner only, group, draft, deleted, missing, with a
  forward address) for a visitor, a member, the page's owner and an administrator, on an open site, a walled garden and a walled garden with a public home route, in the
  default, json, rss and markdown types and HEAD and OPTIONS, no deprecation line; fixture listeners that throw, set a non-`Response`, and compete (`IDNO_TEST_HOMEPAGE_LISTENERS`
  in `Tests\Fixtures\TestEventHooks`); a subdirectory install, `/index.php`, a third-party page that took the root).
