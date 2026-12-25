# Security

Reference for Idno's coding agents and contributors. The core rules are in `AGENTS.md`; read this file before you change code in this area, and update it in the same change when behaviour changes. Cross-references name the file that holds the section.

### Security architecture

Symfony Security (`symfony/security-bundle`, `config/packages/security.php`) knows who is making each request; it
authenticates nobody and never touches the session. The legacy application authenticates (`Idno\Core\Session`, while the
kernel boots, before `kernel.request`) and the legacy session stays the source of truth: PHP's session is started by the legacy
boot, `$_SESSION['user_id']` (the member's record id; a session that holds only the old `user_uuid` key, or a `user_id` that names no member, a closed account or a record that is not a `User`, is a visitor, and the session never falls back to a lookup by public id) and `$_SESSION['secure']` (which keeps an anonymous session non-empty for the database session
handler) are written as before, `framework.session` is OFF (a legacy page, which the Legacy pages plugin serves, runs after `kernel.response`, in its streamed response's
callback, and often `exit`s: Symfony's session listener would close the session and swallow the cookie) and Symfony never writes it. Signing in and out, the form token and the session's cookie are the site's own (`SessionPages` over `Idno\Core\Session` and `NativeSession`, below), so the firewall stays STATELESS: it has no login
authenticator, no `Session` on the request and no remember-me, and only reports who the legacy session says is making the request.

- **Firewalls.** `upgrade` (`^/_upgrade/`, `security: false`: the legacy application is not booted there) and `main` (every
  other path): `stateless: true`, not lazy, ONE authenticator, `Idno\Security\CurrentUserAuthenticator`, an in-memory user
  provider that looks nothing up (the bundle requires one; the passport carries the user), `entry_point` and
  `access_denied_handler` both `Idno\Security\DeniedResponder`, no `access_control`. Nothing configured looks at a header, a cookie
  or a token; nothing is compiled from the configuration. The bundle brings the console commands `debug:firewall`,
  `debug:security:role-hierarchy` and `security:hash-password` (harmless: they describe or hash) and registers no session service,
  no session and no framework CSRF protection (the one CSRF token manager is Idno's own, below), no profiler hook and nothing that reads `kernel.secret` (remember me, login links are not enabled); no trim pass
  was needed, and `Tests/Kernel/SecurityTrimTest` pins all of it in the test and a freshly compiled prod container. The firewall
  runs for every request, legacy pages included (the fallback route is not access-controlled): it only fills the token storage.
  The `upgrade` firewall is for the routes the gate's listener lets through while the gate is closed; with the gate OPEN a request to
  `/_upgrade/step` runs with the legacy application booted (and answers `current`). The firewall decides when the request reaches the
  controller, so Twig's `is_granted()` and `app.user` (the bundle's) describe that moment and must not be used in the templates a
  legacy page draws (they run later, and after a login or logoff in the same request they would be stale): use `is_admin()`,
  `is_logged_in()` and `current_user()`, which read the legacy session.
- **`CurrentUserSource`** (`Idno\Security`, an interface) says who is making the request; `Idno\Legacy\LegacyCurrentUserSource` reads
  `Idno::site()->session()->currentUser()` and builds a **`SessionUser`** (`UserInterface`: the member's record id is the identifier, `ROLE_USER` for
  every member, `ROLE_ADMIN` only when `User::isAdmin()` is true, which is false for a stateless authentication; an optional
  fourth constructor argument and `isStateless()` carry the flag) from the entity the session already loaded: no database statement
  is added to a request. It answers null, and never builds the session, when this kernel did not boot the legacy application
  (`Kernel::legacyBooted()`: a `bootLegacy: false` kernel, or a closed schema gate), so a `bootLegacy: false` kernel handles a
  public controller with the firewall in place. With the gate closed `UpgradeGateListener` (priority 300) answers before the firewall.
- **Stateless authentication.** "API request" is a property of the REQUEST, held by the `Session` object (one process is one request
  on the web): `Session::isAPIRequest()` is true when a stateless credential (a signed API request, a bearer token, a plugin's
  hook) authenticated this request. `$_SESSION['is_api_request']` is never written or read. A stateless authentication holds its user
  IN MEMORY and writes nothing to the session. STRUCTURALLY, on an API request `currentUser()` (and so `isLoggedIn()`, `currentUserId()`
  and the `CurrentUserSource`) is the stateless user or NOBODY, never the browser session's user: the request skips the form token, so
  it must never be the cookie's user, whatever happens to the stateless user (`authenticateStatelessly()` of a member who cannot be
  logged on, such as one whose address is blocked, leaves the request anonymous and still stateless, and so does `logUserOff()`) and
  whatever cookie it carries. A `user/auth/request` answer that is not a `User` authenticates nobody and the session's user stays;
  the Micropub endpoint also answers 401 unless one of its three credentials was presented and a user is logged on. A plugin that logs a user on
  (or refreshes the session's user) and only then calls `setIsAPIRequest(true)` is put right: the user moves to the stateless slot and
  `$_SESSION['user_id']` and the session's password fingerprint are put back to what the browser had (recorded at the start and at the end of `tryAuthUser()`); the
  session id `logUserOn()` regenerated stays regenerated. A signed request that carries another member's browser cookie acts as the signed member for that request and leaves the
  browser's session intact (`SessionDataAcrossLoginTest`); `SessionUser::getRoles()` also withholds `ROLE_ADMIN` from a stateless member. `refreshSessionUser()` (the `saved` listener, token issue) refreshes the user in memory on a
  stateless request and never writes `$_SESSION['user_id']`; `logUserOff()` on one clears the memory and leaves the session and
  cookie alone; `logUserOn()` (browser login, registration, the worker) is as before for an ordinary request and, on a stateless
  one, holds the user in memory and does not regenerate the session id. `Session::authenticateStatelessly(User $user)` (public: holds
  the user, sets the flag, triggers `user/auth/success` with `is api` true) is how `IdnoPlugins\IndiePub\Service\Micropub::authenticate()`
  authenticates a bearer token, and how a plugin authenticates by a credential of its own; a `user/auth/request` listener may also
  simply return the `User` (a returned user nobody logged on is authenticated statelessly). `Session::setIsAPIRequest()` is
  deprecated: it sets the request flag (never the session) and logs one deprecation line a process. `tryAuthUser()` keeps the
  `user/auth/request` event and the `X-IDNO-*` / `X-KNOWN-*` signature check, which is now `Idno\Security\ApiSignatureVerifier`
  (pure: the base64 HMAC-SHA256 of the request address with the member's API key, `hash_equals()`, the header trimmed, an empty key
  never verifies); a request authenticated statelessly never also authenticates by the session. When a stateless request ends the
  session it STARTED (it carried no cookie, or one for a session that does not exist: `Session::init()` records it after
  `session_start()`) is destroyed (an API client leaves no session row behind each request); a session the request carried (a member's,
  or a visitor's with a message waiting) is left alone. `Idno\Security\StatelessAuthentication` (`ATTRIBUTE`, `isStateless()`,
  `mark()`) is set on the Symfony request by the authenticator, so a controller can ask. Bearer tokens stay LOCAL to the Micropub
  endpoint: no firewall, matcher or listener looks at `Authorization` or `access_token`. Pinned by
  `Tests/Characterisation/StatelessAuthenticationTest`, `TokenAgreementTest` and `Tests/Kernel/SessionStatelessTest`.
- **A request made nobody's for a page with no form token** (`Session::beginStatelessRequest()`, for `#[SitePage(formTokenReplacedBy: ...)]`; see "Adding a route" (docs/agents/routes-and-site-pages.md)): like a stateless request, but with NO user, and the
  browser's session is let go of at once: a session the request started is destroyed, one it carried is released with `session_abort()` (never written), `$_SESSION` and the in-memory user are emptied and the session's
  `Set-Cookie` line is removed; the stateless-request rules above (nothing written to the session, the browser's session intact for its next request) hold, and so does their consequence for output: a drawn page or error
  page shows none of the browser's waiting messages and no token of its session (`SessionTokenStorage` then keeps the token in the process). It is the switch the page's own credential check builds on:
  `authenticateStatelessly()` after it holds the authenticated user in memory.
- **The write permission.** `#[IsGranted(SitePermission::WRITE)]` (`Idno\Security\SitePermission::WRITE`, `IDNO_WRITE`) is what the legacy `createGatekeeper()` was: somebody is signed in AND the site lets them write. `Idno\Security\CanWriteVoter` (a `Voter`, autoconfigured, supports that attribute alone;
  the role voters abstain on it, so with Symfony's affirmative strategy a visitor is denied) grants it when the token's user is a `SessionUser` and `SiteWriters::canWrite($user->getUserIdentifier())` (the identifier is the member's record id: `SessionUser`, `AccessContext::currentUserId()`; `Session::currentUserUUID()` is a deprecated alias that returns the id) is true; `Idno\Legacy\LegacySiteWriters` answers with `Idno::site()->canWrite($id)`, which asks the event `canWrite/site` (a plugin can veto a member) and
  otherwise refuses a remote user and a member whose `read_only` is set. The adapter is taken as a service closure, so a visitor is refused without building the legacy application. A stateless (signed API) member is a `SessionUser` like any other and is granted when the site says so: the account pages refuse an API request before any permission is asked (`LegacyPageLifecycle::refusesApiRequest()`), so the voter does not repeat that rule.
  The refusal on a site page is the page's own 403 (`PageExceptionListener`). The lookup costs no database statement on an account page: the site's `canWrite()` reads the member through `Entity::getByID()`, whose entity cache the session filled when it loaded the user. Pinned by `Tests/Unit/Security/CanWriteVoterTest` and, over HTTP on `SitePageFixtureController::write()`, `Tests/Characterisation/WritePermissionTest`.
- **Denied requests.** On a site page every refusal is the page's own 403 (`PageExceptionListener`, before the firewall: "Site pages, routed pages and legacy pages" (docs/agents/routes-and-site-pages.md)).
  For every other controller, `Idno\Security\DeniedResponder` (access-denied handler and entry point): the legacy 403 page with status 403
  (`Idno\Legacy\LegacyForbiddenPage`, behind the `Idno\Security\ForbiddenPage` interface: `pages/403` in the page shell, drawn on a
  page that does nothing, as `Page::deniedContent()` does but returned, not echoed) for a caller that wants HTML, `{"error":"forbidden"}`
  for one that wants JSON (`?_t=json`/`jsonp`, or an `Accept` that names JSON and no HTML), for a visitor and a member alike (never a
  login redirect), and a plain-text 403 when the legacy application is not booted, the page fails to draw or the template type is
  neither a web page nor JSON (`?_t=rss`: no feed shell with the wrong content type; `?_t[]=x` is read from `query->all()` and is
  no type). The page is drawn with `DefaultTemplate::drawPageWithoutSideEffects()`: the session's messages are neither shown nor
  used up and no header (the cross-origin one) is sent. `Cache-Control: no-store` for every controller that is not a site page; on a site page the refusal's `no-store` is not the page's
  ask for caching (`DeniedResponder::ATTRIBUTE` marks the request) and the response goes out with the session's lines, as a legacy page's 403 did (see "The headers of a site page" (docs/agents/routes-and-site-pages.md)). Pinned by `Tests/Kernel/ControllerAuthorizationTest` (`/_test/admin-only`, `/_test/member-only`, `/_test/whoami`:
  `Tests/Fixtures/WhoAmIController`).
- **One owner of PHP's session** (`Idno\Security\NativeSession`, a public shared container service built with no argument, with the value object
  `SessionSettings`: whether the cookie is `Secure`). It is the only class of the application that calls PHP's `session_*` functions (all but
  `session_status()`, which `SessionTokenStorage` asks to know whether a session is active), sets a `session.` ini value, expires the session's cookie
  or takes its `Set-Cookie` line off the response. `Tests/Unit/Security/SessionOwnerTest` scans every PHP file of `Idno/`, `IdnoPlugins/`, `ConsolePlugins/`,
  `Themes/`, `templates/`, `index.php`, `bin/console`, `idno.php` and `known.php` by tokens and fails for any other that calls one of those functions, calls
  `ini_set()` or `ini_alter()` with a literal `session.` name, or imports one with `use function`. It does NOT see a function reached by name at run time
  (`call_user_func('session_start')`), an `ini_set()` whose name is built, `setcookie()` for the session's cookie, or any read of `$_COOKIE`
  (`NativeSession::start()` is the one place that reads the session's cookie, by convention only). Each method is one primitive, in the order and with the
  arguments the legacy session always made the call with: `configure()` (the ini values `Session::init()` sets, BEFORE the handler step, so a handler a
  plugin supplies sees them: `SessionStorageHandlerTest`), `start($name, $savePath, $collection)` (the save path when given, the garbage collection's odds
  when given, the name when given, the `nocache` limiter and `session_start()`; a session a handler started itself is left as it is; it notes whether the
  request carried the session's cookie, `carriedCookie()`, false again after `startNew()`; `storesFiles()` says whether the handler in use is PHP's files), `useHandler()`, `regenerate()`, `destroy()`, `abort()`, `close()`,
  `startNew()`, `expireCookie()` (nothing under `IDNO_UNIT_TEST`), `removeCookieLine()`, `isActive()` and `id()`. The RULES stay in `Idno\Core\Session`
  (who is signed in, stateless requests, the logout, the fingerprint), which fetches the owner once from the container and calls it for every step; its public
  methods are unchanged. Everything else that closed the session early (`AfterResponse`, `DefaultTemplate::drawPage()` and `renderPage()`,
  `LegacyStoredFiles::releaseSession()`, the legacy edit page) calls `Idno::site()->session()->finishEarly()`. `RepositoryDataConcierge::handleSession()`
  installs its handler through the same owner (`useHandler()`), which the factory gives it as a service closure. Pinned by `Tests/Kernel/NativeSessionTest`
  (the owner's cookie and ini behaviour on a `php -S` of its own, through `Tests/Kernel/native_session.php`: a header list exists only under a web SAPI) and
  `Tests/Characterisation/SessionStorageHandlerTest` (`Tests\Fixtures\SessionIniProbeStorage`, a `sessions_storage` class that records the ini values it sees).
- **The queue worker.** It handles many messages in one process and has no request: `LegacyUserContext::runAs()` and
  `ensureNobodyLoggedOn()` (and so `WorkerHygiene`) call `Session::resetStatelessAuthentication()` before and after each message, so
  neither a session user nor a stateless user (a listener may authenticate one) is left behind or shadows the next message's user.

## Security

- Entity access control via `canEdit()` / `canRead()` / access groups
- A post's access from a request is one of the signed-in member's own choices (`Entity::setAccessFromRequest()`, which every content form's `saveDataFromInput()` calls, so the forms, the API and Micropub share it): `PUBLIC`, `SITE`, the member's own record id (private to them), the record id of an access group the member may publish to (its owner, or a member of its `write` or `admin` list, stored as the group's own id), or the access the post already has, sent back unchanged. When no access is sent (the field is missing or empty), an existing post keeps the access it has and a new post is public, as it always was. Anything else (another member's group, an address, any other record's id, a value that is not text such as `access[]=x`, a made-up value) is stored as private: to the post's owner when the post exists (an administrator's edit never takes a post from its owner), to the member posting when it is new. A request value is never looked up as a public id. An administrator has no wider choice. Code that is not answering a request calls `setAccess()`, which stores what it is given: the importers pass the owner's own access or `PUBLIC` (the file names no group), and no request sets a post's `owner` or a group's member lists.
- The records that name a member or a group name them by record id: a post's `owner` and `access`, a group's `read`/`write`/`admin` lists. A request value is never converted from a public id (`Entity::setAccessFromRequest()` accepts an id and refuses a public address as "only me"); only code (`setOwner()`, `setAccess()`, `AccessGroup::addMember()`) converts one, with a deprecation line. `save()` stores a record that still holds a public id with ids (`storeReferencesAsIds()`), and keeps the owner it had: whoever saves, an administrator included, does not become the owner. The closed-accounts filter reads `closed_account_ids` only (`AccountRegistry::closedIds()`): closing or reopening an account, and `AccountRegistry::pruneDead()`, write the ids beside the public ids (`closed_accounts`, kept for the way back to 1.x and read for no decision), and the upgrade and the import write the ids before they rewrite any owner. The owner criteria are `['owner' => $id]`. No request sets `owner`, and no request adds a member to a group (only `User::addFollowing()` and `removeFollowing()` change a member's own Following group). The annotation and like forms post the post's `_id` as `object`; `LegacyAnnotations::byId()` refuses a User, a group and any class that is not a content type, and `canRead()` still decides.
- A refusal ends the handler. A POST, PUT or DELETE a script sends (`X-Requested-With: XMLHttpRequest`) cannot be redirected, and a handler that refused with `forward()` and went on once deleted other members' posts and registered members on a closed site. So `Page::forward()` ENDS such a request (the status the page set, no `Location`, no body; the legacy page closes the session first, a controller page's `PageEnded` leaves it for PHP to write when the process ends) when it is to end the page, as it ends one it redirects (a controller page's `forward()` throws `PageEnded`, answered the same way); only `forward($location, false)`, which asks not to end the page, returns. That is the floor, not a licence: a handler still `return`s (or calls `deniedContent()`, `noContent()` or `goneContent()`, which end the page) after every refusal, and a missing or unreadable object is handled before it is dereferenced. A controller that draws a site page (`PermalinkController`) never forwards: it RETURNS the refusal's response (`PageRenderer::denied()`, `redirect()`), so nothing follows it, and a shell writes that response and ends (a `PageEnded` a service's `ControllerPage` throws becomes the shell's `forward()`, which ends a script's request). `Tests/Characterisation/XhrForwardEndsRequestTest` (a legacy page and a controller page), `PostDeletePagesAccessTest`, `AccountDeletePagesAccessTest` and `RegistrationRefusalEndsTheRequestTest` pin this.
- Permission comes before side effects. A page that deletes or changes an entity checks it itself, and a valid form token or a signed request proves only who is asking: `Entity::delete()` and `Entity::save($overrideAccess)` check nothing the page should (system code, the queue worker and tests delete with no user), so a request handler never relies on them. `PermalinkController`'s POST and DELETE (the post permalink's save and delete), `Page::editRequestedEntity()` (the StaticPages `View`'s POST) and `Page::deleteRequestedEntity()` (its DELETE) do it in one order: `gatekeeper()` (the page's 403 for a visitor), then a post that is missing or that the requester may not read is answered as one missing (the same answer, and the handler ENDS there), then `canEdit()` else the 403. A content type's form (`ContentPages::form()` and `save()`, the one implementation for every content type registered with `addContentEditRoute()` and `addContentDeleteRoute()`: see docs/agents/pages/content-editing.md) asks the write permission (`#[IsGranted(SitePermission::WRITE)]`), answers a post that is missing, unreadable or of another type as missing, and refuses a stored post the requester may not edit, form and save alike, BEFORE `saveDataFromInput()`, which stores uploaded files, fetches the addresses it is given and queues announcements before `save()` would refuse; the content plugins' edit pages that are still legacy pages (`*/Pages/Edit.php`) call `createGatekeeper()` and, for a stored post, `Page::editGatekeeper()` in the same place. A new handler that changes an entity does the same, before it reads anything of the request into the entity. The profile's save (`ProfileController`'s POST) relies on the first statement of `User::saveDataFromInput()`, which asks `canEdit()` and returns before it reads input, stores a file or saves (`ProfileControllerTest::testNothingIsStoredBeforeTheSiteSaysWhoMayEdit`): that check must stay first in that method. Every delete page asks `Page::mayDeleteRequestedEntity()` (the order above, then, for an ACCOUNT, `adminGatekeeper()`, else `canEdit()`): the permalink's DELETE and a content type's delete address (`PermalinkController`'s DELETE and `ContentPages::delete()`, which ask the same through `Permalink\PostDeletion::refusal()` and answer with a response instead of returning), `ContentPages::deleteAny()` (`/delete/<id>`, which takes any entity, a `User` too, and asks the same through `PostDeletion::refusal()`) and the content plugins' `Pages/Delete.php` that are still legacy pages, whose handlers `return` when it says no. The pages of the site that delete or take a file off a post ask the write permission as well, and the answer does not depend on the post: `PostDeletion::refusal()` refuses a member the site does not let write right after the visitor's refusal (`Permalinks::canWrite()`, which is `Idno::canWrite()`), a content type's delete address and `/attachment/<post>/<file>` carry `#[IsGranted(SitePermission::WRITE)]`, so a read-only member is refused the same way at every address, whether or not the id names a post. An administrator can write, so an administrator's deletion of an account is unaffected. `/delete/<id>` answers an id that names no post exactly as it answers a post the member may not read (a redirect home with no message), so the address does not tell which posts exist. An ACCOUNT (a `User`) is therefore deleted only by an administrator's browser session (a member cannot delete their own account through any of them, and a signed API request never is an administrator), as on the admin Users page; like that page, they refuse neither an administrator deleting their own account nor the last administrator's. A redirect built from the `Referer` or a `forward-to` field goes through `RedirectTarget::sanitize()`; the "deleted" message is `esc_()`. A content type's delete address, `/delete/<id>` (`ContentPages::afterDelete()`) and the StaticPages delete page (`Page::forwardAfterDelete($object)`) send the member back to the `Referer` (sanitized) unless that page was the deleted post itself (its address, edit page or delete page: a post that is gone), then to their drafts page (`drafts/`) for a draft, else the home page; the permalink's DELETE sends them back to the `Referer` (sanitized) whatever it was. Every edit page of an existing post draws a Delete control (`templates/default/entity/edit/delete.html.twig`, from the shared edit footer, only for a stored post the viewer may edit): a confirmed POST with the form token, in a form of its own outside the edit form, so a draft can be deleted. Uploaded files are read through the page being served (`Page::uploads()`, `PageContext::files()`), and only a file PHP received through HTTP is received: a path named in a request field, or a file the site fetched itself and attached, is never mistaken for one. `ContentPages::editAny()` (`/edit/<id>`) answers a post that is missing or that the requester may not read as one that is missing (a redirect home: the address does not tell which posts exist), sends a requester who may not edit it to the post, and only then draws its form. `ContentPages::deleteAttachment()` (`/attachment/<post>/<file>`) answers a post that is missing or unreadable with the 410 page, refuses a requester who may not edit the post, and removes a file only when its id is one of THAT post's own attachments (`ContentEditing::deleteAttachment()`, as `Entity::deleteAttachment()` always did), saving the post only if something was removed (the legacy page saved it whatever the id). The StaticPages category pages call `adminGatekeeper()` themselves. `Tests/Characterisation/PermalinkDeleteAccessTest`, `PostDeletePagesAccessTest`, `AccountDeletePagesAccessTest`, and `PermalinkWriteAccessTest` pin this.
- A stateless request (a signed API request, a bearer token) that STARTED its session (it carried no cookie) ends it as soon as it is known to be stateless (`Session::endSessionStartedHere()`, at the end of `tryAuthUser()` and in `authenticateStatelessly()`), while the session is still open: a page that draws closes the session before the request ends, and a closed session cannot be destroyed, so the shutdown function alone left one behind for each such request. Its cookie is taken off the response and `$_SESSION` stays an array in memory for the rest of the request (a message added later is drawn). A session the request carried is left alone. `Tests/Characterisation/SignedRequestSessionsTest` pins this.
- Unpublished entities: an entity whose publish status is set and is not `published`
  (a draft, for example) is visible only to its owner and to site admins, whatever its
  access setting. `Entity::isHiddenByPublishStatus()` holds the rule; `canRead()` applies
  it, and `getObjects()` on every database (through `EntityRepository::find()` on SQL sites) leaves such entities out of lookups
  (unless `setIgnoreAccess(true)` is in effect), so they are not found, exactly like
  entities the user has no access to; `EntityRepository::find()` does the same. An empty
  publish status counts as published. Counts (`countObjects()`, `EntityRepository::count()`) do
  NOT apply this rule: drafts the user cannot see are counted.
- Bans and takedowns (core holds the model and every refusal; no page bans or reviews anyone: a moderation plugin calls the methods):
  - `User::ban($reason, $byId, $hideProfile = false)` records `banned` (time), `ban_reason` (tags stripped, 2000 characters), `banned_by` (the administrator's record id) and `ban_hides_profile`, and takes the administrator right: `unban()` clears the ban and does not give the right back. `canBeBannedBy()` is the one rule, held by `ban()` itself: only an administrator who is neither banned nor closed bans; nobody bans themselves; a remote user is never banned; and an administrator is not banned when `User::countUnbannedAdmins()` says they are the last who can sign in. That last rule cannot decide anything inside one request (the banner is an administrator who can act, so there are always two), and it is a read followed by the caller's save with no lock: `ban()` asks again of the member as stored, but two administrators who ban each other at the same moment can still both succeed and leave none. The site is then recovered from the console, because a ban takes the administrator right and `composer console -- idno:admin:create` (or `idno:setup:link`) makes an administrator while the site has none. The reason, the time and the administrator are never in a member's JSON or JSON-LD (`getBan()` is for administrators' pages).
  - A banned member is refused every credential on the next request, and what was queued as them is dropped: `Session::logUserOn()`, `refreshSessionUser()`, the session restore, the API key and signed requests, IndieAuth codes and tokens (Micropub), the administrator API key Micropub takes as a token, a password reset, an invitation's right to make an administrator, and a queued event run as them (`LegacyUserContext`). A ban is lifted by `unban()` and every credential works again.
  - `ban_hides_profile` (`User::isHiddenByBan()`): the profile page and its JSON, feeds and mention search answer as if there were no such member, except to an administrator. A banned member is never found by WebFinger. Their posts are not taken down by a ban (a plugin does that one by one when it wants to), but they are no longer served to other servers (`ActivityBuilder::isFederated()`: 406, quotes refused). A 410 actor is final for a remote server that reads it (Mastodon treats it as deleted and drops its follows): when a ban is lifted, those servers may not take the actor back. An Undo Follow that arrives during a ban is still taken, since it only removes a record, so nothing is delivered to someone who unfollowed.
  - What the ban hides besides the profile and posts: a member hidden by a ban has no portfolios for anyone but an administrator (`Portfolio::canRead()`: the page, its record address, its alternates all answer as for a missing record), and the comments, likes and other annotations they made on other people's posts are left out of what a visitor is drawn, counted or given in JSON, feeds and ActivityPub (`Entity::getAnnotations()`, `getAllAnnotations()`, `countAnnotations()`, `jsonSerialize()`; the stored annotations are untouched, so lifting the ban brings them back). No ActivityPub `Delete` is sent for each post on a ban: copies on other servers may stay.
  - A save never undoes a ban or a takedown made since the record was loaded: `User::save()` keeps the stored ban fields and the administrator right of a member who is banned in the store, and `Entity::save()` keeps the stored `moderation_status`, `moderation_prior_status` and the `publish_status` that goes with them, unless the call comes from `ban()`/`unban()` or `moderate()`/`unmoderate()` on that copy (one read, only for a record that already exists). Code that holds a user across a slow call (a sync, a token refresh) saves onto a fresh copy.
  - A post taken down (`Entity::moderate($status)`, status `removed` or `hidden`; `unmoderate()` restores the exact status and access it had, a draft included, and `moderation_prior_status` keeps the first one when it is moderated twice) is unpublished by the rule above: found by nobody but its owner and the administrators, in no public or member listing, feed, tag or search (the administrators' site archive still holds it, as evidence), and an `entity/moderated` notice tells whoever may see it why. Its owner cannot change or delete it by any route, whether the page, a signed request or Micropub asks `canEdit()` or not: `canEdit()` is false for the owner (an administrator too) and for any member who is not an administrator, `save()` keeps the status, and `delete()` itself refuses everyone but an administrator who is not the owner (and code that has set the database to ignore access, the removal of an account). `Entity::restoreAnnotation()` puts a comment back under its own key. Atmosphere deletes the post's records (and its Bluesky post) from the member's own PDS when the takedown is saved (`EntitySync::actionFor()` answers `unsync` for a post that is no longer public and published), and writes them again when the post is restored; AT Protocol syndication by another plugin is not reached. A takedown cannot reach a public file the post's images were served from before the takedown, which a shared cache or CDN may keep serving (`Cache-Control: public` with a long expiry) until the operator purges it.
  - ActivityPub (`docs/agents/plugins.md`): a banned or closed member's actor, outbox, followers, following and inbox answer 410 with no key; nothing but a `Delete` is delivered for them and no Follow is accepted; `moderation/takedown` and `moderation/restore` (triggered by whoever takes a post down or puts it back) deliver a `Delete` and a `Create` for a post that was published and is public, and nothing for a draft, a non-public post or a private site. A `Delete` is queued as nobody, so a ban made after it was queued does not drop it; the save that restores a post sends no Update, only the Create, and a server that deleted the post (Mastodon keeps a tombstone) may refuse it.
- Text linkers (`DefaultTemplate::parseURLs()`, `parseHashtags()`, `parseUsers()`, and the Twig filters over them): they link text only, never inside a tag,
  a link, a script, a style or a textarea, and `parseHashtags()` never decodes an entity of `< > & " '` or a backtick; an address in an attribute of sanitized HTML
  is therefore never made into a link. `Tests/Kernel/TemplateLinkersTest` and `Tests/Core/ParseLinksOutsideTagsTest.php` check this against an HTML parser (the one private method all three go through is `Parsing::mapText()`), and
  `IdnoPlugins/Event/Tests/RSVPOutputTest::testLinkingTheSanitizedBodyAddsNothingToTheMarkup` through a real template; `Tests/Core/ParseHashtagsTest.php`
  pins every spelling of those entities (named, decimal, hex, leading zeros, either case of `x`) while named letters such as `&auml;` still decode so that
  `#Äpfel` links. Don't `html_entity_decode()` text that is going to be printed as HTML.
- Tags are text, everywhere they are printed (HTML, RSS, JSON Feed, Markdown front matter, ActivityPub `tag`): the content types store `Idno\Core\Tags::clean()` of the `tags` input (a trimmed string without control characters or text-direction overrides and isolates U+202A-202E and U+2066-2069, or a list of them; the zero-width joiner stays; markup is kept as text and `<3` and emoji joiners survive, so nothing is stripped at save), `texts()` reads a stored value of any shape (a nested list, an h-card) as a list of texts, and `Entity::getTags()` uses it. The `classic` `forms/output/tags` and the Twig one (through the `tag_texts` filter) draw only those texts, escaped; JSON Feed, Markdown and ActivityPub get tags from `getTags()`, which keeps `#[A-Za-z0-9_]` words only. `Tags` is pure (`url()` takes the site's address). `Tests/Unit/Core/TagsTest`, `Tests/Core/TagOutputTest`.
- The session cookie is HttpOnly, Secure over https and `SameSite=Lax` (`Idno\Core\Session::init()`: the browser does not send it with a cross-site POST or a request another site's script or frame makes, but it DOES send it on a top-level GET navigation, a link or a redirect from another site, so a GET that changes something needs a token or a one-use state of its own; the expiring cookie of a logoff carries the same attributes). `init()` also sets the session's cache
  limiter to `nocache` before the session starts (`session_cache_limiter('nocache')`), so the lines that keep every page out of shared caches (`Expires` in 1981,
  `Cache-Control: no-store, no-cache, must-revalidate`, `Pragma: no-cache`) are the site's own and a host whose php.ini says `public`, `private` or nothing still sends them
  (`Tests/Characterisation/SessionCacheLimiterTest`); a site that relied on its own `session.cache_limiter` no longer gets it. The limiter does not depend on the session handler. No
  `P3P` header is sent, and `Session::validate()` is gone. `session_hash_function` is read and ignored. A session is
  never empty: `init()` writes `$_SESSION['secure']` (whether the session began over https), because the database
  session handler (Symfony's PdoSessionHandler, MySQL and MariaDB) destroys an empty session when it writes, so a
  visitor with nothing else in the session would get a new id on the next request and the form token, which is kept in
  the session, would be lost with it (the token now makes the session non-empty by itself; `secure` stays) (every form a visitor posts, a password reset for one, would fail with
  "Invalid token"; SQLite's session files keep empty sessions, which is why only MySQL showed it:
  `MailFlowsTest::testThePasswordResetSentByTheWebServerIsRecordedAndReadOverHttp` proves it, as the test rig on
  MySQL). A signed API request's signature is compared with `hash_equals()`, and no log line at any level holds a
  signature, an expected HMAC, an API key or an access token (`Tests/Kernel/SessionSecretsNotLoggedTest`,
  `Tests/Characterisation/SessionCookieTest`). An `access_token` (and a `code`, `token`, `key`, `sig`, `signature` or `__bTk`: `QueryRedactor::NAMES`) in a query string also stays out of the fatal-error
  page's log line, the oops mail and the diagnostics report: `Idno\Core\QueryRedactor` (pure; `query()` and `uri()`) replaces its value with
  `[redacted]`, matching the name as PHP registers it (URL-decoded once, cut at a NUL byte, leading spaces stripped, `.` and space read as `_`, a `[` with a `]` after it ends the name, one without becomes `_`; the unit test checks every case against `parse_str()`) (`Tests/Unit/Core/QueryRedactorTest`, `Tests/Core/FatalErrorPageTest`, `MailFlowsTest::testOopsAlert`).
- HTTP Signatures (draft-cavage-http-signatures) for all ActivityPub federation
- What an incoming signature must cover: `HTTPSignature::verify()` refuses a request
  unless its signature covers `(request-target)`, `host` and `date`, and, for any method
  but GET and HEAD, `digest`. Each of those headers must be present; the `Digest` must be
  the SHA-256 or SHA-512 of the body (RFC 3230: several digests and any letter case are
  accepted); and the `Date` must be no more than twelve hours old (`MAX_AGE`) and no more
  than an hour ahead (`MAX_CLOCK_SKEW`), the window Mastodon uses. Mastodon, GoToSocial,
  Pleroma, Akkoma and Misskey sign all four on a delivery. Don't relax this: a signature
  proves only the headers it lists, so without `digest` the body is unsigned. Deliveries
  are not remembered, so one can be replayed while its `Date` is in the window; handlers
  must be safe to run twice. Only draft-cavage signatures are understood, not RFC 9421.
  `verify()` takes the `Request` and rebuilds the signed string from it as it arrived: the method from
  `getRealMethod()` (never one a parameter overrides), the request target from `getRequestUri()` (the path
  with any subdirectory the site is in and the query, as the sender signed it; never `getPathInfo()`), every
  other header from `$request->headers` (the `Host` header as received: `getHost()` would take a proxy's
  forwarded host), and the digest against `getContent()`, the body the inbox reads, once. A proxy in front of
  the site must pass the `Host` header and the path through unchanged, as it had to before.
  `IdnoPlugins/ActivityPub/Tests/HTTPSignatureCoverageTest.php` checks this.
- Nothing a delivery asks for happens before its signature is verified but what verifying needs:
  `ActivityHandler::handle()` parses the body (400 when it is no activity), looks up the member the activity's
  object names, by handle and only for an address under the site's `actor/` (a member's actor is always
  `{site}actor/{handle}`; any other address names nobody), and fetches the sender's key through the remote
  client, signed with that member's key for servers that only answer signed fetches (a member with no key pair is
  given one). So the server at `keyId` can tell whether the member exists, which a public site's actors show
  anyway. A Follow's target is compared with the inbox's member, and anything is stored or sent, only after.
  The body is never logged.
- The signer is the actor: the key's owner must be exactly the activity's `actor` (or its `id`), else 401. The
  owner is confirmed by its own actor document (`RemoteActor::fetchKey()`): a key at an address of its own only
  names an owner, whose document, fetched at the owner's address, must publish a key with exactly that `keyId`;
  the key is read from that document. An actor document counts only at its own address (its `id` is the address
  fetched or, after a redirect, the one that answered, compared without the fragment and otherwise as written).
  The handlers use the document read while verifying and never fetch the actor again, so a follower is stored
  under the verified actor's address with that actor's inbox and key, whatever the address answers later.
- CSRF tokens on all form POSTs to legacy pages (a legacy page that overrides `post()` has none: see below).
  The token is ONE per session (`Idno\Security\FormToken`, token id `idno`): Symfony's `CsrfTokenManager`
  (`security.csrf.token_manager`, wired by hand in `config/services.php`, `framework.csrf_protection` stays off because it
  needs `framework.session`) on `Idno\Security\SessionTokenStorage`, which keeps it in `$_SESSION` through
  `NativeSessionTokenStorage` and, where no session is active (the console, the queue worker, a test in-process), in the
  process, so drawing a form never starts a session or sends a header. The value a form prints and a request posts is the
  STORED value, 64 lower-case hex characters made by `Idno\Security\HexTokenGenerator` (`bin2hex(random_bytes(32))`), not
  the manager's per-call randomised form: it is stable for the session, and `PageNormaliser` and the golden pages see the shape they always did. `Bonita\Forms::token($action, $time)` returns it and ignores both arguments;
  `Forms::validateToken()` is true for a stateless (API) request and otherwise checks `__bTk` alone (`hash_equals` through
  the manager; a missing, array or odd value is simply invalid, never an error); `__bTs` and `__bTa` are still printed and
  ignored, and a token is good for the session's lifetime (`form_token_expiry` is read by nothing). The session makes its token at its first
  request (`Session::init()`), because a page draws its forms after `session_write_close()` and a token made then cannot be stored
  (`SessionTokenStorage` reads a closed session's `$_SESSION`); `Session::logUserOn()` replaces the token at once when it
  regenerates the session id (`Forms::forgetToken()`), and `logUserOff()` empties the session,
  so a token never outlives the id it was made for; where no session is active the token is kept in the `SessionTokenStorage` object, which is right only because the container lives for one request on the web (a long-lived process, such as the queue worker, never draws a form for a person); the stored token also makes an anonymous session non-empty for the
  database session handler. A form opened before the upgrade (the old keyed hash) fails once with "Invalid token." and
  changes nothing. No log line holds a token or part of one (`Page::debugLogToken()` is gone). `site_secret` no longer
  makes form tokens (it still signs ActivityPub quote stamps). New-style controllers check the same token with
  `#[IsCsrfTokenValid]` (see "Adding a route" (docs/agents/routes-and-site-pages.md)); the upgrade step `POST /_upgrade/step` changes state without either, under the conditions
  stated there (no input selects what it does, nothing while the schema gate is open, bounded and
  serialised work, `no-store`, a same-origin path redirect, encoded output)
- A form POST over `post_max_size` is refused as that, not as "Invalid token.": PHP throws such a body away whole, form token included, so it arrives with no fields and no files. A POST of a form (multipart or urlencoded) that holds no field and no
  file whose declared `Content-Length` is over the limit (`Idno\Core\Upload::wasDropped()`, judged by the REAL method: a POST with `X-HTTP-Method-Override` is still that POST, and PHP parses no PUT, PATCH or DELETE body, so none of those is ever "dropped"; the limit is read in that
  legacy class, never in `Idno/Http`) is refused by `Page::post()` and by `LegacyPageLifecycle::requireFormToken()` before the token is looked at (a token carried in the address does not make the page act on the empty body), and the page's handler never runs. A browser gets the
  message that names the limit ("What you sent was larger than this site accepts at once (8 MB)...") and is sent back to its form (the `Referer` through `RedirectTarget::sanitize()`, the site's address when it names none). A signed API request, and any request that
  takes no form token (`formTokenReplacedBy`), is answered 413 with JSON (`{"error": "request_too_large", "message": ...}`) and no session message. A script's (XHR) request is refused as the invalid-token refusal is: a controller page draws the 403 page with the message; a legacy page
  cannot redirect it and answers an empty 200 with the message left in the session. A request with no `Content-Length` is not recognised. Pinned by `Tests/Characterisation/DroppedUploadBodyTest` and `Tests/Unit/Core/UploadDroppedTest`.
- A file the server refused for its size is never a post without it. `Idno\Core\Upload::maxFileSize()` is the smaller of `upload_max_filesize` and `post_max_size` (a file cannot be larger than the request that carries it), `maxFiles()` is `max_file_uploads`, and `messageFor(UploadState, name, error)` says what happened to a file that was not received (the limit, "did not finish", a fault of the site, or none arrived), with the name escaped. A photo post (`Photo::saveDataFromInput()`) looks at every file first (a refused file, a file that is not a picture the site shows (`Upload::isShowableImage()`) or one carrying script tags ends the save) and stores none until all pass, and a new photo post with no photo, or an existing one that would be left with none, is refused; Media and the profile picture report a refused file instead of dropping it. The forms state the limits and check them in the browser before sending through `templates/default/forms/upload/limits.html.twig` (the Twig function `upload_limits()` gives it the numbers as plain values); the server is what decides.
- Pages that override `post()`: `Page::post()` is what checks the form token, so a page
  that overrides it has no CSRF protection of its own and must not act on a session
  cookie alone. The same holds for a site page with `formTokenReplacedBy`: its
  state-changing requests are made stateless before the page is begun, so they cannot act on a session cookie
  by construction (see "Adding a route" (docs/agents/routes-and-site-pages.md)). The ActivityPub inboxes (`IdnoPlugins/ActivityPub/Http/InboxController.php`, `receive()`, listed in the same file) answer a delivery only on the strength of its HTTP signature, as above. The Micropub endpoint (`IdnoPlugins/IndiePub/Http/MicropubController.php`, a site page whose POST declares `formTokenReplacedBy` and is listed in `Tests/Kernel/fixtures/form-token-exemptions.php`)
  answers a POST only when `Micropub::authenticate()` found a credential, in this order: a member's IndieAuth access token (the `Authorization: Bearer` header, else the `access_token` field), the first administrator's API key, then a signed API request (the member's signature, made with their API key; the lifecycle made the request nobody's, so the controller verifies the signature again with `ApiSignatureVerifier`); each is held through `Session::authenticateStatelessly()`. Otherwise it answers 401 (a GET, for
  `q=config` and `q=syndicate-to`, the two queries the endpoint has, and nothing for any other `q`, is held to the same rule). The
  IndieAuth `Auth` and `Token` pages act on the authorization code in the request, not
  on the session. `IdnoPlugins/IndiePub/Tests/MicropubEndpointAuthTest.php` checks this
  over HTTP with a logged-in browser.
- Access tokens count at one page: an IndieAuth access token (and the first administrator's
  API key, which the plugin also takes as one) authenticates a request only where
  `\IdnoPlugins\IndiePub\Service\Micropub::authenticate()` is called, and that is the Micropub controller's
  `query()` and `post()`. On every other page a request that carries a token is treated as
  if it carried none: it is anonymous, or it has its browser session and needs a form
  token. Don't call `authenticate()` from an event listener or anywhere else that runs for
  every request; a plugin that wants to accept tokens does so in its own controller. The token
  endpoint (`GET /indieauth/token`) looks a token up to describe it and logs nobody in.
  The Micropub endpoint holds a token to the scope stored with it (see "IndieAuth PKCE and scope" below). The core signed API (`X-IDNO-USERNAME` /
  `X-IDNO-SIGNATURE`, made with the user's API key) is a separate, general credential: it
  authenticates a request to any page, and `User::isAdmin()` is false for every API
  request (and `ROLE_ADMIN` is never granted to one), so neither credential passes `adminGatekeeper()`.
  `IdnoPlugins/IndiePub/Tests/AccessTokenReachTest.php` checks this over HTTP. A queue
  worker or console process has no request and so no token: events run as the user the
  message names (`LegacyUserContext`), and the `user/auth/request` event no longer has an
  IndiePub listener. The import and export pages, which an API request must not reach
  without a form token, are closed to a bearer token for the same reason
  (`Tests/Characterisation/AdminPortabilityPagesTest`).
- A site page that must take POSTs without a form token (the ActivityPub inboxes, Micropub, the IndieAuth
  endpoints) declares `formTokenReplacedBy` and authenticates the request another way; a legacy page
  overrides `post()` itself. Never get the same
  effect by calling `Session::setIsAPIRequest(true)` (deprecated; it logs one line) or
  `authenticateStatelessly()` for a request that has not presented a credential (an API
  signature or an access token): the flag turns off the token check in `Page::post()` for
  whichever page the request reaches. In particular, don't decide what a request is
  for by matching `$_SERVER['REQUEST_URI']`, which includes the query string.
  `IdnoPlugins/ActivityPub/Tests/InboxRequestTest.php` checks this over HTTP.
- Command-line scripts, `var/`, `config/`, `bin/`, `frontend/`, `Tests/`, `docs/` and `warmup/CLI/` (which no longer
  ships; the rule stays for a site upgraded by overwriting files) are
  denied over HTTP, and the scripts refuse to run under a web SAPI (see "New code conventions" (AGENTS.md))
- The site's configuration (`configuration/`) and the upload directory under the project (`Uploads/`, where the web
  installer always puts uploads and `idno:install` does by default) are denied over HTTP by every shipped configuration
  (the root `.htaccess`, both `.dist` files, `nginx.conf`, the Caddyfile, both routers), in any letter case, and
  A PHP file under `vendor/` is refused by every shipped configuration and both routers (`vendor/.*\.php$`): a request must not start a script a
  package ships. The scripts and styles the classic look loads from `vendor/` are served (`DeniedPathsTest`).
  `Uploads/.htaccess` refuses everything itself. A stored file reached by its path would skip the file page (`FileController`) and so
  the post's `canRead()`, the `restricted` mark and the export archive. `Tests/Unit/Install/UploadsDeniedTest` reads
  every shipped configuration and runs its deny rules against upload paths in mixed case, and resolves each path through
  nginx's own choice of location (an exact location, else the longest prefix, which wins outright when it is `^~`, else the
  first matching regex in the file's order): the uploads are refused by `^~ /Uploads/` and `^~ /uploads/`, which no regex can
  override, and by the case-insensitive deny regex placed before the static-asset and `.php` locations, so a reordering that
  hands `/UPLOADS/x.png` to the static location fails it. Both test routers match their rules on the path as a web server does
  (read from the request URI, decoded once, repeated slashes made one, `.` segments removed and `..` segments resolved, one that would climb above the root staying at `/`: `//Uploads/x`, `/./Uploads/x`, `/x/../Uploads/x`; `Tests/build/router.php` no longer refuses a `..` inside a name once the segments are resolved).
  `DeniedPathsTest::testStoredFilesUnderTheUploadsDirectoryAreRefused` asks the rig for a stored `.file` and `.data`, in those
  spellings too (sent as written), and `testDotDotSegmentsAreResolvedBeforeTheDenyRules` the `..` ones.
  An upload path elsewhere in the document root needs a rule of its own (`docs/install/instructions.md`).
- Private sites (`walled_garden`) and pages that controllers serve: `PageRequestListener` applies `LegacyPageLifecycle::mayView()` (a public site, a logged-on visitor, or `#[SitePage(publicOnPrivateSite: true)]`, which
  the legacy `addRoute(..., true)` and `addPublicRoute()` of the page's class also set) after OPTIONS and before the page is entered; a refusal is the site's 403 page in the request's template type, fires no
  `page/head` or `page/get` and is logged as nothing. Public on a private site: the home page only where a plugin made its route public, the manifest, the service worker and WebFinger (which names no member there: see below). Refused to a visitor: the
  feeds, `/search`, tags, `robots.txt`, the mention search and the form token endpoint (`PageContractTest::testWalledGardenAnswersForEachPage`, `PrivateSiteAccessTest`). A PRIVATE SITE ANNOUNCES NOTHING BY ITSELF, AND NAMES NO MEMBER TO ANOTHER SERVER: `WebSub::publish()` and its `published` listener ping no hub, `Webmention::queueMentions()`, `pingMentions()` and `sendWebmentionPayload()` (the forward of a mention to the page a reply answers, and the `webmention/send` event) send no mention, the ActivityPub plugin federates nothing (see "ActivityPub Plugin" (docs/agents/plugins.md)), Atmosphere writes nothing to a PDS (`EntitySync::shouldSync()`, the queued sync, unsync, delete and backfill handlers and the backfill page) and
  `/.well-known/site.standard.publication` is a 404 (it names a member's DID), the backfill page writes nothing (its publication record carries the site's name, address and description), `syncEntity()` is guarded too (connecting an account is the member's own act and stays), and WebFinger is the site's 404 page for every resource, a member who exists included (`LegacyWebfingerDirectory::find()` describes nobody on a private site; the controller
  stays `publicOnPrivateSite` so a stranger gets that 404 and no 403 that says the site is private). Each is asked when the thing is sent or answered, so an event queued while the site was public is refused when it runs. STORED FILES: `LegacyStoredFiles::lookUp()` gives a visitor (nobody signed in) of a private site `FileOutcome::Missing` for every file, before any other rule (the 404 page of a missing file, for every method, range and conditional request, an archive included: no 403 that says it exists); the route stays `publicOnPrivateSite` so the page can answer that 404 and not the walled garden's 403. A file attached to no entity is refused the same way. Nothing a visitor sees depends on a stored file: the site's icons are static `gfx/` files, and the sign-in, 403 and registration pages draw none; a member's avatar is a stored file and so is hidden from a visitor. A signed-in member, and a signed request, are served as on an open site (`PrivateSiteFilesTest`). So on a private site a visitor gets no stored file at all, and a third-party public page built from uploaded files (a plugin that made its route public, a static home page with uploaded pictures, a Micropub client loading a returned `/file/` address without a cookie, images linked from a syndicated copy or a webhook) shows no images to visitors. WHAT STAYS OPEN, on purpose: what a member or an administrator chooses to send (POSSE syndication of a post, webhooks the member or administrator configured, a WebSub subscription that following a remote member makes with that member's callback address), the `Link rel="hub"` and ActivityPub `<link rel="alternate">` that members of a private site see (they name the hub and a 404), the webmention endpoint that receives mentions, and followers and posts other servers already hold (they are not recalled).
  `Tests/Core/PrivateSiteOutboundTest`, `IdnoPlugins/ActivityPub/Tests/PrivateSiteTest`, `PageContractTest::testWalledGardenAnswersForEachPage`. The form token endpoint
  (`/service/security/csrftoken/`) answers only an XHR request, the session's own stored token, `Cache-Control: no-store`, and no CORS header. Caching of every site page is the session's `nocache` lines unless the page
  asks with `PageContext::setCaching()`. THE FRONT DOOR: the 403 page (`templates/default/pages/403.html.twig`) of a visitor of a private site says the site is private (its title is the heading) and how an invited
  person gets in (the link in the invitation mail), and offers the sign-in page (the link keeps the id `soft-forward`); a visitor refused on a public site is asked to sign in; a SIGNED-IN member refused for lack of permission is
  told so and offered the home page, never a sign-in link. The navigation (`shell/nav.html.twig`) offers a visitor of a private site the sign-in page alone (no Home, no Search: both only refuse them; the site's name at the top leads to the sign-in page), and the sign-in page
  says the site is private. `setting('walled_garden')` is what the templates read. Pinned by `Tests/Characterisation/PrivateSiteFrontDoorTest`.
- Account pages are closed to API requests: a page registered for a route under
  `/account/` (settings, password, the API key's tools page, access tokens, the account's own export of its
  posts as a feed (the form and the feeds, `PortabilityController`, made by `Idno\Portability\FeedExporter`) and
  what plugins put there) answers 403 to any request for which `Session::isAPIRequest()` is
  true by the time the page is dispatched, that is, one signed with `X-IDNO-USERNAME` /
  `X-IDNO-SIGNATURE`. An API key or token is a credential for publishing, and must not be
  enough to change the password or email address or to read the key. `PageHandler` records
  the page classes when `addRoute()` / `hijackRoute()` is called with such a pattern
  (`PageHandler::isAccountPage()`), and the Legacy pages plugin's dispatcher refuses them in a
  `before_handler` hook; the decision is made from how the page was registered, never
  from the address of the request. For a page a controller serves the same refusal is `LegacyPageLifecycle::refusesApiRequest()` (the attribute's `accountPage`, or a registration of the page's class under
  `/account/`), a Security `AccessDeniedException` drawn as the page's 403 with the legacy refusal's session message, for every method. Put a page that manages credentials under `/account/`.
  Only a web request goes through `serve()`: the queue worker and the console have no request,
  no API signature and no router, so nothing there is affected (events run as the user a
  message names). Everywhere else a signed request acts as its user with no form token, and
  is never an admin (`User::isAdmin()`). `Tests/API/AccountPagesTest.php` checks this over HTTP.
- User search: `/search/users/` (`UsersController::search()`, answering JSON) draws, for each match, the member's email address
  and the administrator's controls (make admin, block, delete), so the controller class asks for `ROLE_ADMIN` (not any member); its only caller is the admin Users page. A member gets 403 for every template type, for a
  search by email address and for a chosen `template`. Don't add a member-facing use (an @mention picker, say)
  to it: write a separate page that returns handle, name, avatar and profile address only.
  `Tests/Pages/Search/UserSearchAccessTest.php` checks this over HTTP.
- HTML sanitization via HTMLPurifier
- Template variables and the included file: `Idno\Templating\PhpTemplateEngine` keeps the located
  `.tpl.php` path on a private static stack (pushed before the render, popped in a `finally`) and reads
  it for the `include` after the variables are extracted, so no template variable (`path`, `vars`, `t`,
  `k`, `v`...) can change which file is included. A template still sees the caller's own `$path`
  variable. Never `include` a path held in a local variable of a scope that variables from outside are
  written into. `Tests/Core/TemplateIncludeTest.php` and the contract case in
  `Tests/Kernel/TemplateContractTest` check this.
- Output in templates: the templates of core and of the bundled plugins are Twig files, which autoescape (`.html.twig`: HTML;
  `.txt.twig`, a plain-text mail, is not escaped and must print text only). What still matters in them: every `|raw`,
  `autoescape false`, `filter raw`, `apply raw` and `source(` is on `Tests/Templating/fixtures/raw-allowlist.php` with its reason
  (`Tests/Unit/Templating/RawUsageTest`), and `|raw` is never for a value a person or another site supplied; an address that
  goes into `href` or `src` and came from a person or another site goes through `|http_url` (http or https, else an empty
  string), also where it was checked when it was stored, because values stored before a check are not rewritten; a value inside
  inline JavaScript uses `|e('js')`, or `js_string()` in an attribute; the first argument of `t_html()` is a string literal
  (translations are trusted markup). The old rule stays for the templates that are still PHP, the `classic` ones that a feed,
  JSON, Markdown, ActivityPub, KML or mail draws and a third party's `.tpl.php` files: a `.tpl.php` template escapes nothing by itself. (Markdown is
  the exception to the escaping rule in the other direction: its HTML is purified (`sanitize_html`) and then converted to Markdown text, so nothing is escaped at print time, and
  a value that is not HTML goes through the converter's own escaping.)
  Print every value
  that a person or another site supplied with `htmlspecialchars()`, in text and inside an
  attribute alike; `strip_tags()` and `FILTER_SANITIZE_URL` do not make a value safe
  inside an attribute, because both keep the double quote. An address that goes into
  `href` or `src` must also be an http or https one, or a browser runs it
  (`javascript:`): pass it through `\Idno\Core\UrlValidator::httpUrl()`, which returns
  the address or an empty string, and then through `htmlspecialchars()`. Do this where the
  value is printed even if it was checked when it was stored, because values stored
  before the check are not rewritten. `Tests/Core/UrlValidatorTest.php` checks `httpUrl()`.
  Its pattern is a nowdoc (`UrlValidator::HTTP_URL_PATTERN`). Write a regular expression
  that holds backslashes that way: in a quoted PHP string `\\` is one backslash, which
  once turned a `\s` into "a backslash or the letter s" and refused every host that
  begins with "s".
- Link previews: `LinkPreview::buildPreviewFromData()` keeps the link and the image
  (`og:image` of the fetched page) only when `UrlValidator::httpUrl()` accepts them, and
  `templates/default/entity/LinkPreviewCard.html.twig` (and its `classic` copy, `LinkPreviewCard.tpl.php`), checks them
  again and escapes every value of the preview. `Tests/Core/LinkPreviewCardTest.php`
  checks this.
- The follow bookmarklet and the error mail: an h-card's name, photo and address
  (`templates/default/account/settings/following/mf2user.html.twig`) and the User-Agent,
  query string and referrer of a request (`templates/email/admin/oops.html.twig`) come from
  other sites or from the request, and are stored or passed on as they were sent, so the
  templates autoescape them and put an address into `href` or `src`
  only through `|http_url`. The text part of the mail
  (`templates/email-text/admin/oops.txt.twig`) is not HTML and is not escaped.
  `Tests/Templating/TemplateEscapingTest` checks this (the hostile cards), and the draw goldens `Tests/Templating/fixtures/draws/account-mf2user-*.html` hold the card's markup. The people a page describes are read as text before the card is drawn (`ProfileCards`), so a card another site nests a microformat in never prints an array.
- SSRF protection: the plain client (`Webservice::send()` and its wrappers, the `idno.http_client`
  service) is for the site's own URLs and for services the site's ADMIN configured (the WebSub hub, a
  webhook the admin configured in the site's `webhook_syndication` setting, an API endpoint; a webhook
  address that is no longer one of those goes through `safeSend()`). A webhook is posted through the plain client on purpose: it is an administrator's address, not a remote party's, and an administrator may point it at a server on the site's own network, which the remote client would refuse; the settings page stores only `http` and `https` addresses (`UrlValidator::httpUrl()`). Every other URL goes through `Webservice::safeSend()` or
  `Webservice::safeFileGetContents()` (new code: the injected `$remoteClient`), which refuse a host
  that resolves to a loopback, private, link-local or reserved address on the first request and on
  every redirect hop. That covers a URL a remote party supplied (a webmention's source, the endpoints
  a webmention target advertises, ActivityPub actor and key documents and follower inboxes, Micropub
  media URLs, the hubs and feeds a followed site advertises), a URL taken from content a remote
  server returned, and a URL a logged-in MEMBER typed (a shared or bookmarked
  URL): on a multi-user site a member is not the admin, and a page can redirect
  anywhere. `isSafeUrl($url)` alone does not cover redirects: it checks the first URL only. Calls to
  `\Idno\Core\UrlValidator::isSafeUrl()` stay before those fetches, to refuse early with a log line of
  their own (the share page's probe, in the list below, makes no such early check: it fetches only an http(s) address, through the remote client alone); `Idno\Entities\UnfurledUrl::unfurl()` also keeps its own `gethostbyname()` check of the
  first URL (it refuses a host that resolves to a private or reserved address before any request
  is made; it does not see redirects, which the remote client now does). The fetches are
  `Idno\Legacy\LegacyWebmentionSources::fetch()` (the webmention endpoint's), `Idno\Core\MentionClient`,
  `Idno\Core\Webmention` (`getIconFromURL()`, `addSyndicatedReplyTargets()`), `Idno\Core\WebSub` (feed and topic fetches and
  the subscribe and unsubscribe requests to a hub a feed advertised; its publish ping to the hub of
  the site's own `hub` setting stays on the site client), the share page's probe (`Idno\Legacy\LegacySharing`), the following
  bookmarklet (`Idno\Legacy\LegacyFollows::fetch()`), `UnfurledUrl::unfurl()`, `IdnoPlugins\Like\Like::getTitleFromURL()`,
  `IdnoPlugins\ActivityPub\RemoteActor::fetchDocument()` (actor
  and key documents), `IdnoPlugins\ActivityPub\Delivery::deliver()` and
  `IdnoPlugins\IndiePub\Service\Micropub::fetchMedia()` (the injected `$remoteClient`, read through `BoundedBody` up to
  `webservice_max_download`, 10 MB unless set; a larger file is refused, not cut). The webmention source, actor and
  media fetches are separate methods so that a test can call them on mock clients, because
  `isSafeUrl()` refuses the test rig's own address before they are reached
  (`Tests/Kernel/RemoteFetchCallSitesTest`; the first check's early refusal of a loopback or
  private address at the actor, link-preview and Micropub-media call sites is
  `Tests/Kernel/RemoteFetchRefusalTest`; the flows the rig can drive are in
  `Tests/Characterisation/RemoteFetchTest`). Deliberate difference: a member can no longer
  unfurl, share or bookmark a URL on the site's own private network or on localhost, and a
  site served from a loopback or private address (a development or intranet install) can no longer
  discover and subscribe to the hub of a profile or feed on that same address.
  Also moved, to the remote client, because every URL it requests comes from a member's input or from
  a document a remote server returned: `IdnoPlugins\Atmosphere\ATProtoClient` (below), and the
  pictures an import fetches (`Idno\Portability\ImportedMedia`, below). The export's fetch of an
  attachment the file store does not have goes through the site client only for the site's own origin and the
  remote client otherwise (`ArchiveExporter`). `File::getFileDataFromAttachment()` is gone (nothing called it).
- TLS: every HTTPS request `Webservice` makes verifies the certificate and host name, on both
  clients, unless the boot configuration's `disable_ssl_verify` is set (see "Webservice" (docs/agents/kernel-and-services.md) above). Do not
  turn verification off anywhere else.
- `Actions::createLink()` (`forms/link`, the Idno 2026 template and the `classic` one a feed or JSON would draw; `action_link()` in Twig follows the same rule) prints the address (only if
  `UrlValidator::httpUrl()` accepts it), class, title and confirmation text escaped; the
  confirmation text goes into the handler as one JSON string. The label is markup by design and is
  printed as given, so a caller must escape any text it puts in the label. The hidden form holds the form token and the data, and a browser sends a form as GET or POST only (any other method goes out as a GET with every field in the address), so the form is always `method="post"`: `Actions::linkMethod()` (`link_method()` in Twig) reads the `method` option as `POST` for anything but `GET` (and logs a `PUT`, `DELETE` or unknown one once), and a `GET` link is a plain link with no form, no token and no data. Never print a caller's method on a form that holds a token.
  `Tests/Core/CreateLinkOutputTest.php` checks this.
- File access control: `Entity::save()` records the entity on each of its stored
  files (`attached_entity_id`, the record id, and `attached_entity`, the public id, in file metadata, via `FileSystem::updateMetadata()`), and
  `Idno\Legacy\LegacyStoredFiles` (which `FileController` asks) enforces the entity's `canRead()`: the entity is found by `attached_entity_id` when the file has it, else by `attached_entity` (the public id: this one lookup stays, for a file whose metadata the upgrade has not converted, because a file that read as attached to nothing would be served to anyone). A file that names a post that no record answers to is missing (404) to everyone but an administrator (it fails closed); a file naming no post is served as one that is no post's, to anyone who has its address (an upload that no post uses yet is such a file: the store records no uploader). So `Entity::save()` ties a post to its files and does not leave a post that is not public and published saved when the tie could not be written: a new post is taken back and `save()` answers false, a stored post is not written; a public post is saved (its files are public anyway), and an attachment whose file is gone is nothing to tie (`Entity::linkAttachedFiles()`, `Tests/Common/FileStoreOutageTest`). Entities that own extra
  files (e.g. Photo thumbnails) override `getAttachedFileIDs()`. Custom filesystems
  must implement `updateMetadata()` for this to apply. A file whose metadata has the key `restricted` (whatever
  it holds, even something that reads as no; the export archive and an import's upload carry `admin`) is served to administrators only:
  the file page answers anyone else 403 (`LegacyStoredFiles`: `administrators-only`) before it reads anything, fails closed for any value, and sends
  `Cache-Control: private, no-store`, on the 403 as well (see "Import and export" (docs/agents/portability.md)). A file with the key
  `site_export` (the mark an earlier 2.0 development build put on an archive) is restricted the same way. A file is also administrators-only when its id is
  the recorded export archive (`export_file_id`), marked or not (an archive an earlier release stored has no mark);
  HEAD and Range requests are refused the same way, before any header that describes the file.
- Showing or exporting the configuration: pass settings through
  `\Idno\Portability\SettingsRedactor` first (`redact($settings)` shows a marker, `redact($settings, null)`
  removes the key). It is the ONE rule for which settings are secrets: a name that says password, secret,
  token, key, credential, private, signature, salt, cookie and the like, `dbstring` and `proxy_string`, and the
  user name and password inside any address. The diagnostics report (the running configuration, `$_SESSION` and
  `$_SERVER`) and the archive's `config.json` both use it; never `json_encode()` the `Config` object itself, which
  holds the database password and everything else from `config.ini`. `config.json` holds the stored
  settings only (`ArchiveExporter`): minus the ones that describe the server
  (`ArchiveExporter::SERVER_SETTINGS`: database, paths, sessions, proxy) and whatever the boot
  configuration (`config.ini` or the environment) defines. A plugin that stores a secret in the configuration
  must give the setting a name the rule recognises. `Tests/Pages/Admin/ExportArchiveTest.php` and
  `Tests/Unit/Portability/SettingsRedactorTest` check this.
- Annotations (replies, likes, shares, mentions and RSVPs, most of which arrive as
  webmentions): `Entity::addAnnotation()` keeps the owner's address, the owner's image and
  the annotation's address only when `UrlValidator::httpUrl()` accepts them, and stores an
  empty string otherwise (for the annotation's address, an address of its own on this
  site). The annotation templates of the web page look (`templates/default/entity/annotations/`, Idno 2026) and of the
  `classic` one (`templates/classic/entity/annotations/`, which a feed or JSON would draw) check and escape them again.
  `Tests/Common/AnnotationOutputTest.php` checks this.
  ONE RULE FOR AUTHORS: the post page's like toggle (a second like is an unlike) removes a like by the same check as the author's delete, `Entity::authoredAnnotationKey()` (made on this site, by the member), and removes exactly the key it returns; a like a webmention sent in the member's name is not theirs, so the toggle leaves it and adds their own. `removeAnnotation()` removes by key, and by an address only when it names one annotation (two that share a `permalink` are removed by neither); invented keys never take an existing one.
  WHO MAY REMOVE one: the post's editor, an administrator, and the annotation's AUTHOR (`Entity::canEditAnnotation()` = `canEdit()` or `isAnnotationAuthor()`; the templates draw the link with the same call, passing the annotation's key). The author is the member the annotation names by `owner_id`, which the site alone sets, for the signed-in member or the holder of the access token that made it (the post page's like and reply, Micropub); never from an address a request supplies. Micropub attributes a like or reply to the token's holder whatever person it names, and refuses (400, `invalid_request`, as it does a `userurl` that is no address) a `userurl` that is another member's profile; a person with an address of another site is stored as the holder's too. An annotation stored before `owner_id` that is marked `made_here` is the member's whose profile address it records, if it was written after the account was made (`Entity::isLegacyAuthor()`, one test for the star, the delete and the unlike); an annotation without `owner_id` is never drawn with a member's current name or picture unless the site made it. The administrator's import of another blog's comments (`LegacyPostWriter`) stores the commenter's address as it is in the file and marks the comment `made_here`; it is a member's only by the legacy rule above. A webmention is never `made_here`. An annotation a webmention stores records the page that sent it (`webmention_source`, the source the endpoint fetched), and is known by the address that page declares for itself (`u-url`, its `permalink`) only when that is an address of another site (`TargetHosts::isOnSiteHost()`: any scheme, port or spelling of this site's host is refused) and is not the `permalink` of an annotation another source stored; otherwise it is known by the source itself. Which annotation a webmention replaces: `addAnnotation()` takes over the key of one stored with the SAME `webmention_source`, and, for one stored before the source was recorded (no `webmention_source`), of one with the same address; never one made here (`addAnnotation()` skips them), and never one another source stored SINCE sources are recorded, whatever address the new page declares, so a second page that declares the first page's `u-url` is stored under its own source and the first annotation is untouched. A record stored before sources were recorded has none, and can be taken over once by any page that declares its address (it then belongs to that source). Every address (the declared one, the source, the author's) is cleaned once, as `addAnnotation()` stores it (http or https, no bytes outside ASCII, no tags), BEFORE any of these checks; `addAnnotation()` reports the key it used and the removal of the source's stale annotations leaves exactly that key. A new annotation takes a random key (32 hex characters) that no annotation of any kind holds (a key names one annotation among all the kinds, because it is looked up in every one; keys stored by earlier releases, the md5 of the time and the words, are found and removed the same way, and `removeAnnotationByKey($key, $subtype)` removes only from that kind, and from no kind when a key stored by an earlier release is held by two). An author address (`owner_url`) on this site's host is stored only when the source is on this site's host too: a remote page cannot show a member as the author of a comment (it is stored empty). `removeWebmentionAnnotations()` (what a webmention leaves out that its source sent before, and a 410) removes the annotations whose `webmention_source` is the source (those with none, whose `permalink` is the source), never one made here and never another source's, and a repeated webmention from the same source updates its own. Before this rule a remote page could declare the address of an existing annotation (a member's, or another page's webmention) and overwrite its words, declare an address in the key format, or name a member of this site as the author; records stored that way before are
  unmarked, look locally made by `permalink === key`, and may name any member: all they allow is that the member named deletes that forged annotation (the post's editor could always). The author's removal saves the post with override as an annotation-only change (`saveAnnotations()`: `updated` fires with `annotations_only` and sends no ActivityPub `Update`), as an editor's delete does.
  `Tests/Characterisation/WebmentionAnnotationKeysTest` sends real webmentions through the endpoint over HTTP (the source is a page the site fetches from a public address that the test environment answers from the site itself) and asks what members can do afterwards over HTTP.
- Passwords: `Idno\Security\Passwords` (a public container service in a scanned directory, `Idno/Security/`; it needs nothing of the legacy
  application and is built with `new Passwords($cost = 12)` in a unit test) makes and checks the hashes on `symfony/password-hasher`.
  `hash()` and `verify()` trim the password (the forms trim it too); `hash()` throws `\InvalidArgumentException` for an empty or
  over-4096-byte password. New hashes are bcrypt from Symfony's `NativePasswordHasher` at cost 12 (what PHP's `password_hash()` always used
  here: Symfony's own default of 13 would rehash every hash for nothing), which pre-hashes a password longer than 72 bytes or holding a NUL
  byte, so every byte counts. Hashes PHP made directly from such a password do not verify that way, so a typed password of more than 72 bytes
  or holding a NUL byte that the native hasher refuses is also tried with `LegacyBcryptPasswordHasher` (plain `password_verify()`; it never
  makes a hash; for a typed password of at most 72 bytes with no NUL the native check IS `password_verify()`, so the second check is skipped
  and a wrong password costs one bcrypt). Both are `$2y$` hashes that the hash alone does not tell apart, so Symfony's
  `MigratingPasswordHasher` (which decides from `needsRehash()` of the new hasher) is not used: `verifyAndRehash($hash, $plain): ?string`
  returns null for a wrong password, the same hash when it is fine, and a new hash when the cost or algorithm differs and the typed password
  is covered in full by the old hash (at most 72 bytes, no NUL). The rule for the rest: an old bcrypt hash only ever covered the first 72
  bytes of a password (and the part before a NUL byte), so when ONLY the legacy check verifies a typed password over 72 bytes or holding a NUL
  byte, the typed tail is unverified: the login succeeds and the stored hash is returned UNCHANGED, now and on every later login (a mistyped
  tail never becomes the password and locks the owner out). Such a hash stays legacy until the owner sets the password again, and the
  legacy check keeps accepting, for any bcrypt hash made before this release of a password over 72 bytes, a typed password whose first 72
  bytes are the whole stored password (so that weakness does not end by an upgrade; it needs the password already). `needsRehash($hash)` is
  the cost check alone. `User::setPassword()` and `checkPassword()` keep their return values
  (false for an empty password) and call the service (the container's, else one built with `new` where there is no container);
  `checkPassword()` stores a replacement hash with `save(true)` (the `updated` hooks of ActivityPub and Atmosphere ignore a `User`), a
  failure to store it is logged and never fails the check, and a replaced hash is not replaced again. A third-party plugin that calls
  `setPassword()` or `checkPassword()` gets all of this unchanged; one that calls `password_hash()`/`password_verify()` on `$user->password`
  itself still verifies (bcrypt), but does not upgrade. `RemoteUser::checkPassword()` is false as before. Tests: `Tests/Unit/Security/`,
  `Tests/Kernel/PasswordCompatibilityTest`.
- A member's account email address is private: no serialiser of a member (`User::jsonSerialize()`, `jsonLDSerialise()`, the structured data every profile and permalink draws, the feeds, the ActivityPub actor) includes it, for any viewer; only the account's own settings page and the administrator's Users page show it. An address a member wants public is a `mailto:` link in their profile links (`profile.url`), shown as the h-card's `u-email`. The member as structured data (`jsonLDSerialise()`: `@context`, `@type` `Person`, `name`, `image`, `url`, and `sameAs` when the profile has an address) holds the member's name, as it did on the 1.x line, and never the email address (`Tests/Common/UserJsonLdTest`). `Tests/Characterisation/AccountEmailPrivateTest`, `AccountEmailInAnnotationTest` and `IdnoPlugins/ActivityPub/Tests/ActorEmailTest` check this.
- **The site's host is the configured address's, never the request's.** `Config::host` (which names the site's `Site` record and the folder of its files) is the host of the boot `url`; `Host`, `X-Forwarded-Host` and `SERVER_NAME` (which Apache fills from `Host`) never decide it
  when the site has a `url`, and `previous_addresses` and `url` are boot configuration only. A request with a forged `Host` makes no `Site` record (`Idno::site_details()` makes one only for a site that has none) and no folder
  of files (`Tests/Characterisation/PublishedIdentifiersTest::testAForgedHostHeaderNeitherMakesASiteRecordNorAFilesFolder`). What an old address does on a moved site: a GET to an old host that still reaches the server is the page itself, drawn with the current address
  (no redirect: none is built from a request value); the files folder is decided once and stored, never from the request, and a site never adopts a folder it cannot prove is its own (one named after its address or an old one, or one that holds a file its own records attach), so a site that shares an upload directory with another never serves or writes the other's files; a failing lookup on a moved site refuses an upload instead of making a folder (`docs/agents/configuration.md`); a webmention, a Micropub update or delete and an ActivityPub activity naming an old address are resolved by `RecordResolver` as above.
- **Record identity: which of the site's records an address names** (`Idno\Identity\RecordResolver`, over the legacy application `Idno\Legacy\LegacyRecordResolver`; the only place that decides it). An address is OURS when it is on one of the site's
  addresses (`Idno\Identity\SiteAddresses`: the address the site is served at and the boot setting `previous_addresses`), in either scheme, the host as written (any letter case; `www.` is not folded away and a subdomain is another site), its
  port the site's, and, for a site served from a directory, under it (`/blog/x`, not `/blogger/x`); an address with user information, a control character or a dot segment is nobody's (`TargetHosts`). An address on any other host names NOTHING, whatever its path:
  `/view/<id>`, a permalink, `/s/<code>`, `/profile/<handle>`, `/actor/<handle>` (only while ActivityPub is on) and `/file/<id>` of another site are not our post, member or file. This replaced a regular expression that held the site's address unescaped and
  unanchored (so an address of another site that merely CONTAINED ours, or whose host differed in a dot, was taken for ours) and a comparison of the host alone. `resolve()` finds the page the way a GET of the address is routed (`LegacyRouteLookup`, which
  builds no page: a legacy page's constructor makes it the current page and installs its exception handler) and reads the record from the record store, else takes the address for a published id (`PublicIds::find()`: the stored `uuid`, byte for byte).
  The answer is the same for whoever asks, except for a post's slug and a short code: those are unique only among what one member may see (a draft and a public post can share a slug), so the resolver looks at the first twenty records with the value and takes the first the asker may read (the access-checked `Entity::getFromAll()`, the lookup `getBySlug()` and `getByShortURL()` make), and answers for the asker; a file's address is answered from the address, with no read. The CALLER then loads the record by the id it was given (`Entity::getByID()`, which checks access) and answers as it always did for a record it may not read, so an address is no oracle for what exists. The consequence of the limit of twenty: a slug or short code that matches nothing the asker may read still loads up to twenty records, and each is loaded again when the caller reads it, so a value many records share costs up to forty loads in all.
  Only an http or https value of at most 2048 bytes is looked at; anything else is null with no lookup. A request value reaches `resolve()` as text or not at all. A previous address must be one the site's owner controlled and still trusts: a lapsed domain that someone else now owns would have its links taken for this site's. `previous_addresses` is boot configuration only (`config.ini` or
  `IDNO_PREVIOUS_ADDRESSES`, one comma-separated string): it is never stored (`Config` drops it), never exported (`ArchiveExporter::SERVER_SETTINGS`) and never editable from a page, because it decides which addresses the site answers for; an entry that is
  not an absolute http or https address stops the boot (`SiteAddresses::previousFromConfig()`, called by `Kernel::boot()`). `Entity::getByURL()`, `getByShortURL()`, `isLocalAddress()` (`isLocalUUID()` is a deprecated alias), `File::getByURL()`,
  `User::getByProfileURL()`, the Like plugin, Micropub's delete (by the address `create` returned) and ActivityPub's `resolveLocalUser()`, QuoteRequest and quote stamp use it. `object/getbyurl` still fires when nothing matched, for the `url` and `canonical`
  fields and for a plugin's listener; the core listener no longer guesses a slug from the last part of the address. Pinned by `Tests/Kernel/Identity/RecordResolverTest` and `Tests/Unit/Identity/SiteAddressesTest`.
- A value a request supplied reaches a lookup as TEXT or the lookup finds nothing. PHP builds an array from `x[]=a` and `x[$gt]=a`, and a JSON body
  from an object, so `getInput()` can give a page an array where it expects text; a finder that put it in a search array would have the array read as
  operators (`$lt`, `$not`) or, when it held none, dropped from the query, removing the condition the lookup was meant to have (an invitation was
  found on its address alone; the newest member answered for `email[]=x`). Two rules close it. (1) The finders that take a value a request can supply
  answer their not-found value for anything but a non-empty string, before any query: `Entity::getByID()`, `getByUUID()` (deprecated: a record id, or an address through the resolver), `getBySlug()`,
  `getByURL()`, `getByShortURL()`, `File::getByID()`, `User::getByEmail()`, `getByHandle()`, `getByProfileURL()` and `UnfurledUrl::getBySourceURL()`, and the `Invitation` finders; a new
  finder does the same. (2) The storage layer refuses what it cannot read: a field value that is an array but not a map of `$not`, `$in`, `$lt` and
  `$gt` with operands they can use (a plain list, an empty array, an unknown key, an empty `$in`, a list where a plain value belongs; see the
  `db()` list) matches nothing, so `code[]=x`, `code[$lt]=` and `code[$not]=0` can no longer drop a lookup's condition. A request
  that sends a well-formed operator map (`code[$lt]=g`) still reaches a lookup that forgot rule 1 and is compared as such (a range or an exclusion on
  the field): rule 1, the finder's own text check, is what protects a lookup. `Tests/Common/FindersTakeTextOnlyTest` pins the finders and
  `Tests/Characterisation/ArrayInputTest` the login, registration, password request and reset pages with each text field in each shape (a page that
  fails on a value it cannot read answers a server error, which refuses the request too; the test lists them: the registration page is no longer among them). Never pass a request's value as a
  search array's value without it being text. A page reads a field it means as one text with `Page::getTextInput($name, $default = '')` (`Idno\Core\Input::text()`: the string or number the request sent, else the default),
  so an array is an empty field and a validation message (the registration page and the Users page do; the login page is a controller that does the same). `Idno\Entities\Invitation` is a credential, not content: its access is `INVITATION` (no access group
  matches), `canRead()` and `canEdit()` are true for administrators only (so `/view/<id>` is a missing page for everyone else), `jsonSerialize()`
  is empty, and its finders run through `Invitation::unrestricted()` (the registration page, which a visitor uses, reaches them through `Invitation::check()`), and an invitation stored by an earlier Idno with the access of any post becomes an administrators' one the first time `allForEmail()` or `Invitation::all()` reads it (a finder called directly, in code that does not call `canRead()`, may return it until then; the home stream no longer lists it, because a request may ask it for registered content types only (`LegacyHomeStream::types()`: any other class is dropped, as a friendly name that names no type adds none). An invitation has published status and empty search text, so before that rule a wildcard search (`q=%`) with `types[]` naming its class listed it). An invitation has no title, description or address, and is never federated; the administrators' `remove_invitation` removes an `Invitation` only. `Invitation::validate()` (and `getByEmailAndCode()`)
  require a string email and code, read every invitation for the address and compare each code with `hash_equals()`; the code is never a condition of
  the lookup. Pinned by `Tests/Characterisation/InvitationAccessTest`.
- Invitations and registration (`Idno\Entities\Invitation`, `Idno\Http\Controller\Account\RegistrationPages`, `Idno\Http\Controller\UsersController`). An invitation lets the person at ONE address create an account, once, until it expires.
  - What it holds: `email` (stored lower case; the finders also look the address up as typed, for records an earlier Idno made), `code` (64 hex characters from `random_bytes()`; shorter codes already issued stay valid), `role`
    (`Invitation::ROLE_MEMBER` or `ROLE_ADMIN`; anything stored that is not `admin`, an invitation with no role included, is a member's), `expires` (a time; with none, `created` plus the lifetime, so an invitation made before invitations
    expired lasts the lifetime from the day it was made: on an upgraded site the old ones read as expired and an administrator's "Send again" renews them, with a new code), and the inviter (`inviter_name`, `invited_by` (the inviter's record id; an invitation made before holds the public id), `inviter_email`), `last_sent` and `send_failed`.
    The lifetime is `Invitation::LIFETIME_DAYS` (14) unless the stored setting `invitation_lifetime_days` is a positive number. The code is a credential: it is in the link and in the administrators' list only, never in a page
    variable (the registration page draws its body on a copy of the page's template, as the admin email page does, so `?_t=json` shows none), a JSON form of an invitation is empty, and the link is made on the configured `url`
    (`Invitation::getLink()`).
  - Who becomes an administrator: ONLY a registration on an invitation that is stored as an administrator's, was made by an administrator, and whose sender is still an administrator (`Invitation::makesAnAdministrator()`). The role is
    stored by `LegacyMembers::invite()`, which is behind the administrator gate of the Users page and the form token and refuses an administrator invitation unless `confirm_admin` is ticked (checked on the server); `LegacyRegistrations::create()` reads it from the stored
    record (`consume()` reads the record again and takes the role of the record as that read finds it, just before the claim: on MySQL the read is a snapshot, so a downgrade made in the milliseconds between the read and the claim is not seen). No field of the request sets it (`role`, `admin`, `is_admin`, `invitation_role` posted to the registration make a member), and an open site, a
    member's invitation, an invitation with no role and an invitation whose sender lost their rights make a member. The account takes the invitation's address, not the form's. Pinned by `Tests/Characterisation/InvitationRegistrationTest`.
  - What the registration page answers (`RegistrationPages::admission()`): a signed-in member is sent home with a message, for the form and the POST (nothing is registered while signed in); a site with no user is sent home (nobody registers); a code that is present is
    ALWAYS checked, also on a site open to everybody, because it may make an administrator (a code that is no invitation, has expired or is used is refused, not ignored); on a closed site, or with a code, `canAddUsers()` is asked for the form AND the POST (the
    user limit applies to both); a closed site with no code is `closed` (a PRIVATE site, `walled_garden`, is closed whatever `open_registration` says: `LegacyRegistrations::isOpen()`, which the form and the POST both ask; the login page's Register link and ActivityPub's `openRegistrations` follow it; `InvitationRegistrationTest`); otherwise `Invitation::check()` says `''`, `expired` or `invalid` (a wrong code, a used one, a withdrawn one and an unknown address are all `invalid`, so only the holder of a right code
    learns anything about an address). A refusal is the page `account/register/refused` (status 403; headings for `expired`, `closed` and `invalid`), drawn in the site's own shell with the session's messages, with `Referrer-Policy: no-referrer` (the link carries the
    code in its query); the answer is the page's own (a controller returns its Response: nothing adds a redirect to what was drawn). A POST whose form is wrong (a blocked address, an address or handle taken, a bad handle or password, a listener's veto) is NOT a redirect to the Referer: the form is drawn again,
    status 400, with the name, handle, email and code kept (never a password) and the invitation unused. Every text field is read as text (a string or a number, else empty), so a field sent as an array is
    an empty one and a validation message, never a 500.
  - Used exactly once, and with the account (`LegacyRegistrations::create()`): inside ONE database transaction (`DataConcierge::atomically()`, the shared connection) the invitation is CLAIMED (`Invitation::consume()`: the record is read again, its code and
    expiry checked, then `DataConcierge::claimRecord()` = `RecordStore::claim()`, one conditional `DELETE ... WHERE id = ?` whose affected rows decide which caller won), the `site/newuser` event fires and the account is saved; when the claim is lost
    (`used`: somebody else used the invitation first, or it was withdrawn) or the account cannot be saved, the transaction is undone and no account exists and the invitation is as it was; an exception undoes it too. So an invitation is never spent without an
    account, and an account is never made on an invitation another registration claimed (of two registrations sent together, one makes the account and the other gets the refusal). Claiming first, inside the transaction, and not saving the account first and
    deleting it when the claim is lost, means a second account never exists, not even for a moment. A backend a plugin supplies (`database` naming a class) cannot make the claim and the save atomic: `DataConcierge` falls back to reading and then deleting,
    which can tell two callers at once yes (Known limits). On SQLite the outermost transaction takes the write lock first (`SqliteDialect::TAKE_THE_WRITE_LOCK`, a statement that locks and changes nothing: the equivalent of `BEGIN IMMEDIATE`, which DBAL's nesting cannot ask for), so a registration waits for another
    writer up to the busy timeout; a transaction that read first would fail at once, unwaited, when another connection committed in between. A lock or deadlock that cannot be got is NEVER taken for a lost claim: `RecordStore::claim()` throws it (a `RetryableException`),
    `DataConcierge` turns it into `Idno\Exceptions\DatabaseBusyException`, and the registration answers 503 with the form drawn again ("please try again", `Retry-After`) and the invitation untouched. A listener of `site/newuser` or of the account's `save` runs INSIDE the transaction: on SQLite a slow one
    holds the whole database's write lock (other writers wait up to the busy timeout), on MySQL a row lock. Pinned by `RecordStoreContract::testOfTwoClaimsOfOneRecordExactlyOneWins` (every binding), `SqliteConcurrencyTest` (a busy claim is thrown), `InvitationRegistrationTest::testOneLinkUsedTwiceMakesOneAccount` (sequential and four at once) and
    `RegistrationWhileTheDatabaseIsBusyTest` (a writer holding the lock: the registration waits and works, or asks to try again; a claim lost after the re-read, and an account that cannot be saved, leave the invitation usable).
  - The Users page (`/admin/users`, `UsersController` over `Members`): "Invite people" takes addresses (`Invitation::parseAddresses()`: spaces, commas, semicolons, `Name <address>`; at most `MAX_PER_BATCH` (50), the rest refused whole), makes ONE invitation per address (inviting again renews
    the one there is and takes the role asked for now; a DIFFERENT role is a new code (`Invitation::setRole()`), so a member link already sent never becomes an administrator link and stops working, while the same role keeps the link), skips an address that is blocked or already a member (and says so), makes the invitation even when its mail cannot be sent (the list shows "email not sent" and the link to copy; `Invitation::send()` keeps
    `Email::explanation()` in `$sendError`); "Send again" renews (a new code only when it had expired) and re-checks the blocked list, the members and the user limit (`canAddUsers()`), as the form does; "Withdraw" deletes it. Pinned by `Tests/Characterisation/AdminUsersInvitationsTest`.
  - Deleting an account is a job in two stages, and the account is CLOSED before anything is removed (`User::delete()`; pinned by `Tests/Characterisation/AccountDeletionTest`, `ClosedAccountTest`, `AccountDeletionAfterResponseTest` and `Tests/Queue/AccountDeletionQueuedTest`).
    STAGE 1, `User::close()`, in the administrator's request, ONE save: the stored field `account_closed` (a time) marks the account, its password hash becomes a real bcrypt hash of a random value (a login to it costs what a wrong password costs and gets the same answer), `password_generation` changes (so every browser session of it ends: the
    mechanism "a change of password ends the user's other sessions" below), its API key, password recovery code and every IndieAuth code and token are removed, its record id is added to the stored set of closed accounts (`AccountRegistry`, setting `closed_account_ids`; `closed_accounts` holds the public ids beside it, for the way back to 1.x, and nothing reads it: written BEFORE the account is saved, against a fresh read of the settings, and a failure to write it fails the close with nothing changed; every `close()` and every web-request `removeAccount()` (Continue too) asserts it again from a fresh read, so a whole-settings save from a stale copy that dropped it is put right at the next run (a queue worker re-asserts from its own copy of the settings, which can be an hour old, so an account stuck at 'refused' whose id a stale save dropped has its posts listed until an administrator presses Continue); every write of the set, and a full set before `delete()` refuses, drops the ids that have no account record, so a stale entry heals itself and can never hold the set at the bound; at most `AccountRegistry::MAX_CLOSED` (500) accounts can be closed at once, beyond which `delete()` refuses with a message: the exclusion every visitor's query carries stays inside the databases' placeholder limits), and the event `account/closed` is triggered once (a failing listener never
    undoes the closing). `User::isClosed()` is THE one question: `Session::logUserOn()`, `refreshSessionUser()` (the road of a signed request, a bearer token, a plugin's `user/auth/request` and a queued event's run-as user) and `refreshCurrentSessionuser()` (a browser session) refuse a closed account, `tryAuthUser()` does not look at its
    signature, `getAPIkey()` answers '' and makes no key, the password reset sends it no code, `countAdministrators()` does not count it, `Invitation::makesAnAdministrator()` is false for an inviter that is closed, and `whyNotRemovableBy()` lets its deletion go on (it passed the check when it was closed). The handle and the email stay taken until the job ends.
    WHAT A CLOSED ACCOUNT'S OWNER-SIDE DATA LOOKS LIKE TO OTHERS. THE GUARANTEE IS ONE PLACE: `EntityRepository` (so every legacy finder through `db()`, the home page, `/content/*`, the feeds, tags, search, a profile's stream, the ActivityPub outbox) leaves the records whose `owner` is in the stored set out of `find()` AND `count()` for everyone but an administrator (and, for `find()` only, code that
    ignores access: `count()` never ignored access) (`AccessContext::closedOwners()`, read from the settings: no statement; the exclusion is added after the caller's criteria, so a caller's own `owner` condition cannot lift it) EXCEPT records of the classes the site keeps (`AccessContext::siteContentClasses()` = `AccountContent::classes()`, which also names the loaded subclasses of the kept classes: a static page an administrator wrote stays listed and readable). `User::canRead()` is false for everyone but an administrator,
    A member banned on Idno 1.x (`User::isBanned()`, the stored `banned`) is refused wherever a closed account is refused for a credential: `Session::logUserOn()`, `refreshSessionUser()`, the session restore and the API key lookup, `LegacySignIn::mayLogOn()`, a password reset (`LegacyPasswordResets`), and IndiePub's codes, tokens, API key and signed requests. Bans and takedowns are in "Bans and takedowns" below.
    `Entity::canRead()` is false for the posts of a closed owner (`AccountRegistry::isClosed()` = the stored set, `User::isClosedId()` for an id; no cache is involved, so the answer is the same on every host name and with the cache disabled) except kept classes, the profile page (`LegacyProfiles::byHandle()`) is missing to everyone but an administrator, the ActivityPub actor, inbox, outbox, followers and following pages answer 410, Webfinger finds nothing, the @-mention search (`LegacyMentionCandidates`) does not list it, and the site never signs its own outbound ActivityPub fetches with it (`RemoteActor::getSigningUser()` takes the newest account that is not closed); the administrator API key Micropub accepts as a token is the first administrator's who is not closed.
    A kept class's records also stay readable after the account is deleted; the id leaves the set when the record is deleted.
    Every stored reference is a record id (owner, access, group members, follows, ActivityPub followers, invitations, WebSub, likes, attached files, queued work, sessions), and no reader accepts a public id in its place: a value that is not an id grants nothing and matches nothing (`Tests/Characterisation/AccessByIdentityTest` seeds raw stored values to pin this). A closing names the account by its id (`AccountRegistry::markClosed($id)`); the set is `closed_account_ids` (`AccountRegistry::closedIds()`, `closedOwners()`), and `closed_accounts` (public ids) is written for the way back to 1.x and read for no decision. `Entity::refersTo()` is an exact `_id` comparison. `Tests/Kernel/IdentityReferenceGuardTest` fails when code outside its short, reasoned allow-list reads or compares a public id.
    STAGE 2, the content, entity by entity, by a job that can stop and be resumed. With the asynchronous queue `delete()` queues the event `account/remove` (`User::REMOVE_EVENT`, `['account_id' => ...]`, an event Idno 1.x queued holds the public id under `uuid`, and `LegacyQueueDrain` renames it to `account_id` when it moves the event; it runs as NOBODY: `enqueue($queue, $event, $data, false)`; the listener is registered by `User::registerEvents()`, which every entry point boots, so the worker has it; it queues itself again ONLY when the run removed rows ('time'),
    logs and stops when nothing could be removed ('refused'), does nothing for an account that is gone or not closed or while another job holds the claim ('busy')). With the synchronous queue the job runs in the request for a bounded time (the setting `account_removal_seconds`, else 60% of `max_execution_time`, else half a minute) and the rest is done AFTER THE RESPONSE
    (`AfterResponse::later()`: a controller page's terminate, or a shutdown function that closes the connection first, with no time limit, repeating `removeAccount()` while it answers 'time', which it does only after removing rows); from the command line (a test's tearDown, a console command) the whole job is done in `delete()`. The Users page row shows an account being deleted as "Being deleted" with "Continue deleting" (the same
    `delete` action), as a fallback (a killed worker's message is never redelivered: the account stays closed until an administrator continues it). `removeAccount()` returns 'removed', 'time', 'refused' or 'busy' and `deleteContent()` 'done', 'time' or 'refused'. ONE JOB RUNS AT A TIME: `removeAccount()` takes a claim on the stored state (`account_removing_until`, five minutes, and `account_removing_by`, a token read back after it is written); a stale claim is taken over.
    WHAT THE ACCOUNT OWNS is every RAW RECORD of the collections `entities` and `reader` whose `owner` is its record id (read from the `RecordStore`, which says [] for none and throws for a failure, never the entity finders, which drop a record whose class cannot be loaded) EXCEPT the site's own content: ONE list, `Idno\Core\AccountContent`
    (`keeps($record)`: `AccessGroup`, `Invitation`, `UnfurledUrl`, `AsynchronousQueuedEvent`, `GenericDataItem`, `RemoteUser`, `RemoteObject`, `User` (another account is never content, whatever its `owner`), the StaticPages plugin's `StaticPage` named by its string, and any class a plugin registers with `AccountContent::keep()` from its
    `registerEventHooks()`, subclasses included; `classes()` lists the names); they stay as they are, owner unchanged (an `Invitation` too, until the step below removes the ones the account sent). A record that is not kept is content, a record whose class no longer exists included. An entity that can be built is deleted through its own `delete()` (so its hooks run and its stored files go: `Entity::deleteStoredFiles()` deletes `getAttachedFileIDs()`, a photo's thumbnails too; `User::deleteData()` deletes the avatar); a
    record that cannot be built is deleted as a record with the files its document's `attachments` name. PROGRESS IS ROWS GONE: after each delete the record is read again by id, and a record still there (a listener refused, a `delete()` that said yes and left the row) is refused and not tried again in the call. The time is checked per ENTITY (at least one is removed for each call) and `ignore_user_abort(true)` holds.
    The ACCOUNT RECORD is deleted last, only when a COUNT of what it still owns equals what the pass walked past on purpose; a store that cannot be read ends the call ('refused' when nothing was removed) and is never "nothing left". A REFUSAL IS TRACED: one warning for each class with the count and a few ids (never content), and `account_removal` on the user (`classes`, `at`, `reason`) which the Users row shows with what to do.
    WHAT ONLY POINTED AT THE ACCOUNT goes before the record does (`User::removeReferences()`, once the content is gone; each step is idempotent, and one that fails is logged by class and does not keep the account): its id in the `read`, `write` and `admin` lists of other members' access groups (the group, its owner and its other members stay), and the `Invitation` records it owns or sent (`owner`, `invited_by`: a credential with nobody to answer for it). Its entry in other members' `following` is taken out AFTER the account record is gone, by a job of its own (`User::forgetFromFollowLists()`, so a large site's removal never waits for a scan of every member): with the asynchronous queue the event `account/forget` (a worker; it pages by `created` then `_id`, never by offset, goes on as a new event from where its time budget ended; it does nothing while the account record still exists, so a stray or repeated event strips no one; a member whose list cannot be saved does not stop the members after them, and the call raises after its pages so the queue retries it; a record with no usable `created` counts as the oldest and a place that does not move on ends the walk), from the command line at once, otherwise after the response within `User::INLINE_FORGET_SECONDS` in all (`forgetFromFollowListsWithin()`; it stops and logs once when the time is up); where nothing retries it (the synchronous queue) a failure is logged once, and the dead entry names no one. Safe to run twice. A FOLLOWING group the removed member owned stays (it is kept content) and still lists the people that member followed. No other member's POST is ever read for this or changed: a like or reply the member left on another member's post lives inside that post (`annotations`, found only by reading every post) and stays on it, drawn under the name it was made with. Follows between two other members are not touched. `Tests/Common/AccountRemovalReferencesTest`. Uploads that were never attached to a post cannot be found: the file store records no uploader, so they stay (a file that no post names is served to anyone who has its address: see Known limits).
    When the account is gone its id leaves the closed set and its handle is RESERVED (below).
    QUIET: while the job runs (`AccountContent::whileRemoving()`) `Idno::announcementsSuppressed()` is true (it is also true during an import: `importInProgress()` stays as it was): no webmention, WebSub ping, ActivityPub per-post activity, PDS sync or syndication is made for what is removed, and a plugin's `delete` and `deleted` listeners still run for each entity (they should ask `announcementsSuppressed()` before telling anyone).
    OTHER SERVERS are told ONCE, when the account is closed: with the ActivityPub plugin, `Delivery::announceActorDeleted()` builds ONE `Delete` whose object is the actor (`ActivityBuilder::buildActorDelete()`; its `id` is unique to each deletion), SIGNS it for each inbox with the account's key in the request, queues each signed body as the event
    `activitypub/deliver-signed` and only THEN removes the account's follower records (`ActivityPubFollower::removeForUser()`: they are kept when a queue write fails, and nothing sends the Delete again; with the synchronous queue a delivery that fails still counts as handed over, because the enqueue answered) (the inbox, the body and the signed headers, run as nobody: the worker needs neither the account nor its key; with the synchronous queue the hand-over is made after the response, by `AfterResponse::later()`, which runs once from the kernel's terminate or, when the request never reaches it (a legacy page writes its answer and exits), from a shutdown function). A signature is dated when it is made and the servers accept twelve hours. No Delete per post is sent. An account with no key or no followers sends nothing. What other servers do with a `Delete` of an actor is theirs.
    EVENTS QUEUED AS THE MEMBER BEFORE THE CLOSE are dropped when they run, with one log line (`LegacyUserContext::runAs()` returns null for a closed account, and for one whose handle is reserved: a deleted account), not thrown into the failure transport; an id that never existed still throws.
    HANDLES OF DELETED ACCOUNTS ARE RESERVED: when the account record is deleted its handle becomes a `Idno\Entities\ReservedHandle` (alias `reserved_handle`, in the `entities` collection, found by its `handle` field, which holds the NORMALISED handle: trimmed, lower case, accents, compatibility forms and `ß` folded, `AccountRegistry::normaliseHandle()`; it declares the index `User` already declares on `handle`, so no index or migration is created;
    `account_id` and `display` are not indexed; `account_id` is the record id the account had, written in the same save, so work queued as the account is dropped; `hasDeletedAccount()` asks `account_id`. A handle reserved by an earlier 2.0 build also holds `account_uuid`, which nothing reads). It is for administrators only (access value `RESERVED_HANDLE`, `canRead()` administrators, serialises to nothing, in no listing or feed), it is on `AccountContent`'s kept list (the administrator whose session made it must not take it with them), and it is looked up ONLY when an account is created or renamed (the registration page's service, `RegistrationPages`, via `LegacyRegistrations`, the installer's
    administrator step `LegacyFirstAdministrator::problems()`, `User::setHandle()`), when a queued event's run-as user is missing (`isDeletedAccount()`), and on the Users page, which pages the list (`reserved_offset`, 25 a page). A reserved handle is "taken" (the ordinary answer) until an administrator gives it back with the Users page's `release_handle` action (a form token and an administrator's session). That keeps a newcomer from being taken for the old
    ActivityPub actor. An annotation is tied to its author by the stored `owner_url` (the profile address, built from the handle) and `made_here`, and `Entity::authoredAnnotationKey()` also requires the annotation's stored `time` not to be earlier than the account's `created`: a newcomer on a RELEASED handle is not the author of the old member's annotations (an imported comment dated before its member's account loses authorship).
  - Safeguards: an administrator cannot take away their own rights, delete their own account, or demote or delete the last administrator (`User::whyNotRemovableBy()`, asked for `remove_rights` and `delete` on the Users page, by `Page::mayDeleteRequestedEntity()` (`/delete/<id>` and the plugins' delete pages) and by the permalink's DELETE (`PermalinkController`'s DELETE, through `Permalinks::refusesToDeleteAccount()`), with one message (`User::explainWhyNotRemovable()`); the count is
    `User::countAdministrators()`, the one place that does not count an administrator whose account is closed). They hold on every page that deletes an account; the others (the console, code of a plugin that calls `User::delete()` itself) are not
    asked, and the check and the act are two steps, so two administrators who demote each other at the same moment can leave none (Known limits). Nothing asks an administrator for their password to invite administrators or to give rights (`add_rights` has only the form token).
- Logging in (`Idno\Http\Controller\Session\SessionPages::signIn()`). ONE failure message for an unknown login name and a wrong password: "Oops! That
  username or password isn't right. Please try again." (JSON login too); the legacy events still fire as before (`login/failure`,
  `login/failure/nouser`). For a login name nobody has, `Passwords::spendVerification()` does one bcrypt against a fixed cost-12
  hash of nobody's password (an empty password costs nothing, as for a member), so an unknown name costs what a wrong password costs
  and the time does not tell them apart (the remaining difference is a database lookup by email after the one by handle, which a
  member found by handle does not make: not hidden).
- Login throttling: `Idno\Security\LoginThrottle` (a public container service, built when first fetched; `LoginAttempts` takes it as a
  service closure; it takes a key string and nothing of the request) on `symfony/rate-limiter`'s FIXED WINDOW policy with
  `CacheStorage` over the site's ONE cache pool (`Psr\Cache\CacheItemPoolInterface`; see "The cache" (docs/agents/cache.md)): 5 attempts (`LIMIT`) per 300
  seconds (`WINDOW_SECONDS`) for each ACCOUNT. `SessionPages::signIn()` resolves the name typed FIRST (handle, then email: the
  database's own comparison, which on MySQL and MariaDB ignores case and accents, so `bén` and `BEN` are one handle) and counts
  under `LoginThrottle::keyForAccount($id)` (the member's record id; the key changed when sessions began to hold ids, so counts from before lapse): the handle and the email address of one account share a count, however they are
  spelled. A name no account has is counted under `keyForUnknownName($name)`: trimmed, NFKC-normalised (when `Normalizer` exists)
  and lower-cased with `mb_strtolower`. Keys are SHA-256 hashes (a name is never a cache key or file name). Accepted: because the count
  is for the account, someone can learn that a name exists by trying spellings (handles are public on profiles anyway). It is NOT per
  address: a client's address is not dependable (the setting `trusted_proxies` only decides whether `X-Forwarded-Proto` and `-Port` are believed,
  never a forwarded client address), so behind a reverse proxy a count per address would be one count for every client.
  `attempt($key)` RESERVES one attempt before the password is checked (so N parallel requests cannot get N guesses while the first
  is still in bcrypt) and is false when the window is full: that attempt is refused BEFORE the password is looked at, even a right
  one, with the same redirect as a failure and the message "Too many failed sign-in attempts ... Please wait a few minutes"; a
  successful login calls `reset()`, and so does a password reset (`PasswordResetPages::reset()` calls `LoginAttempts::reset()` with the account's key: a member who was locked out can sign in at once). The window opens
  at the first attempt and its count is forgotten 300 seconds later; a refused attempt is not counted. Someone who knows a login
  name can therefore keep that account locked by repeating failures every five minutes; the member waits five minutes or resets
  the password. No lock is given to the limiter (a lock would need a store of its own), so concurrent cache writes can lose
  a few increments and a burst can get a few more than five attempts through. The limiter reads the real clock (it has no clock seam:
  `Tests/Unit/Security/LoginThrottleTest` moves the pool's clock, which decides when a window's state is forgotten, with a
  `MockClock` on an `ArrayAdapter`). With the cache disabled (a `NullAdapter`) nothing is stored and nothing is refused; a throttle
  that cannot be built or fails never refuses a login (one warning). The pool is pruned about once in every 300 attempts when it
  can be (`PruneableInterface`; an injectable random seam), so the entries of names never tried again do not pile up. An operator
  clears every count by deleting the pool directory (`cachepath`, else `<cache base>/pool`). Two installs with the same host name on
  one cache base share counts (see "The cache" (docs/agents/cache.md)). Every `PrivateSiteTestCase` site has a `cachepath` of its own (`IDNO_CACHEPATH`, in its
  temporary directory): the pool's namespace is the host WITHOUT the port, so sites on one loopback address would otherwise share their
  counts. Tests: `Tests/Unit/Security/LoginThrottleTest`, `Tests/Characterisation/LoginThrottlingTest`.
  The login page's rule for using it is `Idno\Security\LoginAttempts` (a public container service over the throttle as a service closure
  and the site's logger as one; `Login::throttleAttempt()` and `throttleReset()` are deprecated delegates to it): `attempt($key)` is true when
  the throttle cannot be built or throws (one warning `The login throttle is unavailable: <class>` a process, an exception from the attempt
  included), and `reset($key)` logs `The count of failed logins could not be reset: <class>` and never throws. Tests:
  `Tests/Unit/Security/LoginAttemptsTest`.
- Account settings (`Idno\Http\Controller\Account\AccountPages::saveSettings()`, over `MemberSettings`) ask for the member's CURRENT password (`current_password`) whenever the email address
  submitted differs from the stored one (in more than letter case) or a new password is given: it is checked with `checkPassword()` under the same throttle key as a
  login for the account (an attempt is reserved; a wrong one is a failed attempt and says the current password isn't right; the right one
  resets the count), and when it is not right NOTHING is changed (the name too). The email address is compared with the stored one without regard to letter case, so retyping one's own address in other letters changes nothing and asks for no password. A request that changes neither needs no password. The form
  labels it and has `autocomplete="current-password"` (the new password `new-password`). A stolen session therefore cannot take the account
  over. Tests: `Tests/Characterisation/AccountSettingsCurrentPasswordTest`.
- The password reset (`/account/password` asks for a link, `/account/password/reset` sets the password; both are served by `Idno\Http\Controller\PasswordResetController` and `Account\PasswordResetPages`, see "THE PASSWORD-RESET PAGES" (docs/agents/pages/session-and-registration.md); public on a private site, closed to a signed-in member: the service sends them home with a message). The request page
  answers every address alike (the redirect to `?sent=true`) and sends NO code and NO mail to an unknown address, an address on the site's blocked list (`Config::emailIsBlocked()` of the member's stored address) or an account
  that is being deleted; it warns every visitor, on the request page and the one after it, when the site has no mail service (`Email::isConfigured()`: `account/password/nomail`, a notice that says nothing about any account). The
  code is 128 random bits valid for three hours, and ONLY ITS SHA-256 is stored (`User::addPasswordRecoveryCode()` returns the code to mail and stores `hashPasswordRecoveryCode()`; `passwordRecoveryCodeMatches()` compares with
  `hash_equals()`; a code issued before the hash existed stops working and the member asks again). The reset judges the CODE FIRST (`memberFor()`: an address that is no member's, a closed account, a blocked address, a wrong, a used and an expired
  code are ONE refusal, a redirect to the request page with one message, whatever was typed as passwords), then the passwords: a refused password (empty, weak, too long to store (`Passwords::MAX_BYTES`, refused by `User::checkNewPasswordStrength()` for every form that sets a password), not the same twice) is the form again in the answer to the POST at status 400, with the
  address and the code in hidden fields, never the passwords, and no redirect, so the code is in no `Location`. The reset link carries the address and the code in its query (it must, from the mail), so the reset FORM's page (not the request page, which carries nothing) sends `Referrer-Policy: no-referrer`, and the form
  is drawn on a COPY of the page's template (`withVars()`): neither is a variable of the page, which a JSON request prints. All fields are read as text (`PageContext::text()`, which every controller of the sign-in, registration and reset pages uses): an array is an empty field, a validation answer, never a 500. A good
  reset sets the password (which ends every session of the account), clears the recovery code and the account's login-throttle count, signs nobody in, and sends the visitor to the SIGN-IN page (the home page of a private site would refuse them)
  with "Your password was changed. Sign in with your new password." The form pages (and the request page) are drawn in the site's own shell through `PageRenderer::pageInExactShell()`: the `default` type skips the settings shell of an address under `/account/`, every other type is chosen as for any page, so a JSONP request is still the HTML settings page and never a script; a refused password is the 400 form in every type, a script's request and `?_t=json` included. Redirects use the site's display address. Tests: `Tests/Characterisation/PasswordResetTest`
  and `PasswordResetFlowTest`.
- A change of password ends the user's OTHER sessions. `User::setPassword()` (a real change) writes a random `password_generation`
  marker on the user; `Session::logUserOn()` and `refreshSessionUser()` (whenever it puts a different user's id into the session: a plugin's
  login) store in `$_SESSION['password_fingerprint']` the SHA-256 of that marker (nothing of
  the password or its hash is in the session); where the browser session's user is loaded (`Session::refreshCurrentSessionuser()`, once
  per request, from the user already loaded: no database statement is added, pinned by `UpgradeEndToEndTest::testTheHomepageStatementsArePinned`)
  the fingerprint is compared with the user's current marker and a mismatch logs the session off as a logout does (`logUserOff()`) and starts
  a fresh session as logout does (`startNewSession()`: a new id, no user, a new form token, the `secure` marker) with the message "Your
  password was changed, so you have been signed out here. Please sign in again." (the blocked-email logoff next to it starts a fresh session too,
  with no message). The marker is NOT the hash: `checkPassword()` replaces a hash of the same password at login (a cost
  upgrade) and leaves the marker alone, so that never ends another session. A save of a `User` writes `password` and the marker ONLY when
  `setPassword()` or `setPasswordHash()` or the hash upgrade changed them ON THAT OBJECT (private flags); otherwise an existing user takes both
  from the stored record just before it is written (one read per user save, never per request; a new user has no record), because `Entity::save()`
  writes the whole document and a `User` loaded before another request changed the password (a profile form) would write the old hash and marker
  back. So code that writes `$user->password` directly (not through `setPassword()` or `setPasswordHash($hash)`, which stores a ready hash and writes no
  marker) ends no sessions and is not stored by a save; the session's `save` listener stamps the new fingerprint only for a save
  that carried a password change (`hasUnsavedPasswordChange()`), so a stale object's save does not keep its session alive. Adoption:
  a session with no fingerprint (made before this release) is given the current one and stays ONLY when the user has no marker (no
  real change since markers began); when the user has a marker a session that cannot say it came after the change is logged off. The
  session that changes the password takes the new fingerprint in the same request and stays logged in; a user who has never
  changed their password since the marker was introduced has none (the fingerprint of an empty marker), so every session stays valid
  until the first real change; a password reset ends every session of the user (`PasswordResetPages::reset()` changes the password through `PasswordResets::changePassword()`, which is `User::setPassword()`; the reset does not log anybody on). Stateless (API)
  requests have no session fingerprint and are unaffected (the API key is the credential, and changing the password does not change
  it); the queue worker and `logUserOn()` in a test work as before. Tests: `Tests/Characterisation/PasswordChangeEndsOtherSessionsTest`,
  `Tests/Kernel/UserPasswordSaveTest`.
- Logging out (`SessionPages::logout()`, form token required, POST only: any other method is the 404 page): the redirect goes through `RedirectTarget::sanitize()`
  (the `Referer`, same-origin only, else the site's home page). `logUserOff()` destroys the session, then `Session::startNewSession()`
  begins another (a new id, nothing of the old session's data, user or form token: the token is replaced and the session seeded
  again) and the "You've signed out" message is added to THAT session, so the page the visitor lands on shows it once. A logout by a
  signed (API) request adds no message (it could land in a browser session the request carried). The answer
  sets the new session's cookie, which PHP uses in place of the expiring cookie `logUserOff()` sent (same name and attributes), and
  the old id is dead. Tests: `LoginFlowTest`.
- Redirect targets taken from user input must go through
  `\Idno\Http\RedirectTarget::sanitize($url, $siteUrl)` (same-origin only; a static helper with no legacy dependency, the rule
  `Login::sanitizeRedirectUrl()` held, which stays as a deprecated delegate for third-party plugins). Any address with user information in
  front of the host (`https://user@site.example/`) is refused (the site's address is answered). An `http://` address of the site's own host is made `https://`
  (port, path, query and fragment kept) when the site is https, judged by EITHER the configured `url` (the optional third argument `$configuredUrl`) OR the site's address as the request sees
  it (`getDisplayURL()`, the second argument, follows the request: `Page::isSSL()`); an `https://` address is never made http. `Page::currentUrl()` builds from the configured `url`, so IndieAuth's return address is
  http on a site reached over https, which the rule makes https: pinned in `Tests/Unit/Http/RedirectTargetTest` and over HTTP by `Tests/Characterisation/IndieAuthSignInOverHttpsTest`
- Error page: an exception thrown while a page is being served goes to
  `Page::exception()`, which draws `templates/default/pages/500.html.twig`. The page shows
  the exception's message, and the whole exception (message and stack trace) when `debug`
  is set in the configuration. Both are passed through `htmlspecialchars()`, because a
  message can contain text taken from the request (the template autoescapes it). So an exception message is plain text:
  HTML in it is displayed, not rendered. `Tests/Core/ErrorPageTest.php` checks this.
- Exception messages, friendly and technical: `\Idno\Core\ExceptionMessage::forVisitor()`
  decides what a visitor is told about an exception, and the error page and the JSON shells
  both call it. A message is taken to be written for the visitor, and is shown, unless the
  exception's type says it is a technical one. A technical message is logged, and shown
  only when `debug` is set; otherwise the visitor is told only that something went wrong.
  A type is technical when it implements `\Idno\Exceptions\Technical`; when it is a PHP
  error (`\Error`) or a PHP warning turned into an exception (`\ErrorException`); when it,
  or a class it extends, belongs to a PHP extension or to a library in a `vendor/`
  directory (`\PDOException`, the MongoDB driver's exceptions, Twig's errors); or when it
  was thrown by a library's code, whatever its type. A type that implements
  `\Idno\Exceptions\Friendly` is never technical. So:
  - throw `\Idno\Exceptions\TechnicalException` (it extends `\RuntimeException`) for a
    message written for whoever maintains the site: one that names classes, identifiers,
    queries or paths, or repeats what another server or a driver said;
  - throw `\Idno\Exceptions\TechnicalConfigurationException` (a `ConfigurationException`, so what catches that still catches it) for a configuration problem that names a
    file or a setting;
  - throw anything else (`\RuntimeException`, `SecurityException`,
    `ConfigurationException`) only with a message that any visitor may read. This is the
    default, so a message that should have been technical and is not marked is shown;
  - to show a message whose type would be taken as technical, throw
    `\Idno\Exceptions\FriendlyException` or implement `\Idno\Exceptions\Friendly`.

  A message written for a visitor is also translated: the throw site passes it through the site's translation (`Idno::site()->language()->_()` in a legacy class, a
  `TemplateTranslation` in a new one), so a visitor of a translated site reads it in their language. When the same text is logged, so that the log stays English,
  the exception carries the English and `forVisitor()` translates it (as for `DatabaseBusyException`). A message for the maintainer is a
  `TechnicalException`, in English, and is never translated (nor are log lines and console output). The text of an exception a page puts in a session
  message is not translated by the page: translate it where it is thrown.
  Code that catches an exception and shows its message itself is not affected, except that
  a page which puts a caught exception's message in a session message (the visitor sees
  it) passes it through `ExceptionMessage::forVisitor()` first, and escapes the result (`htmlspecialchars()`: a session message is printed as markup, so any text from a member, the request, a remote server or an exception is escaped by whoever adds the message): the admin's test mail
  and the Atmosphere pages (the AT Protocol client's exceptions are all
  `TechnicalException`s). `Tests/Core/ExceptionMessageCallSitesTest` pins the Atmosphere call sites, and `LegacyMailSettingsTest::testATestMailThatCannotBeDrawnShowsOnlyWhatAVisitorMayRead` the test mail's.
  The core classes the rule marks as technical are the timers, `Service`, entity mutation
  and `GenericDataItem`, `GetTextTranslation` and the AT Protocol client; the old
  asynchronous queue and cache classes that were marked in 1.x no longer exist (the queue
  is on Messenger, the cache is a PSR-6 pool). Messages of this branch's own
  exceptions (`FileStoreException`, the portability services, the queue) are a fixed
  vocabulary with no path, identifier or driver text, so they stay plain exceptions that a
  visitor may read; keep it so. The installation (`Idno\Install`) runs
  before the site exists and does not use the rule: its messages are its own fixed sentences
  (a failed database connection is one of `DatabaseChoice::connectionProblem()`'s, never the driver's text).
  `Tests/Core/ExceptionMessageTest.php` checks the rule.
- Error responses in JSON: for the `json` and `jsonp` template types, `Page::exception()`
  answers with the page shell (`templates/json/shell.tpl.php`,
  `templates/jsonp/shell.tpl.php`), which adds an `exception` object to the response. It
  holds a `message` only: the exception's message, or, when that is a technical one, that
  something went wrong. The exception's `class`, `file` and `line` describe the server:
  `Page::exception()` logs them, and the shells add them to the response only when `debug`
  is set in the configuration. `Tests/Core/ExceptionResponseTest.php` checks this by running
  `Tests/Core/fixtures/exception_response.php` in its own PHP process.
- JSONP is readable by other sites: a page drawn with the `jsonp` template type
  (`templates/jsonp/shell.tpl.php`) is a script that other pages can load. The session cookie is `SameSite=Lax`, so a browser sends it with a script
  request only from a page of the same site (a sibling subdomain, say), not from another site; but a script from a same-site page, or a cookie
  with another policy, is enough to be careful. The rule stays: never put a secret in the template variables
  of a page unless the template type is exactly `json`. `SessionPages::login()` gives a
  signed-in API client its API key that way (`api-token`, JSON over HTTPS only).
  `Tests/Pages/Session/LoginApiKeyTest.php` checks this. The form token is a secret too, and is never a template variable of a page
  nor a value of one (`FormToken::scrub()` in both shells; `SettingsRedactor` calls a key naming `csrf` or `xsrf` a secret, so the diagnostics
  report's `$_SESSION` has no token): `Tests/Characterisation/FormTokenNotPrintedTest` takes a session's real token from its HTML form and finds it in no JSON, JSONP,
  Markdown or diagnostics output. An `/account` or `/admin` page (with or without a trailing slash) asked for as JSONP answers the HTML settings shell with `Content-Type: text/html; charset=utf-8` and `X-Content-Type-Options: nosniff`: it is never a script.
- `FILTER_VALIDATE_URL` does not check the scheme: it accepts `javascript://...`. A plugin
  that stores an address a member typed (the Like plugin's bookmark, for example) keeps it
  only when `UrlValidator::httpUrl()` accepts it. `Tests/Core/MemberContentOutputTest.php`
  checks this for bookmarks, check-in place names and images embedded from a post's text.
- Where a post is, and who may be told: `Entity::locationFor($viewer)` is the one place that says what a viewer (a member, or `null` for a visitor who is
  not signed in, which is also what any other server is) may be told of an entity's position, place name and address: `precise`, `latitude`, `longitude`,
  `placename`, `address`, with the parts the viewer may not have empty. `location()` asks it for whoever is signed in for the request and `publicLocation()` for a
  visitor. Every form of an entity reads these and never the stored `lat`, `long`, `placename` and `address` (only the edit form does): the check-in templates
  of the `default` (Twig), `classic` and `markdown` types, `Entity::jsonSerialize()`, the RSS item, the KML shell, the JSON Feed metadata (`getMetadataForFeed()`),
  JSON-LD and the ActivityPub object. A check-in overrides `locationFor()`: while its location is protected (`Checkin::isLocationProtected()`: its author turned on
  "Protect my location for 24 hours" (`anonymity`) and it is less than 24 hours old; `PROTECTED_FOR`), a visitor gets no place name, no address, and a position
  rounded to two decimal places (about a kilometre; the same every time, where it was once a random one for each request, which enough requests averaged out), and
  `precise` is false. Members who are signed in, the owner and administrators included, see everything, as the form says. The title follows: `getTitle()` is for
  whoever is signed in ("Checked into somewhere near..." for a visitor), and `Entity::getPublicTitle()` is the title a visitor reads, whoever is signed in. Use
  `getPublicTitle()` and `publicLocation()` for anything that outlives the request or leaves the site, because that is put together while the owner is signed in:
  the slug (`Entity::save()`, `getPrettyURLTitle()`), the stored `title` (`Checkin::saveDataFromInput()`; search looks in it), the webmention text, ActivityPub
  objects, the Atmosphere document record and webhooks. So a check-in made with a protected location has an address that does not name the place; one made
  before this release keeps the address and the stored title it has (a stranger who knows its address reads the place in it, and search finds it by the place
  until the check-in is edited and saved: `docs/install/upgrade.md`). The Markdown form's `Location:` line, the map script's coordinates (numbers only, and the
  rounded ones for a visitor) and the structured data in the head follow the same rule. The administrator's archive and the owner's own export are drawn for people
  who are signed in, so they hold the place. `IdnoPlugins/Checkin/Tests/ProtectedLocationTest` checks every form over HTTP as a visitor, another member, the owner
  and an administrator, and `ProtectedLocationSentElsewhereTest` what is queued and sent while the owner is signed in, and `ProtectedLocationRuleTest` the edge of the 24 hours on both sides, the rounding and the time of the last change. A check-in's page changes when its protection ends, with no save: `Entity::lastChangedAt()` (the time a permalink's `Last-Modified` and conditional answers use; the later of `updated` and, for a check-in, the end of its protection) moves then, so a copy a client kept from inside the 24 hours is revalidated.
- RSVPs (`IdnoPlugins/Event/RSVP.php`): the text is passed through `sanitize_html()` and
  the address of the event through `UrlValidator::httpUrl()` when an RSVP is saved, and
  again where they are printed (the `entity/RSVP` templates and `RSVP::getDescription()`,
  which is HTML given to feeds), because RSVPs stored earlier are not rewritten.
  `IdnoPlugins/Event/Tests/RSVPOutputTest.php` checks this.
- IndieAuth codes and tokens (`IdnoPlugins/IndiePub`): both are 256 bits from `random_bytes()` as 64 hex
  characters (a code is prefixed with the id of the member it was issued to and a dot); never build one from
  `rand()`, `mt_rand()`, `uniqid()` or the time. Codes are issued and redeemed by `Service\Codes`: a code is accepted
  once and for `Codes::LIFETIME` (ten minutes, the most the IndieAuth specification allows), is spent even when the
  rest of the request is wrong, and only the list of the member its id names is read. Two requests that redeem the
  same code at once cannot both succeed: each must first write a record whose uuid is made from the code's SHA-256,
  and the uuid is unique in the database. Access tokens are issued, found and revoked by `Service\Tokens`. Both are
  stored as the keys of `indieauth_codes` and `indieauth_tokens` on the member, in plain text, and are matched with
  `hash_equals()` (`Codes::matchingKey()`). A token is found through an index (`Entities\IssuedToken`) that holds its
  SHA-256 and the member's record id (`user_id`), never the token; the member's own list stays the truth, so an entry is believed only
  when that open member's list holds the token, and a token taken out of the list (revoked, or emptied by
  `User::close()`) stops working at once whatever the index says. Tokens do not expire, and tokens issued by earlier
  versions (32 hex characters, and those issued before the index) remain valid. The tokens issued before the index are
  indexed by one pass over the members, which an unknown token starts: only one request at a time makes it (a record
  with a fixed uuid), it resumes where it stopped, and once it is done an unknown token costs one lookup, so no request
  can make the site read every member again. A known limit: a code's prefix names a member, and the time a refusal takes
  differs between an id that is an open member's and one that is not (the answer is the same); that tells a guesser
  only that an id is a member's. Never log a code, token, verifier or challenge.
- IndieAuth approval (`IndiePub\Http\ApproveController`): a code vouches for the member who approved and for nobody
  else. The code is issued for `$user->getIndieAuthURL()` and the redirect, `Codes::redeem()` and the token
  check (`GET /indieauth/token`) report that address, not a value stored with a code or token, so a code or token
  made earlier cannot name another member either. A posted `me` that is not empty, the member's address or the
  site's address (`Service\Clients::isAddressOfMember()`) is refused with a 403 and no code. `client_id` and `redirect_uri`
  are both required, must be plain absolute http or https addresses (no backslash, whitespace, control character,
  user or password part or fragment, because programs can disagree about which host such an address names), and
  `redirect_uri` must have `client_id`'s scheme, host and port, a missing port counting as the scheme's own
  (`Service\Clients::refusal()`), on the approval, on the page that shows it and on the account page's form that adds an app by hand: otherwise 400 (a message on the account page), no code or token, no
  redirect. The approval is an account page (`accountPage: true`): a signed API request is refused with the 403 every account page gives, because a code redeems for a long-lived token and only the member in a browser may approve one (the consent page that shows the form issues nothing and stays open to them; the token and redeem endpoints take no session). A field that is not text (`me[]=...`, a list for `code_challenge`) is refused as the same value as text would be. The redirect carries the address through `http_build_query()` and not `RedirectTarget::sanitize()`, because the address was checked against the client's own and a client is not on this site. The sign-in page applies the same `isAddressOfMember()` rule to `me` and escapes both addresses in its
  403.
  `Tests/Characterisation/IndieAuthApprovalTest` checks this.
- IndieAuth PKCE and scope: a client may send `code_challenge` with
  `code_challenge_method=S256` (`Codes::challengeError()` refuses `plain` and malformed
  challenges). The challenge is stored with the code, and `Codes::redeem()` then
  requires the matching `code_verifier`. A client that sends no challenge is still
  accepted, but a `code_verifier` for a code issued without a challenge is refused. The
  token endpoint issues no token for a code granted with an empty scope; such a code can
  only be confirmed at the authorization endpoint.
  The Micropub endpoint holds a request to the scope the member approved for the access token
  that authenticated it. `Micropub::authenticate()` remembers what is stored with the token and
  `Micropub::requireScope()` asks, in `MicropubController`, after the request is parsed and before
  anything is logged, stored, fetched or announced with the `indiepub/post/start` event, for every action
  the endpoint knows (an unknown action asks for no scope and is answered 501 or 400): creating a
  post (an annotation included) needs `create` or `post`; `update` needs `update`; `delete` and
  `undelete` need `delete` (the endpoint has neither `update` nor `undelete`, and a token with the
  scope is still answered 501 or 400); a file sent to the media endpoint needs `media`, `create` or
  `post`; a `q=` query needs any of `Micropub::MICROPUB_SCOPES` (which has `draft` too). A refusal is 403
  with Micropub's `insufficient_scope` error in JSON (`MicropubError::insufficientScope()`, with a
  `WWW-Authenticate` header). A request is NOT held to a scope when no IndieAuth token authenticated
  it (a signed API request, the first administrator's API key) or when its token was stored with no
  scope or an empty one, as earlier versions could issue: such a token does what every token did.
  A new action gets an entry in `Micropub::ACTION_SCOPES`.
  `IdnoPlugins/IndiePub/Tests/MicropubTokenScopeTest.php` checks this over HTTP.
  `IdnoPlugins/IndiePub/Tests/IndieAuthCodeAndTokenTest.php` checks this.
- A file served in parts: `Idno\Http\Controller\File\ByteRange::parse()` reads a `Range` header
  (one range of bytes: `first-last`, `first-` or `-suffix`, both positions inclusive; any
  other header is ignored and the whole file is sent; a range with no byte in the file is
  answered 416 with `Content-Range: bytes */<size>` and `Content-Length: 0`), and the answer holds exactly the bytes
  its `Content-Length` and `Content-Range` name (`FileStream::seekTo()`, then `FileStream::streamRange()`).
  `Tests/Pages/File/RangeRequestTest.php` and `Tests/Characterisation/FileServingTest` check this.
- WebSub: the callback (`WebSubCallbacks::verify()`) answers the hub's challenge, which comes from the
  request, as `text/plain` with `X-Content-Type-Options: nosniff`, so it is never run as HTML, and only for a subscription the subscriber has pending (inside its lease) and the topic the site subscribed to.
  `Tests/Pages/WebSub/CallbackTest.php` checks this.
- No Content Security Policy header is sent by the site: only the upgrade page has one (a strict per-response
  nonce policy, `UpgradePage::contentSecurityPolicy()`), and no template sends one. Output escaping, above, is what
  keeps a value from becoming markup.
- Deleting a site's data from the web: only `/admin/legacytables` (an administrator's session,
  the form token, and the field `confirm` exactly `delete`), and only the `legacy_` tables of a completed
  upgrade; never the rejects. Its template escapes every value read from the database. The console
  equivalent needs `--drop-legacy --yes`
- Fatal-error page: the shutdown function `Idno\Legacy\FatalErrorPage` registers (`index.php` and
  `Idno/start.php` register it first, before the autoloader; `LegacyBootstrap` again, a no-op)
  answers a request that died of an uncaught error with a 500 page drawn by
  `statics/error-page.php`. The page tells visitors only that there was a problem. The message,
  file, line, stack trace and page address are written to PHP's error log. They are shown on the
  page only when `debug` is set in the configuration, and then passed through `htmlspecialchars()`,
  because they can contain text taken from the request. An error before the legacy application
  exists (while the kernel boots, so before the configuration is loaded) is treated as not in debug
  mode. `statics/error-page.php` prints `$body` as HTML, so escape anything put into it that is not
  fixed text. `Tests/Core/FatalErrorPageTest.php` checks this by running
  `Tests/Core/fixtures/fatal_error.php` in its own PHP process, and
  `Tests/Kernel/FatalErrorPageTest.php` the error during the kernel's boot.
- No vendor messages: a site fetches no text from a third party to show its administrator. The
  `Idno\Core\Vendor` client, which POSTed the Idno version to idno.co and whose reply onboarding
  added to the session messages and the admin home page appended to the page as markup, is gone,
  with its `/service/vendor/messages` page and the `noping` setting. Don't add a notice, news or
  update feed from a fixed host; if one is ever wanted, it must be off until the site's owner
  configures it, fetched with `Webservice::safeSend()`, and escaped where it is printed.
  `Tests/Characterisation/AdminInformationPagesTest::testTheWelcomePageMakesNoRequestToAnotherSite` checks this (the page a new administrator lands on, `/admin/welcome/`, makes no request).
  The maps of check-ins are asked for by the VIEWER'S browser, never by the site: a page that draws a map has a box with the tile address (the `map_tile_url` setting, OpenStreetMap's unless the administrator chose another; empty draws no map; the `checkin/map` template is the one place that reads it, through `map_tile_url()` (not `setting()`, whose redaction would take a provider's `access_token=` or `key=` out of the address: a tile key is public), and accepts only an `http` or `https` address) and `checkin-map.js` loads Leaflet from the site, on such a page only (the plugin adds nothing to every page's head), so the tile host sees the viewer's address and the map's area. A box holds the position the reader may be told (`Checkin::location()`: the rounded one for a visitor of a protected check-in), so nothing finer can be asked of a tile host. A third-party tile address in a page's head or body is never written by the site's own code (the former Stamen tile script, whose host no longer serves, is gone). The check-in form's place lookup is the other request a page's script causes, and it is made on a member's request, never while a page draws: the site sends the position (rounded to four decimal places), or the place a member typed and asked to find (cut to 200 characters), to the address of the `geocoder_url` setting (or the search address made from it), which is the administrator's choice (the public OpenStreetMap Nominatim server unless changed, nothing at all when empty), so the SITE client fetches it, with the client's own `User-Agent` and nothing else of the site or the member (see "The place lookup" (docs/agents/pages/content-editing.md)).
  The one request a page's script makes to another site on the administrator's behalf is the check for a newer version (see "THE CHECK FOR A NEWER VERSION" (docs/agents/pages/admin-pages.md)): the site asks the project's published `version.idno` through the site's client, sends nothing but the request itself (no site address, version or identifier is added), keeps the answer in the cache for twelve hours, and shows the administrator only a version number it has checked against the file's format, as text. It is made by an administrator's session only, never while a page draws, and never by the Diagnostics page.
- Known limits of the security model (stated plainly; none is fixed by the authentication changes):
  - Anonymous responses carry the session cookie (`Set-Cookie`), publicly cacheable ones too: a public file and the Styles stylesheet (`Cache-Control: public`) are sent with the cookie of the anonymous session the request started. What limits the harm: the session id is replaced when someone signs in, so a cookie a cache replayed gives no access to an account, and the common shared caches (CDNs, proxies) do not store a response that sets a cookie. A cache that is told to ignore cookies could hand one visitor another's anonymous session (its form token and pending messages). The fix would be site-wide (no session for a request that never reads or writes it), not one page's.
  - The console under the CGI binary (`php-cgi -q`) is proven for `list` and the commands that start no session: `NativeSession::startNew()` and `expireCookie()` are not guarded, so a worker path that logs a user off there warns that headers were already sent.
  - The password reset code also travels in the query of the link (the web server's access log) and in the `Link: rel="self"` header of the form's own answer, and a valid code is not used exactly once: two POSTs sent together with it both set a password (the last wins; only the code's holder can). Nothing limits how many codes a visitor may try on the password reset page (the code is 128 random bits, so guessing is not feasible, but each try is an unthrottled request), and a recovery code is not cleared when the password changes by another route (the settings page): it stays usable until it expires.
  - Deleting an account, on a server with no FPM and no output buffering (`output_buffering` 0 under mod_php or `php -S`): the answer the page wrote has already sent its headers, so `Connection: close` cannot be added and the administrator's browser waits for the whole job, which has no time limit (FPM and the production `php.ini`'s buffering release it at once). A reserved-handle record holds the handle in its `handle` field and has a slug of its own (`reserved-handle-<random>`), so a member "news" deleted does not make the next article titled "News" `news-1`.
  - Deleting an account: two jobs for one account are kept apart by a claim on the stored state taken with a read-back (two requests in the same millisecond can both pass it, and an entity can then be deleted twice, `deleted` listeners firing twice); an account's stored files that no entity names (an abandoned upload, a replaced avatar) and a closed account's avatar (served at `/file/<id>`, attached to no entity) stay until the account is deleted; the signed Delete of the actor is refused by
    a server when the queue is not worked for twelve hours, and a delivery that fails is logged and not tried again; a worker killed in the middle of the job loses its message for good (ten years' redelivery timeout), so the account stays closed until an administrator presses Continue; a queue worker's settings are as old as the worker (up to `--time-limit`), so an event queued as an account deleted since the worker started still fails into the failure transport
    (and so does one queued as an account whose handle was released, or that had no handle); the archive's `config.json` carries the closed set; WHILE ANY ACCOUNT IS CLOSED a visitor's listing and count carry `owner NOT IN (...)`, which `(type, ix_access)` cannot answer, so the count costs what AGENTS records for the unindexed count (0.97 s at 100,000 entities on MySQL 8) until that account's job ends (a job stuck at 'refused' keeps it so; the Users page says what remains);
    the exclusion is the repository's: raw `db()->getRecords()`/`countRecords()` readers bypass it; and a bulk purge cannot close more than `AccountRegistry::MAX_CLOSED` (500) accounts at once: `delete()` then refuses with a message and changes nothing.
  - The administrator's test mail and the email settings let an administrator point the site's mail at any host and port, and the kinds of failure the test mail reports (found, refused, no answer, certificate, STARTTLS, login refused) tell a port scan of the server's network apart: administrator-only, two form-token POSTs (save, test) and up to 30 s a probe.
  - The webmention endpoint has no rate limit: an anonymous sender can make the site fetch one public page per POST that names a post a visitor may see (at most six requests: the redirects are followed, each hop is checked), and a mention that changes something is saved and, for a post that is itself a reply, forwarded to its reply targets.
  - A WebSub subscription made before the site sent `hub.secret` (or to a hub whose address is plain http, which WebSub forbids sending a secret to) has no secret, so its deliveries are not signed: anyone who knows a member's id and the id
    of a user they follow (both appear in public data) can hand the listeners of `websub/received` content for it (bounded in size, and never acted on by core). Unfollowing and following again makes a new subscription with a secret.
    A pending entry stored before entries were dated has no lease.
  - A pending WebSub subscription can be confirmed by anyone who knows the public ids and the feed's topic, within its one-day lease: that spends the entry, so the real hub's verification is refused and the member gets no pushes until they follow again; it gives no ability to deliver, which needs the subscription and, with a secret, a valid signature.
  - A hub that signs only with SHA-1 (a hub of the protocol's first versions) has its deliveries to a new subscription ignored, because only SHA-256, SHA-384 and SHA-512 signatures are accepted; nothing tells the site's owner, and nothing in core listens to `websub/received`.
  - A signed WebSub delivery can be replayed for as long as the subscription exists: the signature covers the body only, WebSub has no nonce or time, and listeners of `websub/received` must be safe to run twice.
  - The answers to a delivery differ for a real and an unknown subscription (200 or 410), which shows anyone who knows both public ids whether one member follows a user who has a hub.
  - A WebSub hub that answers a subscription request with a redirect (an https address that redirects to another https address included) gets no subscription: a request that carries `hub.secret` is never sent along a redirect, so the follow is logged as not made and the member is not subscribed until the hub's address in the followed site's feed is the one that answers directly.
  - `FileStore::find()` reads the file's modification time as well (`lastModified()`), which is one more request to the file store on S3 for every file loaded, not only for the file page; a time kept in the `.data` metadata would avoid it, and the 1.x layout does not hold one.
  - The file page's `Content-Security-Policy: sandbox` has one exception, `application/pdf`, whose viewer needs it; it has not been tried in a browser by any test: the release checklist has the check.
  - The API signature (`X-IDNO-SIGNATURE`) covers only the request URI (no method, body or time), so a signed request can be replayed.
  - The form token is accepted from the query string as well as the body, and lasts as long as the session.
  - The check-in form's place lookup sends a position or a typed place to the lookup server the administrator chose (OpenStreetMap's public Nominatim server unless `geocoder_url` says otherwise), through the site client, so that server sees the site's address and what a member asked for; the site keeps what the server answers for 30 days and spaces its requests by one second, but the one-second gate is a cache item and not atomic, so a pool shared by several web servers that write at once can let a few more requests through than the policy allows.
  - The like and bookmark page's title lookup (`/like/callback/`, a GET from a signed-in member, `IdnoPlugins\Like\Http\CallbackController`) fetches the address it was given through the remote client (`PageTitles`: http and https only, at most 512 KiB, ten seconds, the title of an error page ignored) for whoever is signed in, so any member can make the site fetch a public page; the log lines carry the address cleaned and bounded by `Idno\Http\Page\LogText`.
  - The profile's link icons (`/profile/<handle>/link-icon/<site>`, `Profile\LinkIconController`; docs/agents/pages/profile.md) are fetched through the remote client from the websites a member typed in their profile, so a member can make the site fetch a public home page and a picture from a server of their choosing (bounded: 256 KiB and 100 KiB, a few seconds, kept a week or a day in the cache); a visitor can only trigger the fetch of a website some member's profile already links to. The fetch tells that website the site's address, as any outbound request does. Only raster pictures recognised by their bytes are served, with `nosniff` and a sandbox.
  - A post's photos and media are stored one after another, so a save that fails part-way (a later file cannot be stored, or the post cannot be saved after its files were) leaves the files already stored attached to nothing, and a media post that replaces its file removes the old one before the new one is stored: if the store then fails the post is saved with no file.
  - A file that names no post (an upload no post uses yet, one left behind by a failed save, one whose post was deleted while the store was down) is served to anyone who has its address, which is 32 random hex digits that only the uploader sees; the store records no uploader to restrict it to.
  - The photo preview, the upload limits check and the check-in script are plain JavaScript that no test runs in a browser; the server decides in every case.
  - A webmention annotation stored before sources were recorded (every one on an upgraded site) has no `webmention_source` and is still replaced by any page that declares its address, once: the record then belongs to that page.
  - On a private site the webmention endpoint (public, as a sender is no visitor) tells a stranger which public-access posts exist (`target_not_found` or not) and stores mentions of them, which members then see.
  - IndieAuth access tokens are stored in plain text, never expire, and tokens stored with no scope are not held to one by the Micropub endpoint.
  - A site that sets no `trusted_proxies` still believes `X-Forwarded-Proto` from any client (`TrustedProxies::isSecure()`, behind `Page::isSSL()`), so a visitor can claim https for their own request; with the setting it is believed from the listed proxies alone (see "Configuration" (docs/agents/configuration.md)). The line an API login failure logs still names the first `X-Forwarded-For` entry, which a client can choose. The login throttle counts by account,
    not by address, because a client address is not dependable.
  - Registration and the password reset request let someone learn whether a handle or an email address has an account.
  - `%` and `_` in a search term of at most 5 bytes (any term, with `bypass_fulltext_search`, on MySQL and MariaDB; every short term on SQLite) are `LIKE` wildcards and are not escaped, so `q=%` matches everything the viewer may read; a longer term on a full-text index has no such characters.
  - A registration's busy-database behaviour (a lock that cannot be had: the form drawn again with a 503) is tested on SQLite only (`RegistrationWhileTheDatabaseIsBusyTest` skips elsewhere); no test makes MySQL or MariaDB report a lock wait or a deadlock during a registration.
  - An invitation's link carries its code in the address: it reaches the browser's history, the server's logs and the page's own `Link: rel="self"` header (the registration page sends `Referrer-Policy: no-referrer` so no page it loads is told). The link is made on the configured `url`; a site with none
    gets the address it detected from the request, which an administrator's own request cannot make hostile but a mail from a shared setup should not rely on: set `url`.
  - The safeguards of the Users page and of the delete pages are a check and then an act (two administrators who demote each other at the same moment can leave none; see "Invitations and registration"), a stolen administrator session can mint an administrator invitation or give rights with only the form token, and the invitation's claim is atomic only on the SQL
    stores (a backend a plugin supplies falls back to read-then-delete).
  - An invitation's code is stored in plain text (in `idno_entities.data`, indexed, and in the `exported_data.sql` of the administrator's archive): the administrators' copy-link needs it. Whoever can read the database or a backup can use every pending invitation, an administrator's included, until it expires.
  - A legacy page (served by the Legacy pages plugin) usually ends the request when it answers (`exit`), so `kernel.terminate` does not run for it; a listener of yours that `exit`s during a
    controller's page skips the work the page asked to be done after its response.
  - `framework.handle_all_throwables` is off: an `\Error` is the site's 500 page only inside a site page's controller or its own events; anywhere else it ends at `FatalErrorPage`.
  - The legacy route table decides what a plugin's registration does for a moved path, so a plugin's page registered after core's with another pattern does not take it, and a plugin that extends a deleted page
    class stops the site booting until it is disabled.
  - A site page answers a conditional request with a 304 only when it asks (see "Adding a route" (docs/agents/routes-and-site-pages.md)), and then stops before it draws; the home page, the profile and the feeds do not ask and always answer the whole page.
  - Every state-changing method of a site page needs the session's form token (or a signed API request), unless the page says in `#[SitePage(formTokenReplacedBy: ...)]` what authenticates the request
    instead and is listed in `Tests/Kernel/fixtures/form-token-exemptions.php`: its request then acts as nobody (never as the browser session's user) until the page authenticates a credential itself.
  - The user search (`/search/users/`, administrators only) draws each row with the template its `template` parameter names, which may be any template of the cascade, not only the default one.
  - The tools page's form token travels in the query of the script's GET that fetches the API key (so it can be in the web server's access log; it lasts as long as the session, as every form token does).
  - A `plugins` list in `config.ini` replaces the stored list slot by slot (`array_replace_recursive()`), so a plugin on the stored list can show as enabled on the plugins page and not load.
  - `SettingsRedactor` is a denylist of names and shapes and leaves gaps: a password that spans several lines, a connection string parameter such as `user_password=` or `dbpass=` (only the parameters it lists are removed), and the tail of `Password=a;b` after the `;` are not removed from the diagnostics report. A `?password=` in an address is removed even where it is only a form's field.
- The first administrator: an uninstalled site as shipped can be installed by whoever reaches it first (no code to
  paste); where the server shows an earlier site (`EarlierSite::signs()`), any web install, and adopting a database that
  already holds a site, needs the code `Idno\Install\InstallCode` writes on the server, but the site's first administrator can only be created by the browser that wrote the configuration
  (the `idno_setup` cookie against the hash in `configuration/setup-pending`: `Idno\Install\SetupToken`,
  `SetupGateListener`), by the one-time link `idno:setup:link` prints, or by `idno:admin:create` on the server.
  Registration never makes an administrator on its own, and a site with no user lets nobody register: the only registration that makes an
  administrator is one on an invitation an administrator stored as an administrator's. Don't add another way
  to make an administrator on a site that has none, and never one that a request alone can reach. The installer
  takes no disk path from a request, writes its configuration file only if none exists, prints no password and
  no driver message, and its forms need the token of the cookie it gave the browser. See "Installation" (docs/agents/installation.md);
  `Tests/Unit/Install/WebInstallerTest` and `Tests/Install/WebInstallFlowTest` check this.
- **Never commit** `.env`, `config.ini`, or anything in `configuration/`
