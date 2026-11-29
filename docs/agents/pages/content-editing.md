# A content type's form and delete

Reference for Idno's coding agents and contributors. The core rules are in `AGENTS.md`; read this file before you change code in this area, and update it in the same change when behaviour changes. Cross-references name the file that holds the section.

- ONE IMPLEMENTATION FOR EVERY CONTENT TYPE THAT OPTS IN. A content type's plugin registers its form and delete addresses with `PageHandler::addContentRoute($pattern, $placeholder, $contentTypeClass)`: `addRoute()` of the pattern for
  `Idno\Legacy\Placeholder\ContentEdit` (the form) or `ContentDelete` (the delete), plus a record of which content type the pattern is for (`PageHandler::contentTypeForPattern()`, keyed by the pattern as the table keys it: under the site's
  subdirectory, the route tokens replaced). The placeholders name `ContentController::edit()` and `delete()` (`#[RoutedByLegacyTable]`: `idno_content_edit`, `idno_content_delete`; no `#[Route]`, because the addresses are decided when the plugins
  boot), so `LegacyRoutedPages` serves the request with the action (see "Pages routed by the legacy table" (docs/agents/routes-and-site-pages.md)). Every rule of the legacy table still decides: a plugin's `addRoute()` of the identical pattern
  replaces the placeholder in place and its page serves the address, a `hijackRoute()` or an exact key wins, and a content type whose plugin registers a `Page` of its own (or nothing) keeps that. The content type is the one the pattern the
  legacy router matched was registered for (`_idno_legacy_choice`), never anything in the request. The Status plugin registers its six patterns this way (`/status/edit/?`, `/status/edit/:id/?`, `/reply/edit/?`, `/reply/edit/:id/?`,
  `/status/delete/:id/?`, `/reply/delete/:id/?`, in that order: a stored `IdnoPlugins\Status\Reply` edits and deletes as a status update and is saved back as a `Reply`); each key is in `SitePageClaimsTest::KNOWN_PLUGIN_KEYS` and pinned
  against the booted table.
- WHAT A CONTENT TYPE DECLARES (on `Idno\Common\ContentType`, with defaults): `formTitle(Entity)` (`New %s` for a post with no `_id`, `Edit %s` for a stored one; Status: `What are you up to?` and `Edit status update`),
  `formVariables(Entity, \Closure $input)` (`['object' => $entity]`; Status adds `url`, `body` and `tags`; `$input(name)` is the request's field as text, or null when the request has none, as the legacy page's `getInput()` gave it),
  `newEntity(\Closure $input)` (`createEntity()`) and the protected `$editWrapper` (true: the form is drawn inside `entity/editwrapper`, read through `drawsFormInEditWrapper()`; not public, because the JSON of a page that lists content types prints their public properties). The form's template is `entity/<the content type's entity class name>/edit`.
- THE ACTIONS. `ContentController::edit()` is `#[SitePage(name: 'Idno\Pages\Entity\Edit', methods: ['GET', 'POST'])]` and `#[IsGranted(SitePermission::WRITE)]` (what the legacy pages' `createGatekeeper()` asked): ONE action for the address,
  `ContentPages::form()` for a GET or HEAD and `save()` for a POST, chosen by the REAL method (`LegacyRoutedPages` routes the request only when both the real method and an override header's are declared). `delete()` is
  `#[SitePage(name: 'Idno\Pages\Entity\Delete', methods: ['POST'])]` and `SitePermission::WRITE`. Every other method, a GET of a delete address and a request with a malformed `Host` are the legacy router's 404 page (the placeholder
  is no `Page`). `SettingsPagesGateTest::CONTENT_PAGES` lists each action with its gate.
- THE ORDER (`Idno\Http\Controller\Content\ContentPages`, over the interface `ContentEditing`, implemented by `Idno\Legacy\LegacyContentEditing`: facts and the legacy calls only, a kernel test of each method, `LegacyContentEditingTest`).
  `form()` and `save()`: the content type of the pattern (none: the 404 page); with an id, the post (`Entity::getByID()`): none, one the requester may not read, or one of another type (`isOfType()`: the content type's entity classes and
  their subclasses) is the 404 page and nothing is read or stored; a stored post the requester may not edit is the page's 403, for the form as for the save; without an id, `newPost()`. Only then does `save()` call `saveFromInput()`
  (`saveDataFromInput()`, which stores files, fetches addresses and queues announcements): saved, a draft goes to the member's drafts with "Your draft has been saved.", anything else to `forward-to` (through `RedirectTarget::sanitize()`:
  never off the site) or to the post; not saved, the form is drawn again at 400 with the post as the form left it and the session's messages. `form()` sets the owner on the page and draws the body with `PageRenderer::template()` on the
  site's template (so a JSON request prints the variables the legacy page printed) in the shell with `formTitle()`. `delete()`: `Permalink\PostDeletion::refusal()` (the one ladder of a delete, which the permalink's DELETE uses too: a
  visitor refused; a post missing or unreadable answered as missing, a forward home; an account only by an administrator's session and never one the site must keep; else `canEdit()`), then the type check (another type's post: the 404
  page), then the delete, the message `%s was deleted.` or `We couldn't delete %s.` (the title escaped), and the redirect: the `Referer` through `RedirectTarget::sanitize()` unless its path is the post's own (its address, edit or delete
  address), then the drafts for a draft, else the home page (the legacy `Page::forwardAfterDelete()` is the same rule for the legacy pages that remain).
- THE SHARE PAGE (`Idno\Pages\Entity\Share`, still a legacy page) gave its inputs to the content type's own edit page and drew it; for a content type whose form is these pages it sends the member to the form's address with the inputs as its
  query (`body`, `url`, `short-url`, `syndicatedto[]`, `sharing`, `share_type`, `hidenav`), which the form reads as the edit page read what the share page set.
- Deliberate differences from the legacy pages, each in `docs/developers/plugins/upgrading.md` and held by the recordings' `CHANGED`: a new post's form is titled as new; the page's name (body class, `page/get`'s `page_class`) is
  `Idno\Pages\Entity\Edit` or `Delete`; a member who may not edit a stored post is refused its form; an address naming another type's post, or an id that names no post, is the 404 page (a POST there made a new post); a form that cannot be
  saved is drawn again at 400; the delete message names the post; a GET of a delete address, PUT, DELETE, PATCH and a malformed `Host` are the legacy router's 404 page; an XHR GET is the whole page with the headers of the request that
  is not XHR; the JSON that tells a signed request where to go is `application/json`.
- Tests: `Tests/Unit/Http/Controller/Content/ContentPagesTest` (the order on a double), `Tests/Kernel/LegacyContentEditingTest`, `Tests/Characterisation/ContentPagesRoutingTest` (a third-party edit page, an opted-in content type, a later
  registration of the status form's pattern: `IDNO_TEST_CLAIM_ROUTES=content-pages`, `Tests\Fixtures\ThirdPartyEditPage` and `OptedInContentType`), and the recordings `ContentPagesMatrixTest`, `ContentWritesAnswersTest` and
  `EntityPagesAnswersTest`.
