# Plugins, ActivityPub and IndieWeb standards

Reference for Idno's coding agents and contributors. The core rules are in `AGENTS.md`; read this file before you change code in this area, and update it in the same change when behaviour changes. Cross-references name the file that holds the section.

## Content Plugins

| Plugin | Content type | ActivityPub type | Routes |
|---|---|---|---|
| **Status** | Short notes; a reply is a status update with `inreplyto` | `Note` | `/status/edit`, `/reply/edit` (the same form; a stored `Reply` edits there) |
| **Text** | Long-form articles | `Article` | `/entry/edit` |
| **Photo** | Photos with captions | `Note` + attachment | `/photo/edit` |
| **Media** | Audio/video uploads | `Note` + attachment | `/media/edit` |
| **Event** | Calendar events & RSVPs | `Event` | `/event/edit`, `/rsvp/edit` |
| **Checkin** | Location check-ins (the location may be protected for 24 hours: see "Where a post is" (docs/agents/security.md) under Security) | `Note` + location | `/checkin/edit` |
| **Like** | Bookmarks / likes | `Note` | `/like/edit` |
| **Video** | A video on another service, shown with its player | `Note` + link | `/video/edit`, `/video/delete/{id}`, `/admin/video/` |
| **StaticPages** | CMS-style static pages | N/A (not federated) | `/staticpages/edit`, `/pages/{slug}` |

Each content plugin has an `Entry.php` entity class that defines
`getActivityStreamsObjectType()` and content-specific behavior.

**Replies are status updates.** A new reply (from the status form, Micropub's `in-reply-to` or the share page's `reply`) is an `IdnoPlugins\Status\Status` with
`inreplyto`; everything that treats it as a reply reads that field, never the class (`isReply()`, `getMetadataForFeed()`'s `type: reply`, ActivityPub's `inReplyTo`, the
`u-in-reply-to` markup, the reply-target webmention, the JSON Feed's `external_url`). `IdnoPlugins\Status\Reply` (alias `status_reply`) stays for the replies an earlier
version stored: it is never made now, and is never migrated. The Status content type lists it (`ContentType::$listedClasses`, `getEntityClasses()`), so every listing built
from the content types (`getRegisteredClasses()`, the friendly paths through `categoryTitleToClasses()`, the profile's default stream, the home page's types, the
HomepageTypes choice, statistics, the export) names both classes, and a stored reply reports the Status content type (`getContentTypeObjectFromClass()` matches a listed
class), so its title, `idno-statusupdates` class and WebSub feeds are a status update's. The category alias `Replies` (`$categoryTitleAliases`) keeps `/content/replies`,
`/profile/<handle>/replies` and a stored `default_feed_content` of `replies` listing status updates. The storage layer is unchanged: a query for `Status` alone matches no
stored `Reply` (`EntityQueryContract`). Pinned by `Tests/Characterisation/RepliesAsStatusUpdatesTest`.

A content type's `$category_title` (else `$title`) is its address: its slug, the `idno-<slug>` class and its feed addresses are built from that English text and never follow the reader's language; the displayed name is the translation of the same text. Change it only when its address should change (docs/agents/pages/home-feeds-discovery.md, "Category addresses are English").

A plugin's classes under `Http/`, `Console/` and `Service/` are services of the container, and a plugin whose code does not load
or whose services cannot be wired is left out (named in the parameter `idno.broken_plugins`) while the site keeps building: see
"Plugin services" (docs/agents/kernel-and-services.md), which also gives the order plugins are found in (the checkout, then
`external_plugin_path`, then `directloadplugins`). Those classes are loaded whether or not the plugin is enabled, and only routes,
listeners, commands and webmention receivers ask whether it is on, so a plugin whose service decorates another (`#[AsDecorator]`) or
carries a tag other than a controller's, a listener's, a command's, a webmention receiver's or a Twig extension's (tags that do nothing by themselves are let through) is left out as broken, with a reason naming the decorated service or the tag
(`Idno\Kernel\Compiler\PluginContributionsPass`; the table of tags is in "Plugin services"). Two more rules, for the same reason: a plugin cannot replace a site service (an alias of its class to an id outside `IdnoPlugins\<Name>\` is undone and the plugin left out, `Idno\Kernel\Compiler\PluginAliasGuard`), and a webmention receiver cannot be registered under the name of a core page. A plugin's Twig functions exist while the
plugin is off, so they must do nothing by themselves (the Styles plugin's `stylesheet_version()` only reads the stored stylesheet).

A plugin's controllers in `Http/` are site pages, routed as `plugin_<name>_*` and served only while the plugin is enabled: while it is
disabled, or left out as broken, its addresses answer exactly as addresses nobody registered. A plugin route never comes before a core
route, and a site page under `/account/` or `/admin/` must carry its `accountPage` or `settingsPage` flag or it is not served; a
plugin route there whose controller is no site page is not served either, because the refusal of signed API requests is the site page
lifecycle's (`PluginRouteLoader::marked()`, `SitePage::closedAreaOf()`; each dropped route is logged at warning).
A route Symfony could not compile leaves the plugin out (see "Adding a route"). A controller that
serves an address the legacy route table also has reserves it with `routes()->reserveForController()` in `Main::registerPages()`. Whether a
plugin is on is one question, `Idno\Kernel\PluginGate::isEnabled()`; webmention targets ask it too, so a disabled plugin's page takes no
webmention of its own. The plugin's name is compared letter for letter: a plugin stored in other letters than its folder's name is not on.
A plugin left out as broken is out as a whole: `Idno\Core\Plugins::init()` does not build its `Main`, so it registers no pages, listeners
or reserved addresses, even while it is on the stored list. See "Adding a route" (docs/agents/routes-and-site-pages.md).

The examples to copy are the Like plugin's `Http/CallbackController` (`/like/callback/`, a member's JSON endpoint: the work is in `Service/PageTitles`, which takes the remote client
(`HttpClientInterface $remoteClient`) and `UrlValidator::httpUrl()` because the address is one a member typed; the page answers JSON through `defaultType: 'json'`, so a visitor's refusal is JSON too) and the HomepageTypes plugin's
`Http/AdminController` (`/admin/homepage/`, an administrator's settings page: `#[IsGranted('ROLE_ADMIN')]` on the class, `settingsPage: true`, settings through `SiteSettings`, messages through `SessionMessages`). Each plugin's `Main`
reserves the address with `routes()->reserveForController()` where it used to `addRoute()` the page class, and the page class is deleted. A method the route does not list (a POST to the Like callback) never reaches the
controller: it gets the site's 404 page. Their unit tests are in `Tests/Unit/Plugins/`.

The Webhooks plugin's `Http/AdminController` (`/admin/webhooks/`) is the same kind of page with a list in the form: `Service/WebhookList::fromForm()` keeps a row only when its address passes
`UrlValidator::httpUrl()` and has a scheme (`http` or `https`), titles it with the host when the row gave no title, and returns the refused rows' text so the page can say so; the addresses are secrets, so the form
is drawn with `templateOnACopy()`. The hooks themselves are still posted through the site's plain client (`Webservice::post()`) by the listener in `Main`, because an administrator may point a hook at an
address on the site's own network, which the remote client refuses (a hook that is no longer among the saved ones goes through `safeSend()`); see "Security" (docs/agents/security.md).

The Styles plugin has two controllers. `Http/AdminController` (`/admin/styles/`) is the editor and its save (typed text, or an uploaded `import` file that replaces it; `Service/Stylesheet::clean()` removes tags and surrounding space, the
text between tags stays). `Http/StylesheetController` (`/styles/site/`, `publicOnPrivateSite: true`, so a private site's sign-in page is styled) answers the stored CSS as `text/css; charset=UTF-8` with
`X-Content-Type-Options: nosniff` and `Content-Disposition: attachment; filename=style.site.css`, so a browser can neither read it as a page or a script nor navigate to it as one, and with an `ETag` (the first 16 hex digits of the
SHA-256 of the CSS) that a request's `If-None-Match` is answered with a 304. The page asks to be kept for five minutes through `PageContext::setCaching()`: `Cache-Control: public, max-age=300`, `Pragma: public` and an
`Expires` five minutes ahead (the last two replace the session's `no-cache` lines, which would otherwise be sent beside them). The head template links `styles/site/?v=<version>`, the same version worked out from the stored CSS each time the link is drawn (the Twig function `stylesheet_version()` of `Service/StylesheetTwigExtension`; nothing about it is stored), so a changed stylesheet is a new address and no page keeps showing the old one.

The StaticPages administration (`/admin/staticpages/` and its category, reorder and home page addresses) is `IdnoPlugins/StaticPages/Http/AdminController`, one action to an address, with `#[IsGranted('ROLE_ADMIN')]` on the class, so a visitor or
member is refused on every address, a GET of a form address included. Adding, renaming and deleting a category and choosing or clearing the home page post and redirect back to the page (a GET of them redirects and changes
nothing); the two reorder addresses (drag and drop) answer POST only, with a status and no body: 202 done, 400 for a category or position that is not there, 404 for a page that is not there, whether or not the request is a script. The rules are in
`Service/Categories` (a blank name or a name with a line break is refused, so is a rename to a name that is taken; renaming moves the category's pages, deleting keeps them under "No Category"), `Service/PageOrder` (the priorities a dragged page and its
neighbours are given), `Service/Homepage` and `Service/StoredPages`; `Main` keeps `getCategories()`, `getPagesByCategory()`, `setAsHomepage()`, `clearHomepage()` and `getCurrentHomepageId()` for the pages that are still legacy and for
`HomepageReplacement`, and builds the services over the `SiteSettings` service. The administration's styles are `css/staticpages.css`, which the admin and edit templates link with `static_url()` (plugin files are served from the plugin's own folder, as Checkin's scripts are); no template of the plugin sets a `style`
attribute.

IndiePub's pages are controllers (`IdnoPlugins/IndiePub/Http/`; `Main` reserves each address with `reserveForController()`); so is the Micropub endpoint. `MicropubController` serves `/micropub/endpoint/`: `query()` answers GET, HEAD and OPTIONS (`q=config` and `q=syndicate-to`, 401 without a credential), `post()` answers POST (exempt from the form token, `formTokenReplacedBy` naming its three credentials, accepted in order: a member's IndieAuth token, the first administrator's API key, a signed API request, all in `Service/Micropub::authenticate()`). `Service/MicropubRequest` reads what the client sent, form or JSON (the media type `application/json`, whatever its parameters), into the same properties, including the top-level `action` and `url` of a JSON document (`delete` deletes; any other JSON action is a 400) and the addresses of files as a list of at most ten across `photo`, `video` and `audio`; `Service/Micropub` creates, deletes (the `url` is the address `create` answered with, or any address of the post: `Idno\Identity\RecordResolver` names the record, `Entity::getByID()` loads it, then the owner and `canEdit()` checks run as before) and attaches media, and fetches photo, video and audio addresses through the injected remote client (`fetchMedia()`: `BoundedBody` up to `webservice_max_download`, a larger file refused) into `PageContext::attachUpload()`. A token is held to the scope stored with it: `Micropub::requireScope()` is asked by the controller before the `indiepub/post/start` event, any storing or any fetch, for every action the endpoint knows (`ACTION_SCOPES`, `MICROPUB_SCOPES`; a refusal is a 403 `insufficient_scope`; a token stored with no scope, a signed request and the administrator's key are not held to one; the rules are in "IndieAuth PKCE and scope" (docs/agents/security.md)). A refusal is a `MicropubError`, answered as JSON (`error`, `error_description`, and for a scope refusal the `scope` to ask for). The `indiepub/post/*` events are given the page object the lifecycle made for the request (`PageContext::legacyPage()`, set by `LegacyPageLifecycle::begin()`: the page a legacy listener reads with `getInput()` and `uploads()`), and the `PageContext` itself only when the page has not begun. Every file fetched from an address is removed after the response (`PageContext::afterResponse()`). `AccountController` serves `/account/indiepub/` (the member's list of authorised apps; `accountPage: true`, so a signed API request is refused as on every account page), and its two POST addresses, `add/` and `revoke/`, each answering a 302 back to the list. The tokens are credentials: the list is drawn with `templateOnACopy()` and they are no variable of the page (its JSON output holds none: `TemplateEscapingTest`). `add/` takes a `client_id` and a `redirect_uri` and, like an approval, refuses a pair that `Clients::refusal()` refuses (a message on the list, no token); `revoke/` takes the token as text and only a non-empty string is one: anything else, a token the member does not hold and another member's token revoke nothing and answer the same 302 with a message (the legacy page set a 400 that its redirect replaced, so the answer has always been the 302). `ApproveController` serves `/indieauth/approve/` (POST only, `publicOnPrivateSite`, `accountPage: true` so a signed API request cannot mint a code, `#[IsGranted('ROLE_USER')]`): `Clients` decides the `me` and the client addresses, `Codes::challengeError()` the PKCE parameters, `Codes::issue()` stores the code for `$user->getIndieAuthURL()`, and the answer is a 302 to the client's `redirect_uri` with `code`, `state` and `me` added through `http_build_query()`. That address is NOT passed through `RedirectTarget::sanitize()` (which keeps a redirect on this site, and an app is on another one): it was checked against the client's own address, and a refusal is a 400 or 403 text answer with no code and no redirect. `Service/Members` is the signed-in member as an entity (through Symfony Security's user) and `Service/Authorisations` the tokens kept on the member (issued and revoked through `Tokens`).

`Service/Grant` names the member by `userId`, the record id (a stored code or token that names the member only by public id finds no one; the upgrade converts them), and the app, the return address and the scope; it has no `me`. A code and a token store no address of the site: `me` in every answer (the code redemption, the token response and the description of a token, where it comes first) is the member's `getIndieAuthURL()` when the answer is given, so it is the member's profile address at the site's address now. A code or token stored by an earlier release holds a `me`; it is never read, and the code still redeems and the token still describes itself. `AuthController` is the authorization endpoint, `/indieauth/auth/`. `consent` (GET; `publicOnPrivateSite`, no `#[IsGranted]`: a visitor is sent to `session/login/?fwd=` with the page's own address) draws `indiepub/auth` for the signed-in member, after the same refusals as the legacy page, in its order: an empty `me` is a 403 before anyone is asked to sign in, a `me` that `Clients::isAddressOfMember()` refuses is a 403 that escapes both addresses it names, and `Clients::refusal()` or `Codes::challengeError()` is a 400; every answer carries `IndieAuth: authorization_endpoint`. `redeem` (POST) is for the app: `Codes::redeem()`, then `{"scope","me"}` or `{"error"}` (400) as `application/json`. `TokenController` is the token endpoint, `/indieauth/token/`: `verify` (GET, HEAD) describes the bearer token of the `Authorization` header form-encoded (the stored entry, with `me` replaced by the holder's own address), or answers 404 `Client mismatch.`; `issue` (POST) redeems a code and answers `{"access_token","scope","me"}`, or a 400 with the reason as text (a code granted with an empty scope buys no token). Both POSTs take no form token (`formTokenReplacedBy`: the code). The page names stay those of the deleted classes (`Pages\IndieAuth\Auth`, `Pages\IndieAuth\Token`).

`Service/Codes` issues and redeems codes. A code is `<member id>.<64 hex>`, kept in the member's `indieauth_codes`; the id names the one list that is read (a code without one, or naming a closed or missing account, is `unrecognized code.`). A code is spent before anything else about the request is checked, and single use holds under concurrency through a `RedeemedCode` record whose uuid is made from the code's SHA-256: the uuid column is unique on every database, so only one request can write it (`RecordStore::save()` returns false for the others, which are refused). Marks older than the code lifetime are removed at the member's next redemption. `Service/Tokens` issues, finds and revokes access tokens: the member's `indieauth_tokens` is the truth, and the `IssuedToken` records (the token's SHA-256 in `key_hash`, the member's record id in `user_id`, an entry that holds only the public id (`user_uuid`) names no one and is forgotten; `#[IndexedField('key_hash')]`, not unique: nothing depends on it) only say whose list to read. A token is believed when that member is open and their list holds it (`hash_equals()`); an entry is deleted when its member is gone or closed or the list does not hold the token (a member record that is there but cannot be read keeps its entry). Tokens stored before the index (no entry) are indexed by one pass over every open account, made by the first request whose token matches no entry. Its state is one `TokenIndexPass` record with a fixed uuid (`Tokens::PASS_UUID`), so one request makes the pass and the others answer "not found" meanwhile; the record holds how many members were read and where the pass got to (`after`: the `created` and `_id` of the last member read; members come newest first, so a member removed meanwhile moves nobody up and nobody is skipped), updated after each page of 50, and when it last showed a sign of life: a pass silent for two minutes (its request died) is taken over by the next miss from where it stopped (a record from before `after` starts again from the newest, which indexes nothing twice) (`RecordStore::claim()` decides which request). Once the record says `done`, an unknown token costs one indexed lookup; a failure to save that is logged at warning. The record belongs to no member and serialises to nothing. `Main::authenticate()` (the Micropub endpoint's) asks `Tokens::ownerOf()` and then `Tokens::administratorForApiKey()`. Both services are public in the container, so legacy code and tests fetch them. Both records are saved through `RecordStore` (no entity events), owned by the member with the member's uuid as access, so they go with the account, and serialise to nothing.

Pinned by `IdnoPlugins/IndiePub/Tests/IndieAuthCodeAndTokenTest`, `IndieAuthTokenIndexTest`, `Tests/Unit/Plugins/IndiePub/ClientsTest`, `Tests/Characterisation/IndieAuthApprovalTest`, `IndieAuthTest`, the matrix and `PluginWritesAnswersTest`.

A static page's own pages are `IdnoPlugins/StaticPages/Http/PageController` (the names of the old classes `Pages\Edit`, `Pages\Delete` and `Pages\View` stay as the page names that body classes and `page/get` events
see; `Main` reserves each address with `reserveForController()`): `create` and `edit` (`/staticpage/edit/`, `/staticpage/edit/{id}/` and the `staticpages` spellings; GET draws the form, POST saves; `#[IsGranted('ROLE_ADMIN')]` on the action), `delete`
(`/staticpage[s]/delete/{id}/`, POST only; `PostDeletion` decides who may, so the page's own `canEdit()` (administrators) is asked before `delete()`; the redirect after is the `Referer` through `RedirectTarget::sanitize()` unless it is
the page itself), `view` (`/pages/{slug}`, GET and HEAD, `markdownPermalink: true`, so `.md`, `?format=markdown` and `Accept: text/markdown` give the page as Markdown) and `save` (POST to the same address). A page that is not
there, is not a static page or that the viewer may not read is the site's 410 page when it is viewed; a save to one is answered as core answers a post that is not there or may not be read (the person is sent home, and a signed request is given the forward as JSON), so the answer does not tell which pages exist. A page with a forward address sends its
visitors there only when the address is an `http` or `https` one (`UrlValidator::httpUrl()`); the administrator sees the page. Every save goes through `StaticPage::saveDataFromInput()`; a save that is refused (a category the list
does not have) draws the form again at 400 with what was typed, because `saveDataFromInput()` keeps the typed fields in the page before it looks at the category. A POST to the address of a page that is not there is the 404 page (it once made
a new page). `StaticPageWebmentions` (tagged `IdnoPlugins\StaticPages\Pages\View`, the route `plugin_staticpages_view`) takes the webmentions of a page address: a static page the visitor may read takes one, which is added to the page unless it comes
from the page itself; any other address takes none.

What a plugin's `Main` does while it registers (`init()`, `registerPages()`, `registerEventHooks()`, `registerTranslations()`,
`registerContentTypes()`): it registers, and reads settings. It runs on every request, on the command line and in the queue worker, so it
sends no header and reads neither the request, the session nor the current user. Work that needs them goes in a closure or a listener,
which runs when its event fires. IndiePub sends its discovery `Link` headers from a `page/ready` listener (not `page/head`, which
a refused page never reaches), so every page the site draws carries them, error pages and HEAD requests included, and a
visitor of a private site gets them as before; core's `Webmention` sends its own from a `page/head` listener.
`Tests/Kernel/PluginRegistrationRulesTest` scans the bundled plugins' `Main.php` for this, and `Tests/Kernel/PluginControllerRulesTest` scans the `Http/`, `Service/` and `Console/` code of the plugins the repository ships, and the `Console/` code of its console plugins, for `header()`, `error_log()`, `exit` and `die`, the superglobals (`$_SERVER`, `$_GET`, `$_POST`, `$_SESSION`, `$_REQUEST`, `$_COOKIE`, `$_FILES`, `$_ENV`) and `$GLOBALS`, `php://input` and `Idno::site()` and `Idno::container()`: a controller or service hands back a `Response` and leaves the rest to the page lifecycle. The Webhooks plugin calls only the hooks the
administrator saved in the site's `webhook_syndication` setting; a `webhook_syndication` attribute on a member is not read.

A plugin listens to events in two ways, both on the kernel's one dispatcher under the legacy event names (`saved`, `updated`, ...):
`Main::registerEventHooks()` with `Idno::site()->events()->addListener()`, added only for a plugin that is loaded, and
`#[AsEventListener(event: 'saved', priority: N)]` (or a subscriber) on a service of its own, which receives the `Idno\Core\Event` and
is called only while the plugin is on (`Idno\Kernel\PluginListener`; a plugin that is disabled, broken, or not yet runnable because the
site is being installed or upgraded hears nothing). Both run by priority, higher first; at one priority container listeners run before
the ones `addListener()` added. Such a listener hears the events of the site's start too, from `plugins/loaded` on (`user/auth/request`,
`upgrade`). A listener of a kernel event (`kernel.request`, ...) is wrapped the same way, and in debug mode the profiler's event tracer
shows it as `PluginListener::__invoke`. A queued event is replayed by the worker under its name and reaches both kinds. A listener whose
method does not exist leaves the plugin out as broken. See "One event path" and "A plugin's listeners" (docs/agents/kernel-and-services.md).

A plugin's console commands are `#[AsCommand]` classes in its `Console/` folder (extending `Command`, or invokable), services of the
container like the rest. They are listed by `php bin/console list` and run only while the plugin is enabled: a plugin that is
disabled, broken, or not runnable yet (the schema gate is closed) has none, and its command names answer as unknown commands. A
command cannot take the name of a command the application already has, and of two plugins that offer one name the first enabled one has it, and a class marked as a command that
cannot be one (or a name that is not valid) leaves the plugin out as broken. Old-style `ConsoleMain.php` and `Console/*.php` classes that
extend `Idno\Common\ConsolePlugin` still load, only for an enabled plugin, and are deprecated. The bundled console plugins
(`ConsolePlugins/`) are always-on commands of the same kind. See "A plugin's commands" (docs/agents/kernel-and-services.md) and
`docs/agents/console.md`.

## Feature Plugins

| Plugin | Purpose |
|---|---|
| **ActivityPub** | Fediverse federation (see below) |
| **IndiePub** | IndieAuth + Micropub server |
| **Webhooks** | Outgoing webhooks on content events |
| **Styles** | Custom CSS admin interface |

The Bridgy plugin was removed: it only knew Twitter and Facebook, which Bridgy no longer supports, and its callback pages changed a member's settings on a plain GET. A site whose stored plugin list still names it loads without it (`Tests/Kernel/DirectLoadPluginsTest`), and the `bridgy` attribute of a member stays in the database unread. Webmentions that Bridgy's server sends are ordinary webmentions; `Entity::addWebmentions()` still gives a like, share or RSVP from `brid-gy.appspot.com` an address that carries where it came from, which keeps those apart (`WebmentionAnnotationKeysTest`).

## ActivityPub Plugin

`IdnoPlugins/ActivityPub/` — Full W3C ActivityPub server implementation.

### Key files

| File | Purpose |
|---|---|
| `Main.php` | Route registration, event hooks for save/update/delete → federation |
| `ActivityBuilder.php` | Builds outgoing activities (Create, Update, Delete, Accept) and objects (Note, Article, Event) |
| `ActivityHandler.php` | Processes incoming inbox activities (Follow, Undo, Delete, QuoteRequest) |
| `Delivery.php` | Signs and POSTs activities to remote inboxes; fan-out to followers via queue |
| `HTTPSignature.php` | HTTP Signature signing (draft-cavage) and verification |
| `RemoteActor.php` | Fetches and parses remote actor profiles, keys |
| `PageDocument.php` | What a page answers when asked for as ActivityPub: a post's object, a member's actor, or an error (the `activitypub` shell prints it) |
| `Http/ActorController.php` | The actor (Person object) and its outbox (paginated OrderedCollection of Create activities), followers and following collections |
| `Http/DiscoveryController.php` | NodeInfo (the discovery document and NodeInfo 2.0) and the QuoteAuthorization stamp endpoint (FEP-044f) |
| `Http/AdminController.php` | The administrator's page about federation (`/admin/activitypub/`) |
| `Service/Federation.php` | Whether the site federates, and the answers of an address that does not (or is asked with a method it does not take) |
| `Http/InboxController.php` | The two inboxes, a member's and the shared one: the empty collection (GET) and deliveries (POST, exempt from the form token) |
| `Entities/ActivityPubFollower.php` | Follower record entity: stored with the member's record id as `user_id` (`#[IndexedField('user_id')]`); the upgrade converts the public id a 1.x follower held in `user_uuid`, and every finder (`getByActorAndUser()`, `getFollowersForUser()`, `getFollowerCount()`, `getUniqueInboxesForUser()`, `removeForUser()`, which take the `User` or an id) matches `user_id` only |

### Routes

```
/actor/{handle}               Person profile
/YYYY/slug, /view/{id}        A post (Note, Article, ...) when asked with an ActivityPub Accept
/actor/{handle}/inbox         Per-user inbox
/actor/{handle}/outbox        Outbox (paginated OrderedCollection)
/actor/{handle}/followers     Followers collection
/actor/{handle}/following     Following collection
/inbox                        Shared inbox
/activitypub/quote-stamp/<a>/<b>/<hmac>  Quote authorization stamp (FEP-044f); /activitypub/quote-stamp?target=&object=&sig= is the earlier address
/.well-known/nodeinfo          NodeInfo discovery
/nodeinfo/2.0                 NodeInfo document
/admin/activitypub            Admin panel
```

### Federation flow

1. **Outgoing**: When an entity is saved/updated/deleted, `Main.php` hooks build
   the activity via `ActivityBuilder` and call `Delivery::deliverToFollowers()`
   which enqueues signed POSTs to each follower's inbox. A save that only adds, updates or removes an ANNOTATION of a post (a member's like or reply, a webmention, the delete
   of an annotation) is `Entity::saveAnnotations()`, made ONCE: `addAnnotation()` saves it, and the page that called it (`AnnotationPages::post()`: a member's like, reply and unlike, the unlike also by a member who may not edit the post, which was silently not saved; the Micropub annotation action) saves nothing more; the deletes (`LegacyAnnotations`) and `addWebmentions()` are the same. The `updated` event carries `annotations_only`, and the listener sends NO `Update`, by any path (the activity does not carry annotations); the sync to a PDS (`Atmosphere`) ignores it too. The one other caller of `addAnnotation()`, the importer (`LegacyPostWriter::addComments()`), saves the whole post with its comments, which is a real save, and an import federates nothing (`importInProgress()`). `dev` sent an `Update` to every follower for each like, reply and webmention; here an anonymous sender can no longer
   make the site deliver to every follower per POST. An edit of the post itself is a plain `save()` and is federated as before.
   The times an activity carries are the post's own, so the same times are built every time (an `Update`'s `id` still ends in the build time,
   `#update-<time()>`; a `Create`'s is `#create`):
   a `Create`'s `published` is its object's `published` (the post's creation time, equal by
   construction, also in the outbox); an `Update`'s `published` is the object's `updated` (the
   time the post was last saved, which `Entity::save()` sets from the same clock reading as
   `created` on a first save, so a new post has no `updated`) and, for a post never edited, the
   time it was published; a `Delete` and the `Accept` of a quote request are events of the
   moment they are built and carry that time; the follow `Accept` carries none. The object has
   `updated` only when it is later than `created`. A test never compares two separately
   generated times (`ActivityTimesTest`, `QueuedDeliveryTest`).
   A check-in whose location is protected carries NO `location` in any object other servers get (the post's address, the outbox, a delivery): `buildObject()`
   builds the object from `Entity::publicLocation()`, what a visitor who is not signed in may be told, which is what any other server is, and sends a
   `location` only when that position is precise; the name of a `Note` of type Article or image is `getPublicTitle()` (see "Where a post is" (docs/agents/security.md) under Security;
   `IdnoPlugins/ActivityPub/Tests/CheckinLocationTest`).
   ActivityPub ids (an object's `id`, the `Create`, `Update` and `Delete` ids built from it, a quote's `interactionTarget` and the post id in a quote stamp's address) read `Entity::publicId()`, the id stored with the post when it was made, and never the address the site is served at now. `Entity::getUUID()` returns the same value; code that publishes uses `publicId()`.
2. **A post fetched by another server**: a GET of a post's address (its permalink, `/YYYY/slug`, and `/view/<id>`, which is the post's stored public id and so the `id` other servers
   know it by) with an ActivityPub `Accept` is answered with the post: `ActivityBuilder::buildDocument()`, which is `buildObject()` (the object a `Create`, an `Update` and
   the outbox carry: one builder) under the context deliveries carry (`CONTEXT_WITH_QUOTES`), `Content-Type: application/activity+json`, `Access-Control-Allow-Origin: *`
   and `Vary: Accept`. The `activitypub` template type's shell is the plugin's (`IdnoPlugins/ActivityPub/templates/activitypub/shell.tpl.php`; core has none: a site without
   the plugin draws no ActivityPub form) and prints what `PageDocument::forPage($currentPage)` decides, from the PAGE (the entity it is the permalink of, and the status it
   answers with), never from template variables, which stay set between draws (drawing a member's default picture sets `user`, which once made every post answer with its
   owner). The page service has decided who may read the post before the shell is drawn, as for HTML, so a post the viewer may not read, a deleted post and a slug nobody has
   are the 410 (all three: a slug nobody has is a post that is not there) the page answers (`{"error": ...}`, `application/json`, by `ShellHeaders::for('activitypub', $status)`), and a visitor of a private site is
   refused before the page is served, as HTML. A post that is not given to other servers (`ActivityBuilder::isFederated()`: public, published or with no status, of a
   content type, by a member) is a 406 `{"error": ...}` even for a viewer who may read it (a draft read by its owner, a post for the members), and so is any page that is no
   post or member (the home page, a static page). The shell sets the status with `http_response_code()` (a template sends no header) and `LegacyPageDrawer::drawPage()`
   asks for the type's headers again at the status the draw ended with, so a 406 is `application/json` with no CORS header, as a 403 is. A member's profile is
   `ActivityBuilder::buildActor()`, which the actor's own address (`Http/ActorController`) prints too. The HTML page's
   `<link rel="alternate" type="application/activity+json">` (`templates/default/shell/activitypub.html.twig`, from the Twig function `page_entity()`: the entity the page is the
   permalink of) names the post's id for a public published post, the actor for a profile, and nothing for any other page. `Vary: Accept` is on every answer whose type is chosen from the request's
   `Accept` (`DefaultTemplate::autodetectTemplateType()` calls the page's `sendVaryAccept()`: a legacy page's `header()`, once, and a site page's context header, once). Pinned by
   `IdnoPlugins/ActivityPub/Tests/PostDocumentTest` (every content type, both Accept spellings, the view address, a browser, HEAD, each state of a post, a third-party subclass
   of the permalink page, the alternate link) and the permalink recordings (the `*-accept-activitypub` cases).
   A PRIVATE SITE DOES NOT FEDERATE (`Main::federates()` is the one rule, `isPublicSite()`; `Service\Federation::federates()` delegates to it, so the controllers, the inboxes and delivery share one decision; asked on every request and every delivery, so making the site private or public again needs
   nothing saved): the actor, outbox, followers, following, quote stamp and both NodeInfo addresses are controllers (`Http/ActorController`, `Http/DiscoveryController`) whose every action asks
   `Federation::refusal()` before it reads anything, and on a private site that is a 404 `{"error": "Not found"}` (`application/json`, empty for HEAD, `nosniff`) to GET, HEAD, POST, PUT and DELETE, whoever asks (not 403 or 401, which servers ask again after, and
   not 410, which tells them to forget the member); each is `publicOnPrivateSite`, so the walled garden's 403 does not answer first, and declares those five methods, so a POST is not refused for lacking a form token before the action runs (`formTokenReplacedBy`: the
   addresses only read). On a site that federates, a method other than GET or HEAD is the site's 404 page. The two inboxes (`Http/InboxController`) ask the same, and take POST as well (`Federation::refusal($page, ['POST'])`); `ActivityHandler::handle()` also answers 404 before anything of the sender is asked; `Delivery::deliver()`, `deliverSigned()`,
   `deliverToFollowers()` and `announceActorDeleted()` send nothing (so a delivery queued while the site was public is refused when it runs; the account's follower records are
   still removed), `ActivityBuilder::isFederated()` is false (a signed-in member who asks a permalink for ActivityPub gets the 406) and `PageDocument` gives no actor;
   the followers stay stored and are sent new posts again when the site is made public; the ActivityPub admin page says why (`federation_off`).
   While the plugin is not enabled `registerPages()` does not run, so `/actor/<handle>` is core's profile page (it reserves the key with `reserveForController()`, which replaces core's handler only for a loaded plugin; `Tests/Kernel/PluginGateTest`).
   The actor answers `application/activity+json` with `Access-Control-Allow-Origin: *` and `Cache-Control: max-age=180, public`, the collections `application/activity+json` with the site's no-cache lines, an unknown handle the site's 404 page and a closed account's actor, outbox, followers and following a 410. The quote stamp has the CORS header and `max-age=3600, public` only when it serves a stamp.
   The NodeInfo document names the software `idno`, with its version, the members whose account is not being deleted and the published public posts.
   Pinned by `IdnoPlugins/ActivityPub/Tests/PrivateSiteTest`.
3. **Incoming**: both inboxes are `Http/InboxController`, a site page with two actions, each on both addresses (`/actor/{handle}/inbox` and `/inbox`,
   the shared one with an empty `handle`; `Main` reserves both legacy patterns with `reserveForController()`). `collection()` answers GET and HEAD with an empty
   `OrderedCollection` (`application/activity+json`), the site's 404 page for an unknown handle and 410 for a closed or banned account (the actor, outbox, collections and inbox alike). `receive()` takes POST
   (PUT and DELETE are the site's 404 page): `#[SitePage(publicOnPrivateSite: true, formTokenReplacedBy: ...)]`, listed in
   `Tests/Kernel/fixtures/form-token-exemptions.php`, so the delivery is made nobody's before the action runs and a signed-in browser's session is left
   alone. It hands the `Request` to `ActivityHandler::handle()` and answers its status and body as `application/json` (an exception is a 500
   `{"error": "Internal server error"}`, logged without the body). The member named in the address is not looked up for a POST: a Follow is checked against
   it only after the signature. `ActivityHandler::handle()` reads the body once (`Request::getContent()`; it is never logged, only its length), parses it (400 for
   anything that is not an activity; an `actor` or object id that is not text is refused like a missing one, never a 500), then verifies the signature: the key named by `keyId` is fetched with `RemoteActor::fetchKey()` (the remote
   client, which refuses private and loopback addresses), and `HTTPSignature::verify($pem, $request)` rebuilds the signed string from the request as it
   arrived: `(request-target)` is `strtolower(getRealMethod())` and `getRequestUri()` (the path with any subdirectory the site is in, and the query; never
   `getPathInfo()`), every other header from `$request->headers` (the `Host` header as received, never a forwarded host). `fetchKey()` fetches
   the `keyId` without its fragment. If that is the actor's own document (Mastodon and most others: `<actor>#main-key`), the key is read from it;
   otherwise (GoToSocial's `<actor>/main-key`, BookWyrm's `<actor>/#main-key`) the document names the key's owner, whose actor document is fetched at
   the owner's own address and must publish a key with exactly that `keyId`, and the key is read from there. The key's owner must then be exactly the
   activity's `actor` (an actor given as an object is named by its `id`), so an activity is taken only from the account that signed it: one relayed or
   forwarded by another server is refused. `RemoteActor::fetch()` takes an actor document only if its `id` is the address fetched or, after a
   redirect, the address that answered; addresses are compared without their fragment and otherwise as written (a trailing slash counts). The
   owner's document read while verifying is the one the handlers use: a Follow stores the verified actor's address, inbox, name and key from it, and
   a QuoteRequest's Accept goes to its inbox; the actor is not fetched again. Only then does it route by activity type: Follow (auto-accept), Undo,
   Delete, QuoteRequest. Handle, remote address, content type, key id and the activity's `type`, `actor` and `id` go into log lines through
   `LogText::clean()`. Pinned by `HTTPSignatureCoverageTest` (a subdirectory and a query included), `InboxSignatureTest`, `SignedInboxActivityTest`
   (both with the remote client mocked by `ServesTestActor`), `InboxRequestTest` (over HTTP: no form token needed, the session kept, a look-alike address
   not exempt) and the inbox cells of `PluginPagesMatrixTest`.
3a. **A post that is deleted**: followers are sent a `Delete` only for a post that was published (`Main::shouldFederateDeletion()`: no publish status counts as published). A draft, or any post whose status is set and is not `published`, was never delivered to anyone, so nothing is sent for it.
3b. **An account that is deleted**: when the account is closed (`account/closed`, see "Deleting an account is a job in two stages" (docs/agents/security.md)) the plugin sends the followers' servers ONE `Delete` whose object is the actor, signed in the request and queued as signed bodies (`activitypub/deliver-signed`, run as nobody, needing neither the account nor its
   key), then removes the account's `ActivityPubFollower` records; the account's posts are removed with no activity each (the `delete` listener does nothing while `Idno::announcementsSuppressed()`), and the actor, inbox, outbox, followers and following pages answer 410 for a closed account.
4. **Quote posts (FEP-044f)**: All outgoing notes include
   `interactionPolicy.canQuote.automaticApproval` set to `as:Public`. An incoming QuoteRequest is accepted only for a post of this site that other servers may have
   (`ActivityBuilder::isFederated()`: found through `RecordResolver` by its published id or any address of the post, so a draft, a post that is not public, a deleted post and a slug are refused) and a quoting post with an http(s)
   address (`ActivityHandler::acceptQuoteRequest()`, which sends nothing); the Accept (`buildQuoteAccept()`) holds only the request's own properties, each as an id,
   and its `result` is the stamp's address. A stamp is not stored: its address is `/activitypub/quote-stamp/<quoted post>/<quoting post>/<hmac>`, the two posts' ids as
   unpadded base64url (`buildQuoteStampUrl()`) and an HMAC of both made with `site_secret`, which `quoteStampSignature()` refuses to do without. The address has no
   query string and no percent-encoding because Mastodon normalises an address before it requests it (which decodes `%3A%2F%2F`) and drops the answer unless that address,
   the address it was given and the document's id are the same string: the earlier address (`?target=...&object=...&sig=...`,
   `buildLegacyQuoteStampUrl()`) was never accepted by it, and is still served, with that address as its id. `Pages/QuoteStamp.php` serves a stamp only while the quoted post is
   federated (404 otherwise, a changed signature included). Pinned by `IdnoPlugins/ActivityPub/Tests/QuoteStampTest`. A private site federates nothing, so `isFederated()` is false there
   and no stamp is served.
5. **Context**: Activities use the GoToSocial namespace (`gts:`) for interaction
   policies. The extended `CONTEXT_WITH_QUOTES` constant in `ActivityBuilder`
   defines all required JSON-LD terms.

### Patterns to follow

- Activities are plain PHP arrays, not ORM objects — `ActivityBuilder` returns arrays
- Use `Delivery::deliverToFollowers()` for fan-out (it enqueues through the site's queue; with the synchronous queue every delivery is made inside the request and it logs one warning for the activity, with the number of inboxes). Nothing about the queue is logged from `registerEventHooks()`, which runs on every request; don't write that the plugin "requires" the asynchronous queue, say what it costs to be without it
- A request the site makes for itself with nobody signed in (`RemoteActor::getSigningUser()`) is signed with the key of the newest member who is neither banned nor closed, looked for through every page of members: a server that checks the signer fetches that member's actor, which answers 410 for a closed or banned member (a banned member is also never the site's signer). Atmosphere's `/.well-known/site.standard.publication` names only a connected member who is neither banned nor closed (`canSpeakForSite()`). `IdnoPlugins/ActivityPub/Tests/SigningUserTest` and `IdnoPlugins/Atmosphere/Tests/PublicationOwnerTest` pin both
- Use `ActivityBuilder::wrapActivity()` to wrap objects in activity envelopes
- New inbox activity types: add a `case` to the switch in `ActivityHandler::handle()`
  and a corresponding `private static function handleXxx()` method
- The `ActivityBuilder::CONTEXT_WITH_QUOTES` constant is the canonical `@context`
  for all outgoing activities

## IndieWeb Standards

| Standard | Implementation |
|---|---|
| **Webmention** | `Idno\Core\Webmention` — sends and receives webmentions; endpoint at `/webmention/` (`WebmentionController`); every bundled content type sends through the queue with `Webmention::queueMentions()` (the event `webmention/sendall`) |
| **Micropub** | `IdnoPlugins\IndiePub` — full Micropub server at `/micropub/endpoint` |
| **IndieAuth** | `IdnoPlugins\IndiePub` — authorization at `/indieauth/auth`, token at `/indieauth/token`. The approval (`/indieauth/approve`) issues a code only for the signed-in member's own address (`getIndieAuthURL()`), which is also what the redirect, the code's redemption and the token check report: a posted `me` that is empty, the member's address or the site's address is accepted, any other is refused with a 403 and no code. `client_id` and `redirect_uri` must both be plain http or https addresses with the same scheme, host and port, or the request is a 400; the rules are `IdnoPlugins\IndiePub\Service\Clients` (`refusal()`, `isAddressOfMember()`), which the sign-in page, the approval and the account page's "add" form apply. Codes and tokens: `Service\Codes` and `Service\Tokens` (see above) |
| **Webfinger** | `Idno\Http\Controller\WebfingerController` and `Discovery\Webfinger` — `/.well-known/webfinger`; the links are the `webfinger` event's (`LegacyWebfingerDirectory`); `Idno\Core\Webfinger` only registers the legacy route's placeholder |
| **Microformats2** | Templates emit `h-entry`, `h-card`, `h-event` markup; `mf2/mf2` parser included |
| **WebSub** | `Idno\Core\WebSub` — tells the site's hub about new posts, subscribes to the hubs of followed members; callback at `/pubsub/callback/{subscriber}/{subscription}` (`WebSubController`) |
| **Markdown** | A post's permalink and the listing, profile, login and error pages are also served as Markdown with YAML front matter by `?_t=markdown` (or `md`); a settings page (`/account`, `/admin`, however its address is written: decided from how its route was registered) answers a title and one line, and the pages of the installation stay HTML; a post's permalink also by `<permalink>.md`, `?format=markdown` or `Accept: text/markdown` (see "Markdown output" (docs/agents/templates.md)) |
| **POSSE** | `Idno\Core\Syndication` — syndicate to external services |

### WebSub (formerly PubSubHubbub), and the names it had

The protocol is WebSub (the W3C's name), and nothing is named after what it was called before: `Idno\Core\WebSub`, the page name
`Idno\Pages\WebSub\Callback`, the event `websub/ping` (`WebSub::PING_EVENT`: queued when a public post is published, to ping the site's hub),
the event `websub/received`, the tests, the recorded answers and the fixtures. What existing sites, hubs and plugins hold was kept, and must stay:

- **The callback address** is `/pubsub/callback/<subscriber id>/<subscription id>` (`WebSub::CALLBACK_PATH`, `WebSub::callbackUrl()`, the route of
  `WebSubController`, the legacy pattern core registers for the placeholder). Hubs hold it for every subscription already made; there is one address,
  not two. The body classes of its page (`page-pubsub...`) are made from it.
- **Stored names**: the `hub` setting, and `pubsub_pending`, `pubsub_self`, `pubsub_hub` and `pubsub_secrets` on members. No data is migrated.
- **The protocol's own names** are not ours to change: `rel="hub"`, `rel="self"`, `hub.mode`, `hub.topic`, `hub.challenge`, `hub.callback`,
  `hub.secret`, `X-Hub-Signature`.
- **The earlier class name** of the component is an alias (`class_alias()` at the foot of `Idno/Core/WebSub.php`), and a stub file at the earlier
  path only loads the class, so the autoloader finds the earlier name too. The page class of the callback was deleted when the page became a
  controller (see "The WebSub callback" (docs/agents/pages/webmention-and-websub.md)): there is no alias for it.
- **The earlier event name** is in `Idno\Kernel\RenamedEvents::NAMES` (earlier name => name now; `EventDispatcher::RENAMED` is the same list).
  The dispatcher adds a listener for an earlier name to the event under its name of today (and `removeListener()` finds it there), triggers that
  event when the earlier name is triggered (plugins do, and so does an event that was queued before the upgrade), and keeps a listener that is
  added under both names once; `PluginListenerPass` does the same for a container listener (`#[AsEventListener]`) of the earlier name. Rename an
  event by adding it there, never by triggering two events.
- `docs/developers/plugins/upgrading.md` ("Names that changed") and `docs/changelog.md` are the places that spell the earlier names, for the
  one who upgrades. The earlier names appear nowhere else, apart from the kept spellings above: not in code, templates, text, documentation or the
  names of tests (the stub, the alias, the dispatcher's list, the two upgrade documents and the compatibility test are the exceptions, and this section's
  heading is the one other place that tells the history). `Tests/Core/WebSubCompatibilityTest` checks
  that the earlier class name and event name still work, that a listener added under both runs once, and that the callback address is where core
  registers it.

## What remains

### Atmosphere (`IdnoPlugins/Atmosphere/`)

Saves what a member publishes to their own account on the AT Protocol network: articles as standard.site records, status updates, videos and audio as records of Idno's own kinds, and, if the member asks, as Bluesky posts. It was called StandardSiteSync: the stored fields that name the earlier plugin (`standardsitesync_uri`, `_session`, `_failure`, and the setting `standardsitesync_enabled`) keep their names, and `atmosphere_enabled` takes over from the setting (`Main::isEnabled()` reads it, falling back to the earlier one, until an administrator saves it).

- **Renamed plugin.** `Idno\Config\RenamedPlugins` (earlier name => name now; `current()` normalises a list) is applied to every list of plugin names that comes from the stored settings or the server's configuration: the enabled list, `alwaysplugins`, `antiplugins` and `prerequisiteplugins` in `Plugins::init()`, the boot lists in `LegacyExtensions` (fixed and barred), and the upgrade's `EnabledPlugins`. A site whose list says `StandardSiteSync` loads Atmosphere and lists it as on, and an `antiplugins` entry of the earlier name still bars it (`AtmosphereSiteTest`, `EnabledPluginsTest`). The earlier name is reserved: a third-party plugin folder of that name cannot be loaded. Rename another bundled plugin by adding it there.
- **Pages** (`Http/`, all `#[SitePage]`, services in `Service/`): `AccountController` (`/account/settings/atmosphere/`, the OAuth `callback/`, `disconnect/` and `backfill/`, all `accountPage: true`, closed to signed requests; a change needs a signed-in member and the form token), `AdminController` (`/admin/atmosphere/`, the site-wide switch; refused when the configuration fixes it) and `PublicController` (`/atmosphere/client-metadata.json` and `/.well-known/site.standard.publication`, both `publicOnPrivateSite: true`, so an AT Protocol server reaches them; a private site's publication answers 404). The callback is a GET that carries the authorisation server's `state`, checked against the pending authorisation held in the session (an `error` return is honoured, and the pending sign-in dropped, only with that state, and the words of the address are never shown) (`atmosphere_pending_auth`, `Service\PendingAuthorisation`) with `hash_equals()`; it needs no form token.
- **The client's identity is its metadata address**, so members whose grant was made under the earlier address connect again (`docs/install/upgrade.md`). Queued events of the earlier names (`standardsitesync/sync`, `delete`, `backfill`) have no listener now: the worker acknowledges an event nobody listens to, so they are dropped quietly.
- **A failed sync** is kept on the member as `standardsitesync_failure` (`kind` `expired` or `failed`, `detail` the HTTP status only, `at`): `Main::describeFailure()` makes it, `getSyncFailure()` reads it clamped, a success or a new connection clears it, and the settings page draws it as plain text (a server's words are never the detail, and no token, proof or secret is kept in it or logged).
- **Rules kept from the earlier plugin**: the injected remote client with its 1 MiB cap, `ATProtoClient::plain()`/`errorText()`, a session message escapes everything that is not fixed text (`Main::sessionMessage()`; `SessionMessagesTest` reads the controllers), a private site announces nothing (`announcementsSuppressed()`), an annotation-only save syncs nothing, and a post is named by its record id.
- **Record kinds.** An article is a standard.site document (`Service\Backfill`'s and `EntitySync`'s path, built in `Service/` and `Record/`). A status update, a video and audio are written to `co.idno.feed.{status,video,audio}` (`Record\FeedRecord`, `Service\FeedSync`; the lexicon JSON is in `lexicons/` and described there; `*.json` is ignored, so `.gitignore` re-includes `IdnoPlugins/Atmosphere/lexicons/*.json` and `Tests/fixtures/lexicons/*.json`), audio also as `live.voxport.podcast.{series,episode}` (`Service\EpisodeSync`, the member's series record on the user as `standardsitesync_series_*`), and, for a member who chose it (`standardsitesync_bluesky`, set from the Bluesky card on the account page), as an `app.bsky.feed.post` (`Record\PostRecord`, `Record\RichText` for facets in UTF-8 byte offsets, `Service\PostSync`; the post's `bluesky` posse link and `standardsitesync_post_*`). `Service\PostSource` reads an entity into the plain array the pure builders take; a video is a record only while `Plugins::get('Video')` is true, and nothing in Atmosphere loads a Video class that may not be there. Stored names are the earlier plugin's: `standardsitesync_{post,record,episode,series}_{uri,cid,hash,gone}` and `post_root`.
- **Replies and quotes** (`Service\BlueskyLookup`): the one place a Bluesky post, a handle or a picture is fetched, through the remote client, https only, bounded (512 KiB for an answer, 1 MB for a picture). Every uri, CID and DID in an answer is checked by shape, the answer must name the post asked for, and a picture is accepted by its first bytes (JPEG, PNG, WebP). A reply to a post of this site is a reply to its record; a reply to any other address is not posted to Bluesky.
- **When a record is written, replaced and removed** (`Service\EntitySync`, called by `Main`'s `saved`, `updated` and `delete` listeners through the queue as `atmosphere/sync`, `unsync`, `delete` and `backfill`). `actionFor()` is `sync` for a content post that is public and published on a public site, `unsync` for one that was written and no longer is (made private, a draft again, taken down or hidden, which includes a ban's `hideAllBy`), and nothing otherwise, so a private site writes nothing and an annotation-only save writes nothing. The handler re-reads the entity (with access ignored, so a hidden one is found) and writes or removes, and `RecordWriter::put()` does the swap: an edit is a `putRecord` against the CID this site wrote; when the PDS refuses the swap, `getRecord` tells a record changed elsewhere (replaced without the swap) from one deleted there (kept as `_gone`, not put back). A put that was not needed (the stored hash is the same) sends nothing. Removing deletes the record, its Bluesky post and its episode, clears the stored fields and the posse link, and a restore writes under the same key again. A failure is kept for the notice (`Service\Failures`) and never stops the member's save. **A job never writes back a copy it read before its slow calls.** `EntitySync::keep()` reads the post again, copies only the plugin's own fields (the record addresses and the Bluesky link `PostSync::copyLinks()` made) onto that copy and saves it with `save(true)`; if the post is no longer public and published (or was deleted), what was just written is deleted. `Main::keepSession()` does the same for the member: it writes the session, the failure and the series record onto the member as stored now, and only while that member is still connected to the same account (a disconnect, or a ban, made meanwhile is never undone); `Failures` uses it too. Each of `PostSync`, `FeedSync` and `EpisodeSync` takes a `$stillWanted` closure (`EntitySync::stillWanted()`: site public, post public and published as stored now, owner connected to that DID) and asks it before the first write after a slow step. **A kind whose plugin is off** (a video while Video is off): `PostSource::kind()` is null, so `sync()` writes nothing new for it (`isRecordClass()` stops it being written as a standard.site document), but `remove()` works from the stored `standardsitesync_*` fields and the class alone and never asks the plugin, so the records and the Bluesky post of a video that is deleted, made private, taken down or hidden by a ban are removed whether Video is on or off. A post that already has a Bluesky post keeps it up to date whatever the member's Bluesky choice is now.
- **`XrpcException`** is what `ATProtoClient` throws for a refused call: the HTTP status and an error name that is checked for shape (`[A-Za-z0-9_.-]{1,64}`), never the server's own text. `Main::describeFailure()` turns it into the notice (an expired connection on a token refresh, a 401 or an `invalid_grant`/`ExpiredToken`-like name).
- **Tests** (`IdnoPlugins/Atmosphere/Tests/` and `Tests/Unit/Plugins/Atmosphere/`): the client on a mock transport, the private-site guards, the publication's owner, the session messages, the renamed plugin, the failure notice and who may disconnect (`AtmosphereSiteTest`); the builders against the published lexicons (`LexiconValidator`, `Tests/fixtures/lexicons/`), facet offsets and the lookup's refusals in the unit tier; `EntitySyncTest` follows posts through the hooks with the PDS stubbed at the HTTP client (`ATProtoClient::useClient(new MockHttpClient(...))`).

### Video (`IdnoPlugins/Video/`)

A content type for a video that lives on another service: the post stores the address and what was made of it, and draws that service's player. Not on for a new site. It sets no Micropub type (`indieWebContentType` is empty) and federates as a `Note` with the link.

- **Record** (`Video`, `#[AsEntity('video')]`, the 1.9 class name still finds old records): `video_source` (`link`), `video_url` (as typed; printed only as a link, through `UrlValidator::httpUrl()`), `video_provider`, `video_id`, `video_key`, `video_start`, `video_portrait`, `video_host` (PeerTube and Loops), `video_did`, `video_cid` and `video_ratio` (Bluesky). The player is never taken from the record directly: `Video::getVideo()` rebuilds a `VideoUrl` through `VideoUrl::fromStored()`, which refuses anything whose provider, id, key or host is not of the right shape, and answers nothing when open services are off or the host is blocked.
- **`VideoUrl`** is a value class with no network: `parse()` recognises YouTube, Vimeo, Dailymotion and TikTok from an address; `candidate()` reads a PeerTube, Loops or Bluesky address as something to confirm (never as a video), holding the host to a domain name (no IP literal, no port or userinfo, no dotless name); `fromStored()` is the strict way back. Embed addresses are always `https`, on a host of `EMBED_HOSTS` or, for PeerTube and Loops, on the host the member's address named (confirmed by that host).
- **`Service\OpenVideo`** confirms a candidate by asking its host (PeerTube's API, a Loops host's NodeInfo, Bluesky's public API). It is built on the injected remote client, which refuses private and loopback addresses on every hop, so no request ever reaches the site's own network; it takes `https` only, bounds the time, the redirects and the size of an answer, decodes JSON to a bounded depth and accepts an answer only if it is about the video that was asked for. The one text it takes, a title, is stripped of tags and cut to 200 characters, and escaped again where printed.
- **Services** (`Service/`): `VideoSettings` (the two settings `video_open_services` and `video_blocked_hosts`; either can be fixed by the site's configuration), `PlayerAssets` (claims the style sheet and the script once per request), `VideoTwigExtension` (`video_claim_asset()`, `video_service_names()`).
- **Pages**: `/video/edit`, `/video/edit/{id}` and `/video/delete/{id}` are the generic content pages (`addContentEditRoute()`, `addContentDeleteRoute()`, with `ContentType::formVariables()`); `/admin/video/` (`Http/SettingsController`, administrators only) saves the settings and is linked from `admin/menu/items`.
- **Assets**: `css/video.css` and `js/video-player.min.js` load from the player template, on the page that draws a video and once; no inline script or style. The script plays a Bluesky stream in browsers that cannot (hls.js, built from `frontend/src/video/player.js` by `npm --prefix frontend run build:video`; the output is committed, as the look's bundle is) and sets a video's shape from `data-ratio`. A Bluesky video is a `<video>` with `preload="none"`, no frame.
- **Templates**: Twig under `templates/default/`; `classic` has `.tpl.php` copies of the entity, its form and the player (a feed or JSON draws them), `markdown` has the entity. The post carries `u-video` inside the shell's `h-entry`.
- **Tests**: `Tests/Unit/Plugins/Video/` (`VideoUrlTest`: every address form and refusal; `OpenVideoTest`: recorded answers, hostile titles, mismatched ids, oversized or malformed answers, a private address never asked) and `IdnoPlugins/Video/Tests/VideoPagesTest` (on a private site with the plugin enabled: a 1.9-shaped record is drawn, a tampered record is only a link, owner-only edit and delete with the form token, administrator-only settings).

### Moderation (`IdnoPlugins/Moderation/`)

Members report posts, comments and members; administrators work a queue. The core ban and takedown it needs are in core (`docs/agents/security.md`, "Bans and takedowns"): the plugin adds the pages and the rules around them, and calls `User::ban()` and `unban()`, `Entity::moderate()` and `unmoderate()`, `removeAnnotation()` and `restoreAnnotation()`, and triggers the `moderation/takedown` and `moderation/restore` events ActivityPub listens to.

- **Records** (`Entities/`: `ModerationCase`, `Report`, `LogEntry`, each with an `#[AsEntity]` alias, over the abstract `Record`). A record is saved with `access = 'MODERATION'` and the owner `MODERATION`: no member is matched by that word, so only administrators (for whom the repository skips the access filter) ever read one; `canRead()` and `canEdit()` are administrator-only, and `jsonSerialize()`, `getTitle()` and `getDescription()` are empty, so nothing about a record reaches a feed, a search or JSON. Every reference in them is a record id: `target_uuid`, `subject_uuid`, `resolved_by`, `notes[*].by`, `reporter_uuid`, `actor_uuid`; `target_local` is the comment's id (`Entity::annotationIdOf()`) and `kept_comment.local` the key the removed comment was stored under (`Entity::annotationKeyFor()`: its id, or the address an upgraded comment keeps, so a restore keeps it counted as made here); `target_key` is `sha1(type . "\n" . target_uuid . "\n" . target_local)` (`ModerationCase::keyFor()`, the formula `Upgrade\References\ModerationCases` uses, so a case the upgrade converted is found by a new report of the same thing); `reviewed_mailed` is keyed by `sha1(reporter record id)`; a kept comment keeps its `owner_id`. The upgrade converts these classes by name (`ReferenceFields::CASE`, `REPORT`, `LOG_ENTRY`); `Tests/UpgradedCaseTest` pins that the plugin acts on a case shaped as the upgrade leaves it.
- **Services** (`Service/`, public, constructor-injected): `Records` (every read and write of the records, with access ignored), `Targets` (what a report names, found as the viewer may see it, and the saved copy), `Reporting` (filing: the rate limit of ten an hour, five repeats, one case for one target), `Decisions` (dismiss, remove, ban, reopen, restore, delete, unban and note, each after the administrator and revision checks), `Takedowns`, `Bans`, `Handling` (an administrator never sees, counts, is mailed or handles a case about themself, as the member reported or the author of what was reported, even as the only administrator: it stays unhandled), `Notices` (the mails: put together at once, sent from the queue event `moderation/mail`), `CaseViews`, `Reasons`, `Settings` (`moderation_notify_admins`, `moderation_contact_email`) and `ModerationTwigExtension` (the More-menu entries and the count of waiting reports).
- **Pages** (`Http/`, all `#[SitePage]`): `/moderation/report` (a signed-in member who is not banned; never a signed API request; GET draws the form, POST files the report, with `response=json` it answers JSON), `/admin/moderation/` and `/admin/moderation/case/<id>` (the queue and a case), `/admin/moderation/case/<id>/action`, `/admin/moderation/member/<id>` (ban and unban) and `/admin/moderation/settings`: administrators only (`#[IsGranted('ROLE_ADMIN')]`, checked again in the controller before anything is read), form token on every POST by the page lifecycle. Each page is drawn on a copy of its template, so no report is a variable of the page.
- **Rules kept from 1.x**: reports hold at most 1000 characters, notes 2000, a saved copy 5000; reasons `child-safety`, `violence` and `self-harm` are urgent; an action names the case's revision and is refused if the case changed (a note does not change it; the same member reporting again does not); a removed comment is kept in the case (`kept_comment`) and restored under the key it had; the reporter is told once whether action was taken, never what or by whom; the reported member is told the reason category and the contact address, never who reported them.
- **Menus**: the plugin extends `content/menu/items`, `entity/annotations/menu/items`, `entity/User/menu/items`, `admin/menu/items`, `forms/components/usersearch/user/actions` and `shell/head` (its style sheet and script, which draw the report and confirmation dialogs; the pages work without them).
- **Tests** (`IdnoPlugins/Moderation/Tests/`, on a private site with the plugin enabled; the rig's plugin list does not have it): `ReportingTest`, `ActionsTest`, `AdminAccessTest`, `RecordPrivacyTest`, `MailTest`, `UpgradedCaseTest`. `TemplateDrawCasesTest::drawModerationCases()` draws every template.
- `Idno\Common\Page` classes keep working for third-party plugins until 3.0 (see "Legacy pages and routes" in `docs/agents/routes-and-site-pages.md`).

### Portfolios (`IdnoPlugins/Portfolios/`)

A member collects their own posts into named, ordered lists shown from their profile. It is on for a new site (`initial_plugins`) and is not a content type: no stream, no feed entry, nothing sent to ActivityPub or the AT Protocol.

- **Record** (`Portfolio`, `#[AsEntity('portfolio')]`): `owner` is the owner's record id, `title`, `description` (plain text, at most 2000 characters), `portfolio_slug` (made from the name, unique for the owner, kept when the name changes; a name with no letters is addressed by the record id), `publish_status` (`draft` or `published`) and `items`, the list of post record ids in order (at most `MAX_ITEMS`, 500, each once, only the owner's own posts); a member has at most `MAX_PORTFOLIOS`, 50 (a new one is refused with a message). `items` is deliberately not an `#[IndexedField]`: an indexed list field is not matched by a lookup (`docs/agents/storage.md`), so portfolios are looked up by owner and slug, and a deleted post is taken out of the portfolios of its owner (a portfolio holds only its owner's posts), never by searching every portfolio for the post. `canEdit()` is the owner alone, and decides who edits, reorders or adds to a portfolio (an administrator can read a draft, not change it); `canDelete()` is the owner or an administrator, so that an administrator can remove a portfolio whose public name or description breaks the site's rules (the posts in it are not touched; takedown and bans work on posts and members). `canRead()` is the owner and administrators for a draft and everyone for a published portfolio.
- **Services** (`Service/`, constructor-injected): `Portfolios` (a member's portfolios and how many there are, one by slug or id, the post an id names, and taking a deleted post out of its owner's portfolios), `Members` (the member of a profile address by handle, answering nothing for a banned member whose profile is hidden: `User::isHiddenByBan()`; and the signed-in member), `Removal` (a deleted post leaves the portfolios that hold it, on the `deleted` event) and `PortfoliosTwigExtension` (the addresses the menu item, the profile button and the navigation item need). Each controller checks `canEdit()` (`canDelete()` for the delete) itself before it changes anything.
- **What a viewer sees.** The page asks of each item, for that viewer, whether the post still exists, is published, is not taken down (`Entity::isModerated()`) and is readable (`canRead()`); the count shown on a portfolio's page is the number of those. A post a viewer may not read is not drawn and not counted. Working that out loads each post, so the list of a member's portfolios shows no count (one query a portfolio at most would still be a page's worth of loads on a public page), and the JSON of a list names no posts (`Portfolio::namePostsInJson()` is called by the page of one portfolio only). The up and down buttons step over a stored id that shows nothing (`moveItemPastVisible()`). A value in `items` that is no record id (a post an upgrade could not match) lists nothing.
- **Pages** (`Http/`, all `#[SitePage]`): `/profile/{handle}/portfolios` (the list) and `/profile/{handle}/portfolio/{key}` (one portfolio, an `h-feed` of `h-entry` posts; the key is the slug or the record id), both answering "not found" for a draft to anyone but its owner and administrators and for a banned member whose profile is hidden; `/portfolio/edit` and `/portfolio/edit/{id}` (the form, and its POST), `/portfolio/delete/{id}`, `/portfolio/items/{id}` (`add`, `remove`, `up`, `down`) and `/portfolio/pick` (the picker a post's menu opens: which of the member's portfolios hold the post, and a name to start a new one). Every POST needs a signed-in member and the form token, and refuses a member who is not the owner before changing anything. The two profile addresses are claimed with `reserveForController()` in `Main::registerPages()`.
- **Menus**: `content/menu/items` ("Add to portfolio", on the signed-in member's own posts), `entity/User/profile/actions` (a "Portfolios" button: always on one's own profile, on another's only when they have a published portfolio) and `shell/nav/items` (the member's own list). The plugin's style sheet and script come with `shell/head` only on the pages that use them (`portfolios_needs_assets()`: the profile and portfolio pages, and any page for a signed-in member, whose own posts have the menu item); the pages work without the script.
- **Upgrade**: `items` is converted from 1.9's post addresses to record ids (`ReferenceFields::PORTFOLIO`, a list of posts; "Schema gate" in `docs/agents/upgrade.md`).
- **Tests** (`IdnoPlugins/Portfolios/Tests/`, on a private site with the plugin enabled): `PortfolioPagesTest` (the pages, who may do what, the limits, and that a post that stops being visible leaves the page in HTML, JSON, JSONP and RSS) and `PortfolioTest` (the rules of the record, and an upgraded portfolio). `TemplateDrawCasesTest::drawPortfolioCases()` draws every template.
