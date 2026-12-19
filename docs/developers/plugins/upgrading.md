# Upgrading a plugin or theme to Idno 2.0

This page is for the author of a plugin or a theme written for Idno 1.x (or, if you prefer, the one you maintain for your own site). Idno 2.0 runs most of them as they are. This page says what still works, what you must change, and what you should change soon, one task at a time. To write a plugin from the start, read [Your first plugin](first-plugin.md) instead. Site owners upgrading a site find their steps in [Upgrading Idno](../../install/upgrade.md).

## The short version

* **Most plugins keep working.** Listeners added with `addListener()`, console plugins and `.tpl.php` templates are all still found and used. They are deprecated, not removed.
* **Pages that extend `\Idno\Common\Page` are no longer served.** Move them to controllers. Until you do, a site can enable the bundled Legacy pages plugin to serve them: see [Page classes are no longer served](#page-classes-are-no-longer-served).
* **A plugin that extends one of the page classes Idno 2.0 deleted stops the site booting** until it is disabled. The classes are listed in [the deleted pages table](#core-pages-that-controllers-now-serve). Check for them first.
* **A new page is a controller**, a class in your plugin's `Http/` folder: see [Moving a legacy page to a controller](#moving-a-legacy-page-to-a-controller).
* **A record is known by its record id**, not its address: see [References are ids](#references-are-ids). If your plugin stored an owner, an access value or a follower, read that section before you ship.
* **Templates** may stay `.tpl.php`, but Idno's own are Twig and your theme can extend them: see [Templates](#templates).
* **Run the site's tests with your plugin enabled** before you tell anyone it works: see [Testing a plugin](../testing.md#testing-a-plugin).

## Find your task

| You want to | Go to |
|---|---|
| Check what still works without a change | [What keeps working](#what-keeps-working) and [What to change](#what-to-change) |
| Find out why your plugin's pages answer 404 | [Page classes are no longer served](#page-classes-are-no-longer-served) |
| Move a page you wrote to a controller | [Pages and routes](#pages-and-routes) |
| Find what replaced a helper such as `$this->getInput()` or `$this->forward()` | [Page helpers and what replaces them](#page-helpers-and-what-replaces-them) |
| Keep a content type's own form and delete | [The site's own form and delete for a content type](#the-sites-own-form-and-delete-for-a-content-type) |
| Move a template to Twig, or update a theme | [Templates, themes and mail](#templates-themes-and-mail) |
| Translate your plugin | [Translations and counted strings](#translations-and-counted-strings) |
| Fix code that stores or compares owners, followers or addresses | [Records, owners and references](#records-owners-and-references) |
| Fix a query or a database call | [Storage and queries](#storage-and-queries) |
| Sign a request in, check a password, send a request or a mail | [Sessions, mail, outbound requests and queues](#sessions-mail-outbound-requests-and-queues) |
| Find out if a bundled plugin you call changed | [The bundled plugins](#the-bundled-plugins) |
| Look up a class or script that was removed | [Code that was removed](#code-that-was-removed) and [the deleted pages table](#core-pages-that-controllers-now-serve) |

## Before you change anything

### What keeps working

* A page that extends `\Idno\Common\Page` and is registered with `addRoute()` or `hijackRoute()` is served only while the Legacy pages plugin is enabled (see [Page classes are no longer served](#page-classes-are-no-longer-served)). New pages are controllers. One use of `addRoute()` is not deprecated: a content type registers its permalink with `addRoute('/<name>/:id/.*', '\Idno\Pages\Entity\View')` (see [the plugin class](class.md#registerpages)).
* Listeners added with `addListener()` in `registerEventHooks()` hear the same events under the same names.
* A class that extends `\Idno\Common\ConsolePlugin` is still found when the console starts. It is deprecated; see [Console commands](#console-commands).
* A `.tpl.php` template of a plugin or a theme is drawn as before; see [Templates](#templates).

### What to change

| Before | After |
|---|---|
| A class in `Pages/` that extends `\Idno\Common\Page`, registered with `addRoute()` | A controller in `Http/` with `#[Route]` and `#[SitePage]`. See [Moving a legacy page to a controller](#moving-a-legacy-page-to-a-controller). A content type's edit and delete form needs no controller at all |
| `Idno::site()->logging()`, `Idno::site()->language()`, `new Webservice` inside a page | A service in the constructor: `LoggerInterface`, `TemplateTranslation`, the remote client. See [Services](services.md) |
| `registerEventHooks()` only | Still works. A service in `Service/` can also use `#[AsEventListener]`. See [Events](events.md) |
| A class that extends `\Idno\Common\ConsolePlugin` | A command with `#[AsCommand]` in `Console/`. See [Console commands](console.md) |
| A header or output from `Main` while it registers | Nothing. See [Send nothing while registering](class.md#send-nothing-while-registering) |

## Pages and routes

### Page classes are no longer served

Idno 2.0 serves no class that extends `\Idno\Common\Page`. If your plugin registers one with `addRoute()` or `hijackRoute()`, its address answers with the site's 404 page. You have two ways forward:

* **Move the page to a controller.** This is the fix, and the next section walks through it. A controller needs nothing in `registerPages()`: its `#[Route]` is found by itself, and it answers before any address the site decides when it starts. `reserveForController()` is gone, and you no longer need it.
* **Ask site owners to keep Legacy pages on for now.** The bundled Legacy pages plugin is on for a site upgraded from 1.x (the upgrade switches it on once) and off for a new site. While it is enabled, your page classes are served as they were in 1.x: they read the request, write with `header()` and `echo`, check the form token and keep their own error pages. Say in your plugin's notes that it needs Legacy pages until you release a version with controllers.

Some things do not come back even with Legacy pages enabled:

* A class that extends `Idno\Pages\Entity\View` or `Idno\Pages\User\View` is not a page: its address is the 404 page. `Idno\Pages\Homepage` is gone; to replace the home page, listen to [`homepage/replace`](#replacing-the-home-page-the-homepagereplace-event).
* A legacy page has no `.md` form, and it takes no webmentions: `webmentionContent()` is never called. A page that receives mentions is a controller with a [webmention receiver](pages.md#receiving-webmentions).
* `PageHandler::hook()` and `serve()` are gone. A page that adds a router hook calls `\ToroHook::add()` itself.
* A legacy page takes an address one of Idno's pages serves only when its pattern names that address: `hijackRoute('/session/login', ...)`, `addRoute('/feed.xml', ...)` or `hijackRoute('/', ...)` (an optional trailing slash, `/?`, and escaped characters such as `\.` are fine). It then takes it while Legacy pages is enabled, in every method and spelling, whatever order the patterns were registered in. A pattern with a wildcard (`/(.*)`, `/:id/?`, `/profile/([^/]+)`) never takes an address one of Idno's pages serves, in any method; it still serves every address nothing else does.

### Moving a legacy page to a controller

Before you write a controller, check what the page is for.

* **A content type's edit or delete form** (`/status/edit/:id/?`, `/rsvp/delete/:id/?`): do not move it. Delete the page and register its addresses with `addContentEditRoute()` and `addContentDeleteRoute()`, and the site's own pages serve them. See [Pages](pages.md#a-content-types-form-and-delete). The Event plugin's RSVP form was a page of this kind, and its `Main` now says `$routes->addContentEditRoute('/rsvp/edit/?', RSVPContentType::class)`. Two things of the 1.x page have no direct counterpart: the page answered an XHR GET with the bare form (the site's page draws the whole page, with the headers of the request that is not XHR), and what the form needs from the request goes in your `ContentType`'s `formVariables()` (the RSVP form's `url` field is there). A form that must answer an XHR with the bare form is a controller: take `$page->isXhr()` and return `new Response($this->renderer->template('entity/RSVP/edit', [...]))`.
* **Any other page** moves to a controller, as follows.

The worked example is the Like plugin's title lookup, `/like/callback/`, which fills in the title of the bookmark form. It is a small page, and it shows each step. The page before the move was `IdnoPlugins\Like\Pages\Callback`:

```php
class Callback extends Page
{
    function getContent()
    {
        $this->gatekeeper();
        if ($url = $this->getInput('url')) {

            \Idno\Core\Idno::site()->logging()->debug("Attempting to pull title from $url");

            $like = new Like();
            $title = $like->getTitleFromURL($url);

            \Idno\Core\Idno::site()->logging()->debug("Title has been pulled: $title");

            if (strlen($title) > 128) {
                $title = '';    // Don't return overlong titles
            }

            $t = \Idno\Core\Idno::site()->template();
            $t->setTemplateType('json');
            $t->__([
                'title' => \Idno\Core\Idno::site()->language()->_('URL to page title callback'),
                'body' => '',
                'value' => trim($title)
            ])->drawPage();
        }
    }

    function post()
    {
        $this->getContent();
    }
}
```

and `Main::registerPages()` registered it with `addRoute('/like/callback/?', '\IdnoPlugins\Like\Pages\Callback')`.

**1. Make the class.** Create `Http/CallbackController.php` in your plugin, in the namespace `IdnoPlugins\<YourPlugin>\Http`. The class is `final` and has `#[AsController]`. The attributes come from `Symfony\Component\HttpKernel\Attribute\AsController`, `Symfony\Component\Routing\Attribute\Route`, `Symfony\Component\Security\Http\Attribute\IsGranted` and `Idno\Http\Page\SitePage`. Idno builds every class in `Http/` and passes its constructor what it asks for, so take what the page needs there.

**2. Move work that is not about the request into a service.** The old page asked `Like` for the title of an address. The address is one a member typed, so it must be fetched through the remote client, and the lookup is now `Service/PageTitles.php`, which takes `HttpClientInterface $remoteClient` in its constructor. Put logic that does not need a request into `Service/` and inject it. See [Services](services.md).

**3. Declare the route.** The pattern `/like/callback/?` becomes this route, in the form every page of Idno uses:

```php
#[Route('/{lead}like/callback{slash}', name: 'callback', requirements: ['lead' => '/?', 'slash' => '/?'], defaults: ['lead' => '', 'slash' => ''], methods: ['GET', 'HEAD', 'OPTIONS'])]
```

`{lead}` and `{slash}` make one route answer `/like/callback`, `/like/callback/` and the same with a second leading slash, as the old pattern did. `name` is yours; Idno prefixes it with the plugin's name (`plugin_like_callback`). `methods` lists the methods the old page took. It answered `getContent()` and `post()`, but its `post()` only repeated the GET, so a page that is only read lists GET. If your page handled a POST, add `'POST'`. A part of the address that was `:id`, `:alpha` or `:number` is a placeholder with a requirement: `/status/edit/:id/?` is `/{lead}status/edit/{id}{slash}` with `'id' => '[A-Za-z0-9\-]+'` added to `requirements`. See [Pages](pages.md#routes).

**4. Declare the page.** Add `#[SitePage]`. Its `name` is what the page's body class and events know it by, so keep the old class name. `setTemplateType('json')` becomes `defaultType: 'json'`.

```php
#[SitePage(name: 'IdnoPlugins\Like\Pages\Callback', defaultType: 'json')]
```

A page that takes a POST says so here too: `methods: ['GET', 'POST']`. A page that must be open to visitors of a private site adds `publicOnPrivateSite: true` (the third argument of `addRoute()`). A page under `/admin/` adds `settingsPage: true`, and one under `/account/` adds `accountPage: true`.

**5. Move the checks to attributes.** `$this->gatekeeper()` is `#[IsGranted('ROLE_USER')]` on the class or the method. The [table below](#page-helpers-and-what-replaces-them) has the others, including the ones that are not a straight swap.

**6. Write the action.** The class has one method for each address. Its first argument is a `PageContext`, and it returns a `Response`. Replace each helper with its counterpart from the table: `getInput('url')` is `$page->text('url')` (an empty string when there is none), the logger and the language come from the constructor, and `drawPage()` is `$this->renderer->page(...)`. An action always returns a `Response`. Where the old page did nothing and fell off the end (here, when there is no `url`), return an empty one: `new Response('', $page->status())`. Anything from a request that you write to the log goes through `LogText::clean()`.

**7. Delete the old class.** Remove `Pages/Callback.php` and its `addRoute()` line. Idno notices a change to `Http/` and `Service/` by itself.

**8. Check it.** Request the address as a member, as a visitor and with a method you did not list. The visitor gets the site's 403 page (JSON, for the page above, because of `defaultType`), and a method that is not listed gets the site's 404 page.

The controller is now:

```php
#[AsController]
#[IsGranted('ROLE_USER')]
final class CallbackController
{
    private const MAX_TITLE_BYTES = 128;

    public function __construct(
        private readonly PageTitles $titles,
        private readonly PageRenderer $renderer,
        private readonly TemplateTranslation $translation,
        private readonly LoggerInterface $logger,
    )
    {
    }

    #[Route('/{lead}like/callback{slash}', name: 'callback', requirements: ['lead' => '/?', 'slash' => '/?'], defaults: ['lead' => '', 'slash' => ''], methods: ['GET', 'HEAD', 'OPTIONS'])]
    #[SitePage(name: 'IdnoPlugins\Like\Pages\Callback', defaultType: 'json')]
    public function __invoke(PageContext $page): Response
    {
        $url = $page->text('url');
        if ($url === '') {
            return new Response('', $page->status());
        }

        $this->logger->debug('Attempting to pull title from ' . LogText::clean($url));
        $title = $this->titles->titleOf($url);
        $this->logger->debug('Title has been pulled: ' . LogText::clean($title));

        if (strlen($title) > self::MAX_TITLE_BYTES) {
            $title = '';    // Don't return overlong titles
        }

        return $this->renderer->page($page, [
            'title' => $this->translation->translate('URL to page title callback'),
            'body' => '',
            'value' => trim($title),
        ]);
    }
}
```

What changed for anyone who calls the page: it answers GET and HEAD only (the old page also answered a POST, which only repeated the GET), a visitor is refused with the site's 403 page, and the title is fetched through the remote client, so an address on the site's own network gives no title.

A page that takes a POST is a controller in the same way. See [Pages](pages.md#a-controller) for the Webhooks settings page, which draws a form on GET and saves it on POST, and [Forms](forms.md) for the form token.

### Page helpers and what replaces them

A controller action does not call `header()`, `echo` or `exit`. It returns a `Response`. The table lists each helper of `\Idno\Common\Page` that a plugin used, and what takes its place. The classes are `Idno\Http\Page\PageContext` (`$page`), `Idno\Http\Page\PageRenderer` (`$renderer`) and the services named in the last column, which you take in the constructor.

| Legacy page | Controller |
|---|---|
| `getContent()`, `postContent()`, `putContent()`, `deleteContent()` | One action for the methods you list in `#[Route(methods: ...)]` and `#[SitePage(methods: ...)]`. Check `$page->request()->isMethod('POST')` to tell them apart. HEAD comes with GET and OPTIONS is always answered |
| `getInput($name, $default)` | `$page->input($name, $default)`. The `$filter` argument has no counterpart: filter the value in the action |
| `getTextInput($name, $default)` | `$page->text($name)`, which gives an empty string for no value. For another default, `$page->text($name) ?: $default`. Both turn a number into text and give the default or an empty string for an array, `null` or a boolean; neither trims. `?:` also replaces a field sent empty with the default, which the old helper did not |
| `setInput($name, $value)` | `$page->setInput($name, $value)`. A value the request carries still wins. `$page->replaceInput($name, $value)` replaces it |
| `$this->arguments[0]` | A placeholder of the route as an argument of the action (`string $id`), or `$page->arguments()` |
| `forward($url)` | `return $renderer->redirect($page, $url)` |
| `forwardToLogin($fwd)` | `$renderer->redirect($page, $signIn->loginAddress($helpers->currentUrlFor($page->requestUri())))`, with `Idno\Http\Controller\Session\SignIn` and `Idno\Templating\TemplateHelpers` |
| `gatekeeper()` | `#[IsGranted('ROLE_USER')]` |
| `adminGatekeeper()` | `#[IsGranted('ROLE_ADMIN')]`. A difference: `ROLE_ADMIN` is never granted to a signed API request, where the old gatekeeper let an administrator's signed request through. An administration page is for a person in a browser |
| `createGatekeeper()` | `#[IsGranted(\Idno\Security\SitePermission::WRITE)]` |
| `reverseGatekeeper()` | No attribute. Check the member in the action and `return $renderer->denied($page)` |
| `sslGatekeeper()` | Nothing. It was deprecated and did nothing. Redirect to https in the web server |
| `xhrGatekeeper()`, `$this->xhr` | `$page->isXhr()`. For the gatekeeper, `if (!$page->isXhr()) { return $renderer->denied($page); }` |
| `tokenGatekeeper()` | Nothing for a POST, PUT or DELETE: the form token is checked before the action runs. The gatekeeper also checked a token on a GET, which has no counterpart: a GET is not asked for a token, so a page that changes something must not take a GET |
| `editGatekeeper($post)` | `if (!empty($post->_id) && !$post->canEdit()) { return $renderer->denied($page); }`, before any of the request is read into the post |
| `editRequestedEntity($post)` | `#[IsGranted('ROLE_USER')]`, then `return $renderer->notFound($page)` when the post is missing or `!$post->canRead()` (the old helper sent the member home), then `return $renderer->denied($page)` when `!$post->canEdit()` |
| `mayDeleteRequestedEntity($post)`, `deleteRequestedEntity($post)` | `$refusal = $this->deletion->refusal($page, $post)`, with `Idno\Http\Controller\Permalink\PostDeletion`. It gives the `Response` to return when the delete is refused, and null to go on to `$post->delete()`. The StaticPages controller does this |
| `setResponse($code)` | `$page->setStatus($code)`, or the status of the `Response` you return |
| `header($name, $value)` | `$response->headers->set(...)`, or `$page->addHeader($name, $value)` before you draw |
| `deniedContent($title)` | `return $renderer->denied($page, $title)` |
| `noContent()` | `return $renderer->notFound($page)` |
| `goneContent()` | `return $renderer->gone($page)` |
| `drawPage()` | `return $renderer->page($page, $variables)` |
| `$t->draw('name')` for the body | `$renderer->template('name', $variables)`. Use `templateOnACopy()` for a template that holds a secret, so it is no variable of the page |
| `exception($e)` | Throw it, or `return $renderer->error($page, $e)` |
| `uploads($name)` | `$page->files($name)`, or `$page->file($name)` for one |
| `attachUpload()` | `$page->attachUpload($name, $upload)` |
| `setOwner()`, `setPermalink()`, `setAsset()`, `setEntity()` | The methods of the same name on `$page` |
| `setNoCache()` | `$page->setCaching(['Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0', 'Pragma' => 'no-cache'])` |
| `lastModifiedGatekeeper($ts)`, `setLastModifiedHeader($ts)` | `$page->answerConditionally($ts)` answers a conditional request with a 304 when the copy is current, and `$page->setLastModified($ts)` sends the date |
| `isAcceptedContentType($type)` | No counterpart; ask the request, which lists the types the client accepts in order of preference. By default the helper was true only when `$type` was the client's first choice: `($page->request()->getAcceptableContentTypes()[0] ?? null) === $type`. With `$ignore_priority = true` it was true when `$type` appeared anywhere in the `Accept` header: `in_array($type, $page->request()->getAcceptableContentTypes(), true)`. The old test for that was a substring match on the raw header, so it also matched a type inside a longer one; the replacement matches whole types only |
| `getBearerToken()` | No counterpart. Read `$page->request()->headers->get('Authorization')` and take what follows `Bearer `. The old helper also found `Bearer` anywhere in the value (not only at the start), matched it case-sensitively, and removed quotes around the token; match the same way if a client of yours relies on that |
| `currentUrl()` | `$helpers->currentUrlFor($page->requestUri())` |
| `isSSL()` | `\Idno\Http\TrustedProxies::isSecure($page->request())` |
| `referrer()` | `$addresses->back($page)` (`Idno\Http\Page\SiteAddresses`), or the request's `Referer` header |
| `webmentionContent()` | A service that implements `Idno\Http\Webmention\ReceivesWebmentions`. See [Pages](pages.md#receiving-webmentions) |
| `$_SESSION['name']` | `\Idno\Core\Session::set('name', $value)`, `get('name')` and `remove('name')` |
| `Idno::site()->session()->currentUser()` | `Members::current()` or the `Security` service. See [Services](services.md#the-signed-in-member) |
| `Idno::site()->session()->addMessage()` and `addErrorMessage()` | `Idno\Http\Page\SessionMessages::add()` and `addError()` |
| `Idno::site()->config()->getDisplayURL()` | `Idno\Http\Page\SiteAddresses::displayUrl()` |
| `Idno::site()->language()->_()` | `Idno\Templating\TemplateTranslation::translate()` (a counted string: `plural()`) |
| `Idno::site()->logging()` and `error_log()` | An injected `Psr\Log\LoggerInterface` |

`forwardAfterDelete()` has no counterpart for your own pages: a content type that uses `addContentDeleteRoute()` gets the site's own delete page, which goes back to where the member came from.

### The site's own form and delete for a content type

The form and delete of status updates (`/status/edit/`, `/status/edit/<id>`, `/status/delete/<id>`, and the same under `/reply/`), articles (`/entry/`), photos (`/photo/`), audio or video posts (`/media/`), bookmarks (`/like/`), check-ins (`/checkin/`), events (`/event/`) and RSVPs (`/rsvp/`) are served by one page of the site, `ContentController`, which serves any content type that asks for it. `IdnoPlugins\Status\Pages\Edit` and `Delete`, and the same classes of the Text, Photo, Media, Like, Checkin and Event plugins (and the Event plugin's `Pages\RSVP\Edit` and `Delete`), are deleted: a plugin that extends them stops the site booting until it is disabled.

The pages that act on any post by its id (`/edit/<id>`, `/delete/<id>` and `/attachment/<post>/<file>`) are pages of the site too, in `ContentController`. `Idno\Pages\Entity\Edit`, `Idno\Pages\Entity\Delete` and `Idno\Pages\Entity\Attachment\Delete` are deleted: a plugin that extends one of them stops the site booting until it is disabled. Core registers the three patterns where it did, so a plugin's registration of the identical pattern replaces core's handler, as before, and a plugin that wants one of these addresses takes it with an exact key. What changed: a `GET` of `/delete/<id>` or of an attachment address, a `POST`, `PUT`, `DELETE` or `PATCH` to `/edit/<id>` and `PUT`, `DELETE` or `PATCH` to the other two are the site's 404 page (a delete and the removal of a file are POSTs, the edit address is a form to read); an XHR `GET` of `/edit/<id>` is the whole page; a post the member may not read is answered like one that is not there (`/edit/<id>` sends them home, `/attachment/...` is the 410 page), where the edit page used to send them to the post and so told them it exists; the post is saved only when a file was actually removed (the legacy page saved the post whatever the id); `%s was deleted.` is the one message after a delete. The `Idno\Common\Page::forwardAfterDelete()` your own delete page calls is unchanged.

The profile's edit form (`/profile/<handle>/edit`) is a page of the site too, in `ProfileController`. `Idno\Pages\User\Edit` is deleted: a plugin that extends it stops the site booting until it is disabled. Core registers the pattern where it did, so a plugin's registration of the identical pattern replaces core's handler, as before. What changed: a `POST`, `PUT` or `DELETE` to the edit address is the site's 404 page (the form posts to the profile's own address), and an XHR `GET` is sent the headers of the same request that is not XHR. The form of an account that is being deleted is the home page's redirect for everyone but an administrator, who gets the 403 page.

The Checkin plugin no longer adds anything to `shell/head` (`checkin/head` is gone, with the Stamen tile script and a link to a style sheet that did not exist): the check-in's page and form include `checkin/map`, which `checkin-map.js` draws with Leaflet. A plugin that relied on Leaflet being on every page must load it itself.

The place lookup of the check-in form (`/service/geo/geocoder/`) is a page of the site too: `Idno\Pages\Service\Geo\Geocoder` and `Idno\Core\Geocoder` are deleted (a plugin that extends either stops the site booting until it is disabled). The page answers JSON that says what happened (`{"status": "ok", "name": ..., "display_name": ...}`, or `unavailable`, `off` or `busy`) for a member the site lets write, takes a position (`lat`, `long`) or a typed place (`q`, which replaces the `address` it took before) and answers only a script's GET, and goes to the server the `geocoder_url` setting names, with the limits of its usage policy (see the configuration notes). The check-in script `IdnoPlugins/Checkin/checkin.js` is plain DOM JavaScript, and `checkin.min.js` and the plugin's Grunt files are gone: a template or plugin that loaded `checkin.min.js` loads `checkin.js`.

A content type of yours keeps whatever page it registers for its addresses. To use the site's form and delete instead, register the addresses with `addContentEditRoute()` and `addContentDeleteRoute()` in your plugin's `registerPages()`:

```php
$routes = \Idno\Core\Idno::site()->routes();
$routes->addContentEditRoute('/recipe/edit/?', ContentType::class);
$routes->addContentEditRoute('/recipe/edit/:id/?', ContentType::class);
$routes->addContentDeleteRoute('/recipe/delete/:id/?', ContentType::class);
```

The form draws `entity/<YourEntityClass>/edit` and saves with your entity's `saveDataFromInput()`. Your `ContentType` subclass can say more, each with a default:

- `formTitle(Entity $entity)`: the page's title (`New <title>` for a new post, `Edit <title>` for a stored one).
- `formVariables(Entity $entity, \Closure $input)`: the template's variables (`['object' => $entity]`); `$input('name')` is a field of the request as text, or null when it has none.
- `newEntity()`: the post a new form describes (`createEntity()`). It is also built when the form is posted, so it must have no side effect: fetch a page or look something up in `formVariables()` instead.
- `protected $editWrapper`: whether the form is drawn inside `entity/editwrapper` (true).

What these pages do that a plugin's own edit page may not have: the form of a stored post is refused to a member who may not edit it (the save always was); an edit or delete address that names a post of another type, or an id that names no post, is the site's 404 page and stores nothing (a POST to `/status/edit/<an id no post has>` used to publish a new post: a client that makes a new post posts to the address without an id); a form that cannot be saved is drawn again with what was typed, at status 400; a new post's form is titled as new; after a delete the message is `<title> was deleted.`; a `GET` of a delete address, and `PUT`, `DELETE` and `PATCH` of either address, are the site's 404 page; an XHR `GET` of the form is the whole page; the page's name, in the body's classes and in the `page_class` of the `page/get` event, is `Idno\Pages\Entity\Edit` or `Idno\Pages\Entity\Delete`. The share page sends the member to the status form with what it found in the form's address, instead of drawing the form itself.

### Values from a request in a search

A request can send an array where a page expects text (`email[]=x`, `email[$gt]=a`, a JSON object). Pass such a value to a finder only after checking it is a string: `Entity::getByID()`, `getByUUID()`, `getBySlug()`, `getByShortURL()`, `User::getByEmail()`, `getByHandle()`, `getByProfileURL()`, `UnfurledUrl::getBySourceURL()` and the `Invitation` finders now return `false` for anything else. A search array of your own (`getObjects()`, `getFromX()`, `get()`) whose value for a field is an array must be a map made only of `$not`, `$in`, `$lt` and `$gt`: a plain list, an empty array, an unknown operator or an operator whose operand it cannot use (an empty `$in`) makes the search find nothing (it used to be dropped, leaving the rest of the query to run); `$lt`, `$gt` and `$not` with `0` or `''` now compare, with one warning in the log. Write `['$in' => $list]` where you meant "any of these".

`Idno\Entities\Invitation` is readable by administrators only now. Read or change one inside `Invitation::unrestricted(function () { ... })` when a visitor's request needs it (the registration page does), and compare a code with `Invitation::validate($email, $code)`, which checks every invitation for the address with `hash_equals()`.

A page reads a field it means as one text with `$this->getTextInput('name', $default = '')` (`\Idno\Core\Input::text()`): the string or number the request sent, else the default, so an array is an empty field and a validation message and not a server error.

### Reading uploaded files

Read the files of a request with `\Idno\Core\Idno::site()->currentPage()->uploads('photo')`, not `$_FILES` or `\Idno\Core\Input::getFiles()` (now deprecated). It works on a page a controller serves as well as on a legacy page, and returns a list of `\Idno\Http\Page\Upload`, one for each file, each with a `state` (check `received()`), a temporary `path`, a clean `name`, the `size`, the `type` the client declared and, when a file was not received, PHP's `error` code. A file your code fetched or renamed is added with `$page->attachUpload('media', \Idno\Http\Page\Upload::serverFile($path, $name, $type))`, which is how the Micropub controller hands a photo it downloaded to the content types. The declared type is now kept only when it is a plain `type/subtype` (lower case, parameters dropped); anything else is empty. `File::createFromFile()` works out an empty type only for an image (from the picture itself); any other file is stored with the type it was given, so pass the type when you know it.

A form that takes files can state the server's limits and check them in the browser with `{{ idno_include('forms/upload/limits', {kinds: ['MP3', 'WAV'], several: false}) }}` inside the form (leave `kinds` out for pictures, add `required: 'text'` when the form must carry a file). `\Idno\Core\Upload::maxFileSize()` is the largest file the server keeps, and `Upload::messageFor($upload->state, $upload->name, $upload->error)` is what to tell a member about a file that was not received. Refuse the whole save when a file was refused, so a post is never published without the file its author chose.

A delete page of your own ends with `$this->forwardAfterDelete($object)` instead of forwarding to the `Referer`: that sends the member back to where they came from unless that page was the deleted post (its edit page, say, which no longer exists), then to their drafts for a draft, else home. The shared edit footer (`entity/edit/footer`) draws a Delete control for a stored post the viewer may edit, so your edit template need not.

### Addresses the site decides at run time

A few pages are controller actions that the route table routes, because content types and plugins register patterns for them when the site starts: a post's permalink, its annotations, a member's profile and a content type's form and delete. The table holds a placeholder class for each pattern, which names the action that serves it. A plugin that registers core's placeholder for a pattern of its own (a content type's permalink, `Idno\Pages\Entity\View`) is served by the action, which receives the arguments the pattern captured, in order. A route of your own always answers first: these pages answer only addresses no route takes.

### Which content types the home page lists: the `homepage/types` event

The site's home page (`/`, with no search) lists every content type that is registered. To change that list, listen to the event `homepage/types`. The event's value is the list of registered content type classes (also in the event's data as `registered`); set a list of classes as the response to narrow it or put it in another order:

    \Idno\Core\Idno::site()->events()->addListener('homepage/types', function (\Idno\Core\Event $event) {
        $event->setResponse([\IdnoPlugins\Status\Status::class, \IdnoPlugins\Text\Entry::class]);
    });

* **A listener can only narrow or reorder.** Only classes of registered content types are kept, each once; anything else (a class that is not a content type, text, an empty list) is ignored, and if nothing is left the home page lists every type.
* **Everything that asks what the home page lists goes through it.** `Config::getHomepageContentTypes()` triggers the event and returns the answer: the home page's stream and the WebSub ping (which tells the hub about the home page's feed only for a post whose type is on it) both read it. A published entity that has no content type is on no home page, so with no plugin the ping no longer names the home feed for it (it used to name it for every entity).
* The bundled `HomepageTypes` plugin is a listener: it reads the stored setting `default_feed_content` (a list of category-title slugs such as `photos` and `statusupdates`, as before) and has the administrator's page at `/admin/homepage/`. Core no longer has the page or its template (`admin/homepage`); the plugin's is `homepagetypes/admin`. A plugin that extended `Idno\Pages\Admin\Homepage` stops the site booting until it is disabled.

### Replacing the home page: the `homepage/replace` event

To make the site's root something other than the stream (a static page, a landing page), do not take the root with a page of your own: listen to the event `homepage/replace`. `Idno\Http\Controller\Home\HomePages::home()` triggers it first, with two values in the event's data:

* `page`: the `Idno\Http\Page\PageContext` of the request (its input, owner, headers, the viewer's request);
* `renderer`: the `Idno\Http\Page\PageRenderer`, which draws a page and makes redirects and refusals.

A listener that sets a `Symfony\Component\HttpFoundation\Response` as the event's response gives the home page; anything else is ignored and the stream is drawn:

    function registerEventHooks()
    {
        \Idno\Core\Idno::site()->events()->addListener('homepage/replace', function (\Idno\Core\Event $event) {
            $data = $event->data();
            $user = \Idno\Core\Idno::site()->session()->currentUser();
            if (!$user) {
                // not for visitors: the stream stays
                return;
            }
            $event->setResponse($data['renderer']->page($data['page'], [
                'title' => 'Welcome back',
                'body'  => $data['renderer']->template('myplugin/welcome', ['user' => $user]),
            ]));
        });
    }

The rules:

* **The first `Response` wins.** Once a listener has set a `Response`, a later listener cannot replace it or erase it by setting its default (`false`): the event is triggered with a rule for the response it keeps, and `setResponse()` leaves an acceptable one alone. A listener that sets anything else (a string, `false`, `null`) is replaced by a later one, and an answer that is no `Response` is ignored. Give a priority to a listener that must come first.
* **Draw through the renderer.** Use `$renderer->page()`, `redirect()`, `denied()`, `notFound()` or `gone()` and return what they return. Do not `echo`, `exit`, call `header()` or `drawPage()`: nothing a listener draws is sent or ended by it, so the page's headers, caching and `kernel.terminate` still apply. Set what the page is about on the context first (`$page->setOwner()`, `$page->setPermalink()`, `$page->addHeader('Last-Modified', ...)`).
* **Respect the viewer's access, in two steps.** The site's own rule runs first, before the event: a visitor of a private site (a walled garden) is refused with the 403 page and never reaches your listener, unless a plugin made the home route public (`addPublicRoute('Idno\Pages\Homepage')`; that makes the home route public, whatever is put there). Then your listener answers for the viewer: it must check that this viewer may read what it puts in place of the stream (`canRead()` on an entity) and, when they may not, set no `Response`, so that the ordinary home page is served. Answer neither a refusal (it tells the viewer the page exists) nor a redirect to `/` (it asks for the same page again, for ever). On a private site whose home route is public, a static page with public access is shown to a visitor and one that is not public is not.
* **Only the site's root is replaced, and only the home page's own route.** The event is triggered by the home page's controller for `/` (with any query, in any template type), not for `/content/<types>`, which stays the stream, nor for the feeds, the search and the tag pages. A page of yours that extends the deprecated `Idno\Pages\Homepage` shell and took the root with `hijackRoute()` is not replaced either: it asked to be the home page, and keeps it. A site in a subdirectory, and a request for `/index.php`, are the root.
* **A listener that throws fails the page**, as a page that throws does: the 500 page, with the exception reported once. A listener that answers something that is no `Response` is ignored.
* **The event is counted.** The site's statistics count `event.homepage/replace` on every request for the root, whether or not a listener answers.

The bundled StaticPages plugin works this way: `IdnoPlugins\StaticPages\Pages\Homepage` (a subclass of the shell that hijacked the root) is gone, and `IdnoPlugins\StaticPages\HomepageReplacement` answers the event. What changes for the page a static home page serves: the body class and the `page_class` of the page's events (`page/ready`, `page/head`, `page/get`) are `idno_pages_homepage` and `Idno\Pages\Homepage`, where they were `idnoplugins_staticpages_pages_homepage` and `IdnoPlugins\StaticPages\Pages\Homepage`: a theme that styled the home page by the old body class, or a listener that filtered on the old `page_class`, must use the new names. A chosen page the viewer may not read (private, in a group they are not in, a draft that is not theirs) now gives the ordinary home page; the old class redirected to `/`, which for a visitor was an endless redirect. A page that is gone, or is no static page, is unset when an administrator asks for the home page, and the stream is served with no redirect.

### Whether a request is secure

`Page::sslGatekeeper()` and `Config::hasSSL()` no longer redirect: `sslGatekeeper()` is deprecated and does nothing, and `hasSSL()` and the `force_ssl` and `ignore_ssl_gatekeeper` settings are gone. Redirect http to https in the web server or proxy.

`Page::isSSL()` and `ControllerPage::isSecure()` answer from one function, `Idno\Http\TrustedProxies::isSecure()`. A site that sets the boot setting `trusted_proxies` (the proxies whose `X-Forwarded-Proto` and `X-Forwarded-Port` are believed) gets Symfony's rule: the server's own `HTTPS`, or `X-Forwarded-Proto` from a listed proxy. A site that sets nothing gets the rule `isSSL()` always had (`HTTPS` `1` or `on`, port 443, or `X-Forwarded-Proto: https` from anyone), so a plugin that called `Page::isSSL()` sees no change there. The setting is never stored: `Idno\Core\Config` drops `trusted_proxies` from the stored settings. A plugin that reads `$_SERVER['HTTP_X_FORWARDED_PROTO']` or `HTTP_X_FORWARDED_PORT` itself decides for itself and should call `Page::isSSL()` instead.

### The static helpers of `Idno\Pages\Session\Login`

`Idno\Pages\Session\Login` is no page any more (it is a `final` class that holds the helpers below and nothing else; its page moved to `SessionController`) and `Idno\Pages\Session\Logout` is deleted. A plugin that extends either class stops the site booting until it is disabled. A single sign-on plugin that replaced the login page with `hijackRoute('/session/login', YourPage::class)` still does, in every spelling of the address, while the Legacy pages plugin is enabled; a controller of your own on another address, linked from the login page's template, needs nothing enabled. The events `login/success`, `login/failure`, `login/failure/nouser` and `logout/success` fire as before. What differs: a GET or HEAD of `/session/logout`, a PUT or DELETE of either address are the site's 404 page (a GET of the logout was an empty page), and a request with a malformed `Host` is refused with a 400; an XHR GET of the login page gets the headers of the same request that is not XHR, and an XHR logout is sent the caching lines of every XHR POST (two `Cache-Control` lines; it was one); the JSON `{"location": ...}` a signed request is given is sent as `application/json`; an XHR POST of either page with a missing or wrong form token is the site's 403 page (it ended with an empty answer), and a login field that is not text (`email[]=bob`) is a failed login, no longer the 500 page of a PHP error.

`Idno\Pages\Session\CurrentUser` is deleted too (a plugin that extends it stops the site booting until it is disabled); `/currentUser` is served by `CurrentUserController`, GET and POST as before; a legacy page of yours registered for the address takes it only while the Legacy pages plugin is enabled. A PUT or DELETE of it is the site's 404 page, a request with a malformed `Host` is refused with a 400, an XHR GET gets the headers of the same request that is not XHR, and an XHR POST with a missing or wrong form token is the site's 403 page.

`Idno\Pages\Account\Register` is deleted as well (a plugin that extends it stops the site booting until it is disabled); `/account/register` is served by `RegistrationController`; a legacy page of yours registered for the address takes it only while the Legacy pages plugin is enabled. The events `user/register/validate` and `site/newuser` fire as before, in the same order (`site/newuser` inside the database step that saves the account and uses up the invitation). What differs: a JSONP request (`?_t=jsonp`) is answered as the HTML settings page, as every page under `/account` is, where it was the JSONP shell, a script any other site could load; an XHR GET gets the headers of the same request that is not XHR; an XHR POST with a missing or wrong form token is the site's 403 page; a PUT or DELETE is the site's 404 page, and a request with a malformed `Host` is refused with a 400. The page is drawn through `PageRenderer::pageInExactShell()`, in the site's own shell, and answers no `Content-Length`, as before.

`Idno\Pages\Account\Password` and `Idno\Pages\Account\Password\Reset` (the pages that ask for a password reset link and set the new password) are deleted too (a plugin that extends either stops the site booting until it is disabled); `/account/password` and `/account/password/reset` are served by `PasswordResetController`; a legacy page of yours registered for the address takes it only while the Legacy pages plugin is enabled. The mail, its link and the events are as they were. What differs: an XHR GET gets the headers of the same request that is not XHR; an XHR POST with a missing or wrong form token is the site's 403 page; a PUT and a DELETE are the site's 404 page and a request with a malformed `Host` is refused with a 400 (the legacy pages drew the form for a malformed `Host`, and answered a PUT or DELETE with the 403 of a missing token, or with 501 when it had one); the request page's redirect after a POST uses the site's display address, as the reset page's do, where it used the configured one. A member who is signed in is sent to the home page with a message, from either page and for a GET or a POST, where the legacy pages answered the 403 page; nothing is changed. A request for a type other than the web page keeps it in the address it is sent to (`?_t=json`), and a script's POST, which cannot follow a redirect, is answered with an empty 200 (the registration page does the same), where it was the 403 page. Both forms are drawn through `PageRenderer::pageInExactShell()`, in the site's own shell.

`Login::sanitizeRedirectUrl($url)` is deprecated: call `Idno\Http\RedirectTarget::sanitize($url, $siteUrl)`, which takes the site's address as its second argument (`Idno::site()->config()->getDisplayURL()`) and needs no legacy application. `Login::throttleAttempt($key)` and `Login::throttleReset($key)` are deprecated: call `attempt($key)` and `reset($key)` of the `Idno\Security\LoginAttempts` service. `Login::throttleKeyFor($user)` is unchanged. They still work and give the same answers, with one change to the redirect rule: `RedirectTarget::sanitize()` (and so `Login::sanitizeRedirectUrl()`) now answers the site's address for an address with user information before the host (`https://user@site.example/`), which used to be kept, and makes an `http://` address of the site's own host `https://` (the rest kept) when the site is https: when either the configured `url` or the current request is. An `https://` address is never made `http://`. `RedirectTarget::sanitize()` takes the configured address as an optional third argument; `Login::sanitizeRedirectUrl()` passes it.

## Templates, themes and mail

### Templates

Idno's own templates, and those of its bundled plugins, are Twig templates. Yours do not have to be: a `.tpl.php` template of a plugin or a theme keeps working for the whole 2.x series, and is not drawn any differently. This page tells you what still works without any change, what changed for a PHP template that one of core's Twig templates draws, and how to convert a template of your own to Twig. Support for `.tpl.php` templates ends in Idno 3.0.

For the template cascade, the template types and the list of Twig helpers, see [Templates in Idno](../templating/index.md).

#### What still works without converting

* A `.tpl.php` file in your plugin's or theme's `templates/<type>/` folder, with the name of a template core draws, replaces it. Within the cascade the order is the template type, then the folder, then the format, so your `.tpl.php` file still beats core's Twig file of the same name and type (a Twig file beats a `.tpl.php` file only when both are in the same folder).
* `extendTemplate()`, `prependTemplate()`, `replaceTemplate()` and `extendTemplateWithContent()`, and the `[Extensions]` and `[Prepend Extensions]` sections of a theme's `theme.ini`, apply to a template whether it is a Twig file or a PHP file, and whether the extension is one or the other.
* `$this->draw('some/name')` in your PHP template draws core's Twig file of that name.
* A `templates/modern/` folder is still drawn before `default` on web pages for one release, and the first file drawn in a request logs a deprecation line. Move its files to `templates/default/`; the `modern` type is removed in 3.0.

What changed is the object a PHP template gets when a core **Twig** template draws it. The Twig template draws it on a copy of the page's template object, so `$this` in your file is that copy:

* what you set with `$this->__([...])` is not left on the template for the templates drawn after yours (pass the value explicitly, or draw the template that needs it from yours);
* what you register with `extendTemplate()` and the other methods on `$this` inside such a file is lost with the copy: register in your plugin's `registerPages()` (or your theme's `theme.ini`), as the documentation always said.

A theme or plugin that overrides a core template with its own copy keeps drawing that copy, which may use sentences Idno has since made whole or words it has since translated. Copy the current core template again and re-apply your changes to it; compare the two files to see what moved.

Code that `include`s a core template by its file path no longer finds a `.tpl.php` file there: draw it by name.

#### Converting a `.tpl.php` template to Twig

##### Where the file goes

Put the Twig file in the same place as the PHP file, with the extension `.html.twig`: `templates/<type>/<name>.html.twig`. The plain-text mail type, `email-text`, uses `.txt.twig`, in which nothing is escaped. If both files are in one folder the Twig file is drawn, so you can keep the PHP file beside it until you are sure of the port, and then delete it. Twig is compiled into the cache: after you install or change a Twig file on a production site, clear the cache (`php bin/console cache:clear`, or delete `var/cache/`).

##### An example

This is the template of a note (the Status plugin's `entity/Status`), as a PHP template:

    <?php
        $tags = '';
        $rel = '';
    if (!empty($vars['object']->tags)) {
        $tags = $this->__(['tags' => $vars['object']->tags])->draw('forms/output/tags');
    }
    ?>
    <div class="idno-entry-content">
    <p class="p-name e-content entry-content"><?= nl2br($this->parseURLs($this->parseHashtags($this->parseUsers(htmlentities(html_entity_decode($vars['object']->body), ENT_QUOTES, 'UTF-8') . $tags, $vars['object']->inreplyto)), $rel)) ?></p>
    </div>
    <?php

    // Render cached link preview if available (server-side, no JS needed)
    if (!empty($vars['object']->link_preview) && empty($vars['object']->hide_preview)) {
        echo $this->__(['preview' => $vars['object']->link_preview])->draw('entity/LinkPreviewCard');
    } elseif (!substr_count(strtolower($vars['object']->body), '<img')) {
        // Embed known media types (YouTube, Vimeo, etc.) -- no JS unfurl fallback
        echo $this->draw('entity/content/embed');
    }

and as a Twig template:

    {# A note: its text is read as plain text (character references decoded, then escaped), linked, and followed by its tags; line breaks become <br />. #}{% set post_tags = entity_value(object, 'tags') %}{% set tags_html = post_tags ? idno_include('forms/output/tags', {tags: post_tags}) : '' %}{% set note_text %}{{ entity_value(object, 'body')|decode_entities }}{{ tags_html }}{% endset %}<div class="idno-entry-content">
    <p class="p-name e-content entry-content">{{ note_text|parse_users(entity_value(object, 'inreplyto'))|parse_hashtags|parse_urls|nl2br }}</p>
    </div>
    {% if entity_value(object, 'link_preview') and not entity_value(object, 'hide_preview') %}{{ idno_include('entity/LinkPreviewCard', {preview: entity_value(object, 'link_preview')}) }}{% elseif '<img' not in ((entity_value(object, 'body') ?? '')|lower) %}{{ idno_include('entity/content/embed') }}{% endif %}

The two draw the same markup for the same note (a test of Idno's own suite draws both and compares them). Every variable of the PHP template's `$vars` is a Twig variable of its own name (`object`, not `$vars['object']`).

##### The rules

* **Drawing another template.** `$this->draw('x')` is `{{ idno_include('x') }}`: the template type, then `default`, either kind of file, with the extensions plugins and themes registered. `$this->__(['a' => 1])->draw('x')` is `{{ idno_include('x', {a: 1}) }}`. The included template gets your variables and the ones you pass, and draws on a copy, so it cannot change yours; and a variable that a later template only saw because an earlier `__()` left it on the template object must now be passed.
* **Translating.** `\Idno\Core\Idno::site()->language()->_('Posted by %s', [$name])` is `{{ t('Posted by %s', [name]) }}`. A string that holds markup is `{{ t_html('Posted by <a href="%s">%s</a>', [url|http_url, name]) }}`: the string is trusted as markup and everything you put into it is escaped. Because the translation is trusted, the first argument of `t_html()` must be a string you wrote in the template, never a variable or a concatenation. `php bin/console build-lang all` also finds only the strings written in the template.
* **Escaping.** A `.html.twig` template escapes everything it prints. Remove your `htmlspecialchars()` calls. Use `|raw` only for HTML your own code built and escaped, or that `sanitize_html` purified (`{{ body|sanitize_html }}` already is markup and needs no `|raw`). `|raw` on a title, a comment, an address or any other value a member or another site supplied is a security hole: it switches the escaping off for that value.
* **Addresses from outside.** An address that a member or another site supplied goes through `|http_url` where it is an `href` or `src`: `<a href="{{ url|http_url }}">`. It gives the address when it is http or https and an empty string otherwise, so a `javascript:` address cannot run.
* **Values in a script.** Inside an inline `<script>`, `|e('js')` belongs INSIDE a quoted JavaScript string: `var title = '{{ title|e('js') }}';`. Outside a string, `{{ x|e('js') }}` is not a JavaScript value. To print a whole value (a number, a list, an object), encode it as JSON in the template and print the result with `|raw`, the one other place `|raw` is right: `var data = {{ value|json_encode(constant('JSON_HEX_TAG') b-or constant('JSON_HEX_AMP') b-or constant('JSON_HEX_APOS') b-or constant('JSON_HEX_QUOT'))|raw }};`. The four flags turn `<`, `>`, `&`, `'` and `"` into escapes JSON allows, so no value can end the script element or the attribute. This is the form core's own templates use. `js_string(value)` is for a double-quoted attribute that holds JavaScript (`onclick="go({{ js_string(x) }})"`), never for the inside of a `<script>`. Idno's test suite lists every `|raw` of core and the bundled plugins with its reason (`raw-allowlist.php`); that list is how Idno checks its own templates, and nothing in it runs against your plugin: it is advice, and the reason to ask of each `|raw` you write.
* **Entity attributes.** A stored attribute of an entity is read with `entity_value(object, 'body')`. A method is called explicitly: `object.getTitle()`. Do not write `object.body`: Twig would call a method named `body()` or `getBody()` if the entity has one.
* **The site and the request.** A Twig template has no `Idno::site()`, no superglobal and no static call. What it needs is a variable your page passes, or a function from the list of helpers in [Templates in Idno](../templating/index.md#helpers) (`site_url()`, `current_user()`, `setting()`, `form_token()`, ...).
* **Whitespace.** PHP drops the newline after `?>`; Twig keeps the newline after `}}`. Use `-}}` where text must run into a tag.

##### Extending core's shell

A page shell (`shell`, `account-shell`, `admin-shell`) has four blocks: `head`, `nav`, `content` and `footer`. A Twig file of your plugin or theme extends core's own copy and replaces one:

    {% extends '@core/default/shell.html.twig' %}
    {% block nav %}<nav>My navigation</nav>{% endblock %}

`@core/default/<name>.html.twig` is core's file, which a file of yours with the same name cannot extend by its plain name (that would extend itself).

#### How templates are drawn now

Templates are found and drawn by `Idno\Templating` (a cascade of directories, a locator and a renderer, container services); `Idno\Core\DefaultTemplate` is still what `Idno::site()->template()` returns, and `draw()`, `__()`, `extendTemplate()`, `prependTemplate()`, `replaceTemplate()`, `extendTemplateWithContent()`, `setTemplateType()`, `templateTypeExists()` and `drawPage()` keep their signatures and what they draw. What differs:

* **`Idno\Core\HybridTwigTemplate` is gone.** It could draw Twig files, and no template of Idno or its bundled plugins was one. A `template` setting that names it (in any case, with or without the leading backslash) now gives `DefaultTemplate`, and the old class name stays as an alias of `DefaultTemplate` for one release, for a class that extends it. The Twig cache it kept in `twig/` under the upload path is no longer written: you can delete that directory.
* **Device template types are gone.** Idno no longer looks at the `User-Agent` header to choose a template type (`android`, `iphone`, `ipad`, `blackberry`, ... and `Bonita\Main::detectDevice()` and `Templates::detectTemplateType()`, which no template directory ever matched). A request names its type with `?_t=`, as before; a `_t` that is not a plain value (`?_t[]=x`) asks for no type, where it used to be a server error.
* **`Bonita\Main::additionalPath()` still works.** It, `getPaths()` and `getAdditionalPaths()` now forward to the container's `Idno\Templating\TemplateCascade`: a directory added is searched before the ones added earlier, and Idno's own directory is always the last one, in a command-line process (the queue worker) too. `Bonita\Main::$additionalPaths`, `$cache` and `cached()` are removed (nothing set the cache). `additionalPath()`, `getPaths()` and `getAdditionalPaths()` need the booted kernel: called before it boots (from a script that calls them before `Idno/start.php` has booted it), they throw a `\LogicException` ("The service container has not been set"), where they used to store the path in a static array that `Bonita\Main::$additionalPaths` held. A plugin or a theme does not call it: every enabled plugin's directory and the theme's directory are added when they load, after the kernel has booted. Code that reads `Bonita\Main::$additionalPaths` calls `Bonita\Main::getAdditionalPaths()` instead.
* **`$template->extensions`, `prepends`, `replacements` and `rendered_extensions`** are read-only views of the registrations (arrays, as before, and `isset()` and `empty()` on them and on a key of them work as they did); register through `extendTemplate()` and the other methods. Writing one (`$template->extensions = [...]`) no longer changes the registrations: it stores a template variable of that name, and changing a key in place (`$template->extensions['x'][] = 'y'`) is a PHP notice. A template class that extends `DefaultTemplate` need not call its constructor to register or draw. A template object copied with `clone` has registrations of its own, as it always had.
* **`Templates::$trace` is `Idno\Templating\TemplateRenderer::$trace`**, the hook the test environment uses to record each template a draw looks for.
* **The look of a site with no theme changes to Idno 2026.** Idno 2026 (the look that was the `Twenty26` theme) is core's own: its templates are the `default` templates of core and of the bundled plugins, and its style sheet and script are `css/idno-2026.min.css` and `js/idno-2026.min.js` (they were `Themes/Twenty26/dist/modern.min.css` and `.js`; a page or template of yours that links the old addresses must change them). The `Themes/Twenty26` directory is gone, `Themes/` holds only the themes you install, and the themes page lists "Idno 2026 (built in)" and them. A site whose `theme` setting is `Twenty26` is unchanged: the name is resolved to the built-in look when the site loads, and nothing is saved or announced. A site with a retired theme is told once and saved as having no theme. The page for a member's drafts, `/drafts/`, is now a page of core and no longer needs the theme. A `?_t=` that was added to the address of a search that forwards to the home page (`_t=modern`) is gone.
* **The `modern` template type is deprecated.** It was the type of the Twenty26 theme's templates. A `templates/modern/` directory of a third-party plugin or theme still works for this release (the only template types are single words: `?_t=classic/` or any type with a slash is refused, and a request cannot select the mail types `email` and `email-text`): its files are drawn before the `default` ones on web pages, and the first one drawn in a request logs one `Deprecated:` line in the log that names it. Move its files to `templates/default/`, where they override core's like any other; the `modern` type is removed in 3.0. `?_t=modern` is the same as the default type. `getTemplateType()` now returns `default` where it returned `modern` on a Twenty26 site, so a plugin that tests for `modern` must test for `default`; what a plugin registered for the type `modern` (`extendTemplate($name, $extension, false, 'modern')`, `replaceTemplate($name, $replacement, 'modern')`) is applied to web pages for this release, instead of what the plugin registered for `default` for the same template name, with its own `Deprecated:` line in the log (once a request).
* **Feeds, JSON, ActivityPub, KML and mail keep the entity templates they always drew.** Those types fell back to core's `default` templates, which were the Bootstrap-era ones; now that `default` is Idno 2026, those templates live in `templates/classic/` (core's and each bundled plugin's), which these types try after their own and before `default`. A web page never draws `classic`, and `?_t=classic` is refused. A third-party plugin that overrode one of those `default` entity templates to change what a feed or a mail contains must now override it for the type (`templates/rss/`, `templates/email/`, ...), or in `templates/classic/` of its own: `classic` is tried before a plugin's `default`.
* **JSON on `/admin/` and `/account/` pages is JSON.** The settings shell those URLs use applies to web pages and to JSONP only; a request for `?_t=json` (or any other type but `jsonp`) on one of them is drawn with the shell of its own type, where it used to get the settings shell's HTML. `?_t=jsonp` on those URLs still returns the HTML settings shell, in any letter case: a JSONP page is a script any site can load, and these pages hold the account's and the site's settings. The JSON of a settings page holds what its HTML form holds (form tokens, field descriptions, lists the page shows) and is subject to the same login and admin checks.
* **A template type with no shell of its own now ends at Idno 2026's shell.** `classic/shell` and `classic/settings-shell` (the Bootstrap-era shells) are deleted, so a type whose directory has no `shell` (a third-party type, or `email-text`, which has none) falls back through `classic` to `default/shell`, the Idno 2026 shell, where it used to draw the Bootstrap one. Core's own types all have a shell of their own except `email-text`, which no core path draws a shell for (its mails are the templates of `email-text/`), so no core output changes; a third-party type that relied on the fallback must add its own `shell`.
* **Run `php bin/console cache:warmup` after an update, as the web server's user.** It compiles every Twig template of core, the bundled plugins and the themes into `var/cache/` (the compiled templates are kept for each build, so an update starts with none). Without it each template is compiled the first time a page draws it. If the web server cannot write the cache directory (run as another user, or a read-only file system), pages still draw: Twig compiles in memory, which is slower, and the log gets one `Twig could not write its compiled template cache` line a process.
* **`__()` no longer changes the template.** `$template->__(['templateType' => 'x'])`, `['vars' => ...]` and `['fallbackToDefault' => false]` used to set the template object's own properties of those names (with no check of the type). They are now template variables like any other, and the object's type, fallback and variables change only through `setTemplateType()` and the other methods. Code that changed the type through `__()` must call `setTemplateType()`.
* **A theme's `chrome/manifest` template no longer applies.** The web app manifest (`/chrome/manifest.json`) is built by the controller that serves it, and no template is drawn. The page's output is the same JSON.
* **No core template sends an HTTP header.** `shell/headers` has no file of its own any more; the shells still draw it, so it stays a place for a plugin to extend (an extension that calls `header()` still runs). `Content-type: text/html` and `Access-Control-Allow-Origin: *` are sent by `DefaultTemplate::drawPage()` for the default type, the simple shell's headers (and its webmention `Link`) by the pages that draw that shell, and `text/plain` of `robots.txt` by its page. The header values are what they were. A third-party page or theme that draws `shell` (or `admin-shell`, `account-shell`) itself with `draw()`, not through `drawPage()`, no longer gets those two headers from the template: call `$template->sendShellHeaders()` before drawing it (the page that draws `shell/simple` calls `$template->sendSimpleShellHeaders()`). Core's two headers are now sent before a plugin's `shell/headers` extension runs, so an extension that sends a header of the same name replaces core's (it used to be replaced by it). `Actions::createLink()`, `createForm()`, `DefaultTemplate::drawSyndication()` and `drawPagination()` draw on a copy of the template object: the variables of a link or form (`url`, `label`, `class`, `title`, `data`, `body`, `action`...) no longer stay on the site's template object, so a later template (or a JSON page) no longer sees them. The only variables they still publish on it are the ones a page's JSON output has: `items_per_page` (pagination) and `services`, `content_type` and `posseLinks` (the syndication control); `createForm()` now posts to the address it is given.
* **A Twig template reads only the settings on an allow-list.** `setting('name')` returns the value for the names that core's and the bundled plugins' templates use (the site's title, description and address, who may register, the hub, the mail host and port, and the like: `Idno\Legacy\LegacyTemplateHelpers::TEMPLATE_SETTINGS`) and null for every other name, including the database settings, `uploadpath`, `oops_notify`, and anything that looks like a password, key or token. A third-party plugin that reads a setting of its own from a Twig template calls `\Idno\Core\Idno::container()->get(\Idno\Templating\TemplateHelpers::class)->allowSettings('my_plugin_setting', ...)` once, from its `registerPages()`; a name that looks like a secret is refused with an `\InvalidArgumentException`, so pass such a value to the template as a variable from your page.
* **`render()` and `controller()` are not available in Twig templates.** TwigBundle's HTTP kernel extension is removed (a template draws no other request); `path()` of Symfony's routing stays.
* **Every template of Idno and of its bundled plugins is now a Twig file.** The page shells (`shell`, `account-shell`, `admin-shell`, `settings-shell` and the partials under `shell/`), the entity, annotation, content, stream, draft and error templates, everything under `forms/`, `account/` and `admin/`, the mail templates, and the templates of the bundled plugins. A `.tpl.php` file of your plugin or theme with the same name still replaces core's, is given the page's variables as before, and the template extensions you register (`extendTemplate()`, `prependTemplate()`, `replaceTemplate()`, `extendTemplateWithContent()`) still apply to it. Anything a visitor or member supplied is now escaped where the old template printed it as it was, so a `.tpl.php` copy of a core template should do the same (see [Permissions and escaping](security.md)). A plain-text mail (`.txt.twig`) is not escaped, so print only text in it.
* **Templates nothing drew are gone**, including the first-run helper robot (`Idno\Core\HelperRobot`, `/robot/remove`, `robot/wizard`, `robot/post`). The Bootstrap-era style sheets and scripts of the look Idno 2026 replaced are deleted. A theme that linked them styles its own.
* **`frontend/` is not served.** It holds the sources of Idno 2026's style sheet and script (Vite and Tailwind CSS), and the shipped web server configurations refuse it, like `config/`.
* **Run `php bin/console cache:warmup` after you install a plugin or a theme that has `.twig` files**, as the web server's user. It compiles every Twig template into `var/cache/`; without it the first request compiles them.

#### The built-in look loads no jQuery

Idno 2026 (the built-in look) loads one script, `js/idno-2026.min.js`; no template of it calls jQuery or a plugin of it, and no page of the site loads jQuery (the onboarding pages, the last that did, are gone). What changes for plugins and themes that override templates of the look:

* **Assets deleted.** `templates/default/assets/mediaelementplayer.html.twig` and `templates/default/assets/fitvids.html.twig` (the MediaElement.js player and the FitVids jQuery plugin, `vendor/npm-asset/vanilla-fitvids/jquery.fitvids.js`, which every page loaded), the Media plugin's `IdnoPlugins/Media/external/wavesurfer/` (the whole vendored WaveSurfer library), `IdnoPlugins/Media/templates/default/media/shell/head.html.twig` and `IdnoPlugins/Media/templates/default/media/shell/footer.html.twig` (the plugin no longer extends `shell/head` and `shell/footer`), `templates/default/js/mentions.html.twig` (a commented-out script: the @-mention autocomplete is in the look's script) and `js/src/Idno.js` (an unused source file). The default of the `assets` setting is now empty; a stored `assets` entry that names a deleted template draws nothing. The Photo plugin no longer registers the `exif-js` script on every page.
* **Media player.** An audio or video post plays in the browser's own `<audio controls>` / `<video controls>` element, with the file's address in `src`. The waveform is gone. A theme that styled `.waveform-player`, `.audio-play-button` or `.known-media-element` can drop those rules.
* **Static pages are edited as source.** The page's body is a plain `<textarea name="body">` of HTML, not a rich-text editor: the editor only keeps the markup it knows and would rewrite a page that holds a form, an `id`, a `<style>` block or a frame. The stored body is exactly what was typed. A browser submits a text area's line breaks as CRLF, so a page saved from this form stores CRLF line breaks; it renders the same. The TinyMCE script that form used to start is gone.
* **Cancel buttons** of the Media, RSVP and static page forms are links back to the post or the home page (the `hideContentCreateForm()` they called does not exist).
* A template of your own that still calls `$(...)` in the built-in look does nothing; write it in plain DOM JavaScript or Alpine. The Composer packages `npm-asset/mediaelement`, `npm-asset/exif-js`, `npm-asset/vanilla-fitvids`, `npm-asset/tinymce--tinymce-jquery` and `tinymce/tinymce` are removed from `composer.json` (and with them `vendor/npm-asset/mediaelement/`, `vendor/npm-asset/exif-js/`, `vendor/npm-asset/vanilla-fitvids/`, `vendor/npm-asset/tinymce--tinymce-jquery/` and `vendor/tinymce/`); a third-party plugin that loads one of them must require it itself. `npm-asset/jquery` stays for the onboarding shell.

### Writing a mail

A mail is two short Twig files, `templates/email/<name>.html.twig` and `templates/email-text/<name>.txt.twig`, written with the same parts (`idno_include('parts/paragraph', {text: ...})`; the parts are `heading`, `paragraph`, `button`, `quote`, `rows` and `code`, and each escapes what it is given), and the shell of each puts them in the mail. The HTML file says what the mail is with `{% do mail_describe({subject: ..., preheader: ..., reason: ...}) %}`, and `$email->setBodyFromTemplate('your/name', $vars)` writes both bodies and the subject. Build every link from `site_url()`, never from the request. `setHTMLBodyFromTemplate()` and `setTextBodyFromTemplate()` still work, and a `.tpl.php` mail template of your plugin or theme still replaces core's; it is placed in core's shell. `Email::isConfigured()`, `failureKind()` and `explanation()` tell a page whether mail can be sent and why it was not.

### Sending mail

`Idno\Core\Email` is now an adapter over Symfony Mime and Symfony Mailer. Its methods (`setSubject()`, `setFrom()`, `addTo()`, `addBcc()`, `setReplyTo()`, `setHTMLBody()`, `setHTMLBodyFromTemplate()`, `setTextBody()`, `setTextBodyFromTemplate()`, `send()`) and the number `send()` returns are unchanged. What differs:

* **`Email::$message` and the `email/send` event carry a `Symfony\Component\Mime\Email`, not a `Swift_Message`.** The event is triggered with the `Idno\Core\Email` as its data and the message as the value a listener may replace: a listener that returns another `Symfony\Component\Mime\Email` replaces the message; anything else it returns is ignored. A plugin that called `Swift_Message` or `Swift_Mailer` methods on it, or built a `Swift_Message` itself, must be changed to the Symfony Mime API (`->subject()`, `->html()`, `->text()`, `->addTo()`, and so on); the `swiftmailer/swiftmailer` package is no longer installed.
* **`send()` counts the To and Bcc recipients** (the adapter has no Cc, so this is every recipient it can add). With `smtp_secure` `tls` on port 465, SwiftMailer tried STARTTLS on a plain connection, as Idno still does (a server that expects TLS at once on 465 never worked with `tls`; use `ssl` for it). One difference remains, in a case where both fail: with `tls`, a server that does not offer STARTTLS used to be sent the STARTTLS command anyway and refused; Idno stops without sending it. The connection and every read of it now give up after 30 seconds (SwiftMailer's own bound).
* **`Email::lastFailure()`** says why the last `send()` returned 0, in a fixed vocabulary: `settings: <name>` (a mail setting cannot be used), `message` (an address or name was refused, or the message has no sender or body) or `transport` (the mail could not be delivered). The admin test mail page uses it to name a bad setting.
* **A host stored as `ssl://host` or `tls://host` is refused when the email settings form is next saved.** Mail keeps being sent with the stored value (encrypted from the first byte) until then. When you save the form, enter the bare host name, choose Security "TLS (port 465)" and the port, and send a test email.
* **A refused address does not throw.** An address or a name with a line break in it, or one that is not an address, makes the message refuse to be sent: the setter does not throw, `send()` returns 0 and logs `Error sending mail: <exception class>`.
* **Failures log the class of the error only.** The message of a transport's exception can quote the SMTP server and the user name, so it is never written to the log.
* **New code** that sends mail asks for `Symfony\Component\Mailer\MailerInterface` from the container (the service is not shared: it is built at each fetch from the settings as this process last loaded them: a change an administrator saves reaches the next mail of the web requests that follow, and a queue worker's mails only when the worker next starts, which it does itself every hour). It needs the site booted, because the settings are stored in the database.
* `egulias/email-validator` and `doctrine/lexer` are still installed, as dependencies of Symfony Mailer.

## Translations and counted strings

Idno can now choose the right plural form for a count: `Idno::site()->language()->plural('%d star', '%d stars', $n)`, `TemplateTranslation::plural()` and `{{ t_plural('%d star', '%d stars', n) }}` in a template. See [Languages](../languages/index.md#counted-strings).

* If you subclass `Idno\Core\Translation` (or `ArrayKeyTranslation`) nothing is required: `getPluralForms(string $singular, string $plural): ?array` returns `null` and `locales(): array` returns `[]` unless you override them, and a counted string then follows the English rule. Override `getPluralForms()` to return the forms of a counted string, in the order of the language's rule, and `locales()` to list the locales you have strings for.
* If you implement `Idno\Templating\TemplateTranslation` (a test double, for example) it has two more methods: `plural(string $singular, string $plural, int $count, array $subs = []): string` and `locale(): string`, the locale whose core catalogue serves the page (`en_US` when none does).
* A `.mo` file gives plain strings only: a plural row in one is left out. Ship the `.po` file, which Idno reads first.
* A `.po` entry marked fuzzy or with a `msgctxt` is not used.

* A plugin's catalogue for a language Idno does not ship is used when the site's language is set to that language, or when a visitor's browser lists neither English nor any language Idno ships (the first language in the list is then used). A list that holds English or a language Idno ships takes the first of those, and your plugin's strings for a language that comes after it are not used.

### Translating your plugin into the languages Idno ships

Idno ships in nine languages besides English (`sw_KE`, `es_ES`, `fr_FR`, `de_DE`, `nl_NL`, `ja_JP`, `ko_KR`, `ms_MY`, `zh_CN`), and the site's administrator can choose one for the whole site. Nothing is required of your plugin, but its pages show English words until you translate them.

* **A plugin that comes with Idno** (it has a `!IdnoPlugins/<Name>` line in `.gitignore`) gets a catalogue for each of the nine, marked as machine-translated, when you run `php bin/console build-lang plugin:Name`; they start empty, and `php bin/console idno:translations:check <locale> --complete` expects every string filled in. The catalogues are `IdnoPlugins/<Name>/languages/<locale>/LC_MESSAGES/<name>.po`, and the template is `<name>.pot` in the same `languages/` folder. Register the domain in `registerTranslations()` as before.
* **A plugin you distribute yourself** gets the template from `build-lang plugin:Name`; the languages are the ones you add. Put a `.po` for each in `languages/<locale>/LC_MESSAGES/<domain>.po`.
* **Write whole sentences.** One sentence is one string with a placeholder for each value (`%s liked this post`); a label with a colon carries its colon (`Location:`); a count is `plural()` or `{{ t_plural(...) }}`; a date a person reads is `{{ date|local_date('M j, Y') }}` in Twig and `Idno::site()->language()->localDate($when, 'M j, Y')` in a `.tpl.php` template. [Writing sentences translators can use](../languages/index.md#writing-sentences-translators-can-use) has the rules and the reasons.
* **The page's language.** `Idno::site()->language()->getLanguage()` is the locale of the request, and `htmlTag()` is the tag the page shows in `<html lang>` (`en` when the core catalogue does not serve the locale, as for a language only your plugin translates). The template variable `lang` is that tag; the `lang` setting is no longer read.
* **A catalogue you ship for core's own strings** (a language Idno does not ship) goes in a catalogue of the `idno` domain: see [A language pack](../languages/index.md#a-language-pack-a-language-idno-does-not-ship).
* **Category addresses.** A content type's address and its `idno-<slug>` class come from the English `$category_title` or `$title`, so write them as plain English string literals; the translated name is only what is displayed.

### A content type's address no longer follows the translation

The address of your content type (`/content/<slug>/`), the `idno-<slug>` class on its entries and its feed addresses are built from the English `$category_title` (or `$title` when there is none), in every language. Before, they were built from the translated title, so a reader in another language saw another address. The translated title is still what is shown. Nothing needs changing unless a style or a script of yours relied on a translated class name; an old translated address still finds your content type. `ContentType::categoryTitleSlugToClass()`, `categoryTitleSlugToFriendlyName()` and `categoryTitleSlugsToFriendlyName()` are gone (nothing used them); `categoryTitleToClasses()` and `categoryTitleToClass()` find a type by its English name, its aliases or its name in any language.

### Translation classes

`Idno\Core\Language` keeps `_()`, `esc_()`, `get()`, `getTranslation()`, `register()` and `getLanguage()`, and `GetTextTranslation` keeps its name and arguments (`new GetTextTranslation($domain, $path)`: the domain defaults to `idno`, not `known`), but it reads the catalogue with `Idno\Translation\CatalogueLoader` (`symfony/translation`'s `.po` and `.mo` loaders) instead of the `gettext` extension, and it is registered only when a catalogue exists for the current locale. `ArrayKeyTranslation` subclasses work as before. `Language::uncurlQuotes()` now delegates to `Idno\Storage\QuoteNormaliser::normalise()`, which gives the same result byte for byte (the search text of every record goes through it); new code calls that. Translations now appear where they did not before. The old code translated only when the server had the visitor's locale installed (`fr_FR.UTF-8`, say) and, on the web, only for an `Accept-Language` header naming more than one language (it cut the header at the first comma); and a catalogue with a `.po` file and no `.mo` (the bundled Check-in French one) was never read. Now the visitor's language is matched against the catalogues directly: the exact locale (`fr_CA`), then the language (`fr`), then the first `fr_*` catalogue in sorted order, so `fr`, `fr-fr` and `fr-CA` all get `fr_FR` when that is all a plugin ships. The region is normalised (`fr-fr` is `fr_FR`, `zh-hant` is `zh_Hant`); an `Accept-Language` header over 1000 bytes is ignored, and a value that is not a locale identifier is `en_US`. A locale passed in code is treated the same way, with an encoding removed: `new Language('en_US.UTF-8')` is `en_US`. A `.po` entry with a plural (`msgid_plural`) is read with all its forms and chosen by `Language::plural()`; see `docs/developers/languages/index.md`. A `language` attribute on the logged-in user (nothing in Idno sets one) now chooses the locale when no locale is passed; it used to leave the `Language` object half built.

## Records, owners and references

### References are ids

Inside the site, a record is known by its record id (`getID()`, the `_id` of its stored document). Everything that points at a record holds that id:

* a post's `owner` and `access`, an access group's members, a member's `following`, a follower, an invitation, a like;
* the signed-in member: `Idno::site()->session()->currentUserId()`, and the `user_id` of the `canEdit`, `canRead` and `canWrite/site` events;
* `Security::getUser()->getUserIdentifier()` and the member a queued event runs as.

A record also has a public id, `publicId()`: the address other servers, feed readers and ActivityPub clients know it by. It is made when the record is made and kept for good, even when the site moves to another address. Print it where you publish a record's identity (a feed's guid, an ActivityPub object, the `uuid` of a JSON page) and nowhere else. Never store it as a reference, and never compare it with a stored `owner` or `access`.

| Before | Now |
|---|---|
| `$post->owner == $user->getUUID()` | `$user->refersTo($post->getOwnerID())` |
| `$post->setOwner($user->getUUID())` | `$post->setOwner($user)`, or `$post->setOwner($user->getID())` |
| `['owner' => $user->getUUID()]` in a search | `['owner' => $user->getID()]` |
| `$session->currentUserUUID()` | `$session->currentUserId()` |
| `Entity::getByUUID($value)` | `Entity::getByID($id)` for an id, `Entity::getByURL($address)` for an address |
| `$user->getFollowingUUIDs()` | `$user->getFollowingIDs()` |
| `User::uuidIsClosed($uuid)` | `User::isClosedId($user->getID())` |
| `Idno::site()->db()->getObject($uuid)` | `Entity::getByID($id)`, or `db()->getObject($id)` with the record id; it no longer takes a public id or an address |
| a `canEdit` or `canRead` listener that compares `$event->data()['user_id']` with `getUUID()` | compare it with the member's `getID()` (`$member->refersTo($userId)`) |

A comparison with `getUUID()` fails closed: a stored `owner` that is not an id names nobody, so a member who is no longer recognised as the owner cannot edit through your plugin until you update it.

#### Looking up an address

To find the record an address names, call `Entity::getByURL($address)`. It goes through `Idno\Identity\RecordResolver`, which knows a post's permalink and `/view/` address, short links, a member's profile and actor addresses, the public id a record was published with, and the addresses the site used to have (the `previous_addresses` setting). An address on another site never matches. A service of your plugin that needs more than the record can ask for the resolver in its constructor; `resolve()` gives the id and kind of the record, and says nothing about whether the asker may read it, so load the record with `Entity::getByID()`:

    use Idno\Common\Entity;
    use Idno\Identity\RecordResolver;
    use Idno\Identity\ResolvedRecord;

    $named = $resolver->resolve($address);
    if ($named !== null && $named->kind === ResolvedRecord::ENTITY) {
        $record = Entity::getByID($named->id);
    }

#### The old calls still work

These are deprecated aliases. Each logs one deprecation line (a warning) a process, so the log tells you where your code still uses them:

* `Entity::getUUID()` returns the public id. `$entity->uuid` reads the same stored value.
* `Entity::getByUUID($value)` finds a record by an id, a public id or an address.
* `Entity::isLocalUUID($address)` is `Entity::isLocalAddress($address)`.
* `Session::currentUserUUID()` returns the member's record id, not the public id it used to. Code that compares it with `owner` keeps working; code that compares it with `getUUID()` does not.
* `setOwner()` and `AccessGroup::addMember()` take the public id of a member, and `setAccess()` the public id of a member or a group, and store the record id. A value that is not an id stays as given and names nobody.
* `User::getFollowingUUIDs()` gives public ids, and `User::uuidIsClosed()` still answers.

#### Converting the references your plugin stored

Idno's upgrade converts what core and the bundled plugins stored. Back up the database first, and run the command while the site is quiet: it rewrites each record whole, so an edit a member makes to the same record in the few milliseconds between its read and its write could otherwise be lost (the command checks, and leaves the record and says so when it sees the change). A plugin of yours that kept `getUUID()` values (or addresses) of members or posts in its own records must convert them too, once, on each site that has your plugin. The command does it for one field at a time:

    php bin/console idno:identifiers:convert-field 'IdnoPlugins\Example\Note' favourite_member --dry-run
    php bin/console idno:identifiers:convert-field 'IdnoPlugins\Example\Note' favourite_member

* `class` is the full name of your entity class, as stored, and it must load, so turn your plugin on first. Only records of exactly that class are read, not those of its subclasses (run the command for each class), and the command says so when it finds none. Idno's own classes (`Idno\Entities\` and `Idno\Core\`) are refused: the upgrade converts those.
* `field` is the field of the record that holds the references: one value, or a list of values. With `--keys`, the field is a map whose keys are the references (a list of followers with the details of each, say); the keys are converted and the values stay where they are.
* `--refers-to` says what the references name, and a value that names another kind of record is left alone: `member` (the default), `member-or-group`, `post` (any record that is not a member or a group) or `any`. A field meant to hold members never turns into the id of a post.
* `--dry-run` reads, counts and lists, and writes nothing. Run it first.

A value is converted when it is a public id the site published, or an address of the record on the site's address or on one of its `previous_addresses`. A value that is already the id of a record of the right kind is left and counted, so running the command again changes nothing, and an interrupted run is finished by running it again. It reads 200 records at a time, so a large collection never loads into memory, and it writes each record on its own, straight to the record store: no `canEdit()` check, no events, and the record's `updated` time is kept. A record that changed while the command was reading it is left (the command says how many, and exits 1: run it again).

It prints how many records it looked at, how many values it converted, how many were ids already, and the values it left as they are with the reason (the record, then the value: control characters replaced and long values cut; the first 50, then "and N more"). A value is left when it names no record of the site (a member who was deleted, another site's address, a stored file), names a record of another kind, or is not text. That is not a failure: the command exits 0 when it finished, 1 when a record could not be written or changed meanwhile, and 2 for arguments it refuses. It refuses `owner`, `access`, `uuid` and `_id`, which the site and the upgrade own, and the fields the upgrade converts for core's and the bundled plugins' classes; a class that is not an entity class is refused as well.

After it has run, read the field as an id: `Entity::getByID($value)`, or `$user->refersTo($value)`. If the field is an [indexed field](indexed-fields.md), its index follows the new values without anything more to do.

### Finding a record by its address

`Entity::getByURL($address)` finds the record an address of this site names: a post's permalink or `/view/` address, a short link, a member's profile, or the id a post was published with. Addresses the site used to have count too, once they are listed in the `previous_addresses` setting. An address of another site never matches, even when it contains this site's address.

What changed: `getByURL()` no longer takes the last part of an address it does not recognise and tries it as a slug. If your plugin relied on that, call `Entity::getBySlug($slug)` with the slug itself, or `Entity::getByID($id)`. If your plugin keeps its own address field, an `object/getbyurl` listener still runs when nothing matched.

To ask whether an address belongs to this site, call `Entity::isLocalAddress($address)`. `Entity::isLocalUUID()` still works but is deprecated and logs a warning once. Micropub's `delete` now accepts the address that `create` returned.

### Naming the signed-in member

`Idno::site()->session()->currentUserId()` is the signed-in member's record id, or null. `currentUserUUID()` is deprecated: it now returns the same id (not the public id it used to), and logs one deprecation line a process. The `user_id` that the `canEdit`, `canRead` and `canWrite/site` events carry is the signed-in member's record id when the check is for the signed-in member (otherwise it is whatever the caller passed), so a listener that compares it with `getUUID()` now refuses; compare with `$member->refersTo($userId)`. The session keeps the member under `$_SESSION['user_id']`, so a plugin should not keep a value of its own under that key. Where you need the id the site publishes (an ActivityPub actor, a feed), call `currentUser()->publicId()`; never store it as a reference. Where you compare a stored value with the member, use `$member->refersTo($value)`, an exact id comparison. `Security::getUser()->getUserIdentifier()` is the id as well, and `User::getByID($id)` finds the member (check that the result is a `User`). A queue run-as value and an IndiePub grant's `userId` are ids; a plugin that queues an event as a member passes `$member->getID()`.

### Who owns a post, who may read it

`owner` and `access` of a post hold the record id (`_id`) of the member or the group, and a group lists its members by id; the upgrade converts the records of a 1.x site. A stored value that is not an id names nobody: a post whose `owner` is a public id can be edited only by an administrator. Do not compare with `getUUID()`: call `$post->getOwner()` for the member, `$post->getOwnerID()` for the stored value and `$user->refersTo($value)` to ask whether a stored value is the member's id. To search by owner use `['owner' => $user->getID()]`. `setOwner()` and `setAccess()` still accept a public id and convert it (one deprecation line in the log); a form that offers access choices must send ids (`$member->getID()`, `$group->getID()`), and the code that reads them calls `setAccessFromRequest()`. A form that posts the post it acts on (a like, a comment) sends its `_id`. A `['uuid' => $value]` criterion still works, but it looks for a public id (the one other sites hold): to find a record from an address use `Entity::getByURL()`, and for a stored id use `Entity::getByID()`.

### Who follows whom, closed accounts, followers and queued work

Records point at each other by record id, and the readers take ids only: the upgrade converts what 1.x stored, and a value that is not an id is ignored.

- **Follow lists.** A member's `following` is keyed by the followed member's record id. `$member->getFollowingIDs()` lists the ids. A list that 1.x wrote can also hold people as values under number keys (`[0 => id, id => details]`); `getFollowingArray()`, `getFollowingIDs()` and `isFollowing()` read both, and the next follow or unfollow writes the keyed shape, so read the list through them and not from `$member->following`. `getFollowingUUIDs()` still works and gives public ids, but it is deprecated and logs one line a process.
- **Closed accounts.** Ask `User::isClosedId($member->getID())`. `User::uuidIsClosed()` still answers, deprecated, one line a process.
- **ActivityPub followers.** A follower record names the member in `user_id` (the record id), which is the indexed field now; the upgrade converts the earlier `user_uuid`, and a follower that has only that key is ignored. If your plugin reads `ActivityPubFollower` records, pass the `User` (or its id) to its finders. The `user_id` index is made when the plugin is enabled and by `idno:upgrade`: after you update, run `idno:upgrade` (a site that only used the browser upgrade has the right answers but a slower lookup until you do).
- **Queued events.** `activitypub/deliver` carries `user_id` and `account/remove` carries `account_id`, both record ids. The upgrade converts the events 1.x queued; one that still names a member by public id finds no member and is dropped. If you queue an event about a member, put their `getID()` in it under a key that says it is an id.
- **Stored files.** A file attached to a post records the post's record id as `attached_entity_id` beside `attached_entity` (the post's public id). A file whose post is gone is served only to administrators. If your plugin links a file to a post, call `$entity->linkAttachedFiles()` (or write both keys); `attached_entity_id` is the one that decides who may fetch the file.
- **Invitations, likes and reserved handles.** An invitation's `invited_by`, a like's `object_context_id` and a reserved handle's `account_id` are record ids.

* **A comment and an attachment no longer store the site's own address.** A comment the site makes is stored under a bare key (the id; one stored by an earlier release has the whole address as its key and is found by its id), records its member as `owner_id`, and has no `permalink`, `owner_url` or `owner_image` of its own: `getAnnotations()` and the annotation pages draw those from the member and the post's address, so read them there, not from `$entity->annotations`. `addAnnotation()` takes `owner_id` in its extra fields. A comment that a remote page sent keeps its `owner_url`. `attachFile()` stores no `url`: read attachments through `getAttachments()` (an attachment with an `_id` has its `url` made as `<site>/file/<id>/<filename>`) and a photo's thumbnail through `Photo::thumbnailUrl($label, $filename)`, not from `$entity->attachments` or `$entity->thumbs_large`. `IdnoPlugins\IndiePub\Service\Grant` has no `me`: the member's address is `User::getIndieAuthURL()` when an answer is given.

### Where a post is, and who may be told

A post that has a position, a place name or an address (a check-in) may keep them from some readers. `\Idno\Common\Entity::locationFor($viewer)` says what a viewer (a member, or `null` for a visitor who is not signed in, which is also what any other server is) may be told: an array with `precise`, `latitude`, `longitude`, `placename` and `address`, the parts the viewer may not have empty. `location()` answers for whoever is signed in and `publicLocation()` for a visitor. A template, feed, JSON, KML, Markdown or federation code of yours that prints a post's position, place name or address must read them there, and not from `$post->lat`, `long`, `placename` or `address` (only an edit form reads those). Anything that outlives the request or leaves the site (a slug, a stored title, a message to another server, a webhook, a record on another service) is put together while the author is signed in, so it must use `getPublicTitle()` and `publicLocation()`, not `getTitle()` and `location()`. For every entity but a check-in the two answer the same as `getTitle()` and the stored fields.

The password recovery code is stored as its SHA-256. `\Idno\Entities\User::getPasswordRecoveryCode()` returns that hash, so code that compared it with a typed code must call `$user->passwordRecoveryCodeMatches($code)` instead.

### Tags are text

The `tags` field of a post is whatever the request that made it sent, and is shown to every visitor and put in feeds. A content type that stores it calls `\Idno\Core\Tags::clean($input)`, which makes plain text of it (a trimmed string without control characters, or a list of them, and null for anything else; it does not remove `<` or `>`, because a tag is text and is escaped where it is printed). Code that reads a stored value calls `\Idno\Core\Tags::texts($post->tags)`, which gives a list of texts whatever the value holds, and escapes each one when it prints it; `\Idno\Core\Tags::url($tag, $siteAddress)` is the address of a tag's page. A `.tpl.php` template of yours that prints `$vars['tags']` as it is should do the same, and a Twig template reads it with the `tag_texts` filter.

### Replies are status updates

A reply is a `\IdnoPlugins\Status\Status` with an address in `inreplyto` (`isReply()`); the status form, Micropub and the share page make a `Status`. `IdnoPlugins\Status\RepliesContentType` and `Status::factory()` are gone: create a `new Status()`. Replies stored by an earlier version keep their class, `IdnoPlugins\Status\Reply`, which still loads, draws and saves, and the Status content type lists it beside its own class.

A content type can list further entity classes as its own with `$listedClasses` (an entity of one of them reports that content type), and further names for its category with `$categoryTitleAliases` (Status has `Replies`). Turn content types into a query with `ContentType::getRegisteredClasses()`, which now holds every listed class, or with the new `ContentType::categoryTitleToClasses($title)` and `$contentType->getEntityClasses()`; `categoryTitleToClass()` still returns the entity class alone. A query of your own for `IdnoPlugins\Status\Status` alone does not find stored replies: name `Reply` too, or ask the content type for its classes.

### Sending webmentions from a content type

A content type that announces a post to the pages its text links to calls `\Idno\Core\Webmention::queueMentions($post->getURL(), $text)` after it saves, where `$text` is the post's text with its addresses made into links (`\Idno\Core\Idno::site()->template()->parseURLs(...)`). It queues the event `webmention/sendall`, so with the asynchronous queue the save returns without waiting for the other sites, and with the default queue the event runs at once. Calling `Webmention::pingMentions()` directly still works, but sends inside the request. Before announcing a change other than a save (a delete), ask `$post->announcesMentions()`: true only for a public post that is published, never for a draft.

### Deleting an account

`Idno\Entities\User::delete()` is a job in two stages. It first CLOSES the account (`User::close()`, `User::isClosed()`): marked as being deleted, its password, sessions, API key and IndieAuth tokens stop working, and the event `account/closed` is triggered once (listen to it to end a credential of your own: your plugin's token for the account, a subscription). Anything of yours that asks whether a user may sign in or act asks `isClosed()`; `Session::logUserOn()` and `refreshSessionUser()` refuse a closed account already. Then it removes what the account owns, one entity at a time, and the account last, only when nothing is left; with the asynchronous queue a worker does this (the event `account/remove`, run as nobody), otherwise it runs in the request for a bounded time and carries on after the response (a shutdown function, or the kernel's terminate; it runs once), and the administrator can continue it from the Users page. Every step is idempotent.

What it removes is every record of the entity collections whose `owner` is the account, of every class and whatever its access or publish status, except the site's own content. Your entity class is **site content** (it stays when the account that made it is deleted, owner unchanged) when you register it: `\Idno\Core\AccountContent::keep(MyClass::class)`, called from your plugin's `registerEventHooks()`. Core keeps access groups, invitations, link previews, queued events, remote users and objects, generic data items and the StaticPages plugin's static pages; no account is ever content. (Generic data items are kept because plugins use them for anything: a plugin that stores a member's own data in one deletes it itself, from a listener of `account/closed`.) A kept class stays in every listing and readable while its owner's account is closed; every other record of a closed account is left out of every finder, count and feed (`EntityRepository` asks `AccessContext::closedOwners()`) for everyone but an administrator (`find()` of code that ignores access still sees them; `count()` never ignores access, as before). The exclusion is the repository's: `db()->getRecords()` and `countRecords()` read raw records and are not filtered, so a plugin that lists through them shows a closed account's records. The reserved usernames are records of the class `Idno\Entities\ReservedHandle` (administrators only, in no listing). A class that is not kept is deleted through its own `delete()`, so your `delete` and `deleted` listeners and your `deleteData()` run for each entity, and the files you attached with `attachFile()` (and those your `getAttachedFileIDs()` names) are deleted. A listener of `delete` that answers false keeps the entity, and the account stays closed until it is deleted again. A record whose class no longer exists is removed as a record.

While an account is removed `\Idno\Core\Idno::announcementsSuppressed()` is true (it is also true during an import, as `importInProgress()` is): a listener of `delete` or `deleted` that tells another server, or a syndication target, that a post is gone must not do so then; the followers of an ActivityPub account are sent one `Delete` of the actor instead. `User::deleteContent($batch, $seconds)` now returns `'done'`, `'time'` or `'refused'` (it returned a boolean) and does not delete the account; `User::removeAccount()` does both and says `'removed'`, `'time'` (rows were removed and there is more), `'refused'` (nothing more could be removed: look at the log and at `account_removal` on the user) or `'busy'` (another job holds the claim). `Entity::deleteStoredFiles()` deletes every stored file of an entity. `EventQueue::enqueue()` takes `false` as the user to run as: nobody, whoever is logged in. An event that was queued to run as a member whose account has since been closed or deleted is dropped with a log line, not failed. `AccessContext` has two new methods, `closedOwners()` and `siteContentClasses()`. `Invitation::makesAnAdministrator()` is false for an inviter whose account is closed. The username of a deleted account is reserved (`AccountRegistry::handleIsReserved()`): a plugin that creates users checks it as it checks `User::getByHandle()`. `User::whyNotRemovableBy()` says (with an empty string for yes) whether an administrator may delete or demote an account (never their own, never the last administrator's); `Page::mayDeleteRequestedEntity()` asks it, so a delete page of yours that calls it has the rule.

### A member's email address

`User::jsonLDSerialise()` (the schema.org data in the head of every profile and post page) no longer has an `email` key: a member's account email is private. A plugin that read `email` from it, or from a page's JSON-LD, must read the address from the user's own settings, or from the `mailto:` links the member lists in their profile (`profile.url`).

### Invitations and `RecordStore`

`Idno\Entities\Invitation` has a role (`getRole()`, `setRole()`, `isForAdministrator()`), an expiry (`getExpiry()`, `isExpired()`, `renew()`), a link (`getLink()`) and `send()`, and `Invitation::check($email, $code)` answers `['invitation' => ..., 'problem' => '' | 'expired' | 'invalid']`. `validate()` and `getByEmailAndCode()` return only an invitation that can be used. An invitation is used with `consume()`, which claims it: of two callers at once only one is told true. A plugin must never make an administrator from anything a request says; the only registration that does is one on an invitation an administrator stored as an administrator's.

`Idno\Storage\RecordStore` has a new method, `claim(string $collection, string $id): bool`, which deletes a record and says whether this call removed it (`delete()` is true for an id that is not there). A class of yours that implements `RecordStore` adds it; `DataConcierge` has `claimRecord()` and `atomically(callable $work)` with fallbacks for a backend a plugin supplies (read then delete, and just running the work), so a backend class need not change.

## Storage and queries

### The old SQL backend is gone

The classes `Idno\Data\MySQL` and `Idno\Data\AbstractSQL` have been removed. Code that extended them, created them (`new \Idno\Data\MySQL()`), or checked for them (`instanceof \Idno\Data\MySQL` or `AbstractSQL`, `class_exists()`) must change:

* Legacy plugin code keeps using `Idno::site()->db()`, which on a MySQL, MariaDB or SQLite site serves the same public methods with the same parameters and defaults (except `build_where_from_array()`, which is gone). `getClient()` still returns a `PDO` on the site's one database connection: a `Pdo\Mysql` (PHP's MySQL subclass of `PDO`) or, on SQLite, a `Pdo\Sqlite`, not a plain `PDO`. `checkAndUpgradeSchema()` does nothing: the schema belongs to the migrations.
* To tell whether a site is on SQL, do not check the class of `db()`: use `Idno\Storage\ConnectionParameters::driverFamily(['database' => Idno::site()->config()->database])`, which returns `mysql`, `sqlite`, `mongo` (a site configured for MongoDB, which the schema gate keeps closed) or `other` (a backend class a plugin supplies).

### Uploaded files

Uploads are stored by `Idno\Storage\Files\FileStore` on a Flysystem filesystem, in the layout every site has used (`<uploadpath>/<host>/a/b/c/d/<id>.file` and `<id>.data`), so no file needs moving. `Idno::site()->filesystem()` is now `Idno\Legacy\FlysystemFileSystem`, with the same methods (`findOne()`, `storeFile()`, `storeContent()`, `updateMetadata()`) and failure values; its files are `Idno\Legacy\FlysystemFile`. The classes `Idno\Files\LocalFileSystem`, `Idno\Files\LocalFile` and `Idno\Files\CDNStorable` are removed: code that extended or created them should use `Idno::site()->filesystem()`, or take `Idno\Storage\Files\FileStore` as a constructor argument in new code. `Idno\Files\FileSystem` and `Idno\Files\File` remain as base classes. On a file, `internal_filename` is the absolute path of the file only on a local upload directory; with an `s3://` upload path it is empty, so use `getResource()`, `getBytes()`, `passThroughBytes()` or `write($path)` instead of reading the path. S3 needs no plugin: set `uploadpath` to `s3://<bucket>/<prefix>/`. The `filesystem` setting is deprecated.

Differences from the old local filesystem:

* **Deleting a file removes its metadata (`.data`) file too.** The old code left it behind.
* **A site with an `uploadpath` and no `filesystem` setting stores files locally.** An SQL site used to have no filesystem and its uploads failed.
* **`file_path_host` and the `file/path/host` event work for new uploads.** The old code made the directories under the site's host and wrote under the configured name, so the write failed when they differed.
* **A file id that is not 24 or 32 hex digits is not found**, whatever is on disk under that name.

### Entity type aliases

The `type` column holds a short, permanent alias for each entity class (`status`, `article`, `user`),
not its PHP class name; the record itself still holds the class name in `entity_subtype`, and that
is what loads it. Give each concrete entity class of your plugin an alias, with one attribute line
directly above the class: `#[\Idno\Storage\Attribute\AsEntity('<plugin>_<class>')]` (for example
`banana_peel`), adding `collection: 'reader'` or `collection: 'site'` if its records are not in
`entities`. A class without one is stored under its class name, which works but ties stored data to
the class's name. Never change an alias once records are stored under it. If you rename or move a
class, keep its alias and list its former class names (`legacy: ['IdnoPlugins\Old\Name']`): a query
by class finds the records stored under its alias, its class name and those former names. The
attribute is not inherited: a subclass is stored under its own alias, or its class name.

### Indexed fields

An entity class can ask for a database index on a field that pages look up often, with
`#[\Idno\Storage\Attribute\IndexedField('slug')]`. A field with a declared index matches plain values
only (see the last point of the next list). See [Indexed fields](indexed-fields.md).
A new indexed field on a core class (under `Idno/`) ships with a new, empty schema migration (a class
in `Idno/Storage/Migrations/` with its own version and no SQL): that pending migration is what makes
every existing site create the index when it upgrades. A plugin's indexes are created when the plugin
is enabled and by `idno:upgrade`; plugins cannot ship migrations.

### What your queries notice

Code that calls `db()` or an entity finder meets these differences on MySQL, MariaDB and SQLite. All are deliberate.

* **A query MySQL cannot run finds nothing**, and is not logged as an error. A search array that cannot be understood (an operator applied to something it cannot use, a non-array `$in`, `'$not' => ['$in' => []]`) finds nothing too. See [Storing and finding data](../plugins/data.md#the-search-array).
* **A save the database refuses returns `false`.** `saveRecord()` and `saveObject()` return the id only when the record was stored.
* **An empty condition on `access` or `entity_subtype` no longer removes the filter.**
* **Records whose class no longer exists are left out** of `getObjects()`; counts still include them.
* **Items with the same `created` time come back in a fixed order**: the greater id first.
* **Values are compared whole.** The old code compared the first 255 bytes only.
* **A list or object inside a list or object cannot be queried.** A field that holds a list is still found by any of its plain values.
* **Field names in a query are exact.** A query on `colour` no longer finds a field stored as `Colour`.
* **A type name with a leading backslash matches nothing.** Types are compared as stored, without it.
* **Search on SQLite** has no full-text index. A term of more than five bytes matches any of its words inside longer words, and boolean operators (`+word -other`) are plain characters. MySQL and MariaDB use their full-text index as before.
* **Never read the tables directly.** Go through `Entity` finders or `Idno::site()->db()`; the table layout belongs to Idno's schema migrations.

### The queue of events

`Idno::site()->queue()` is now one class, `Idno\Legacy\MessengerEventQueue`, on Symfony Messenger. `event_queue = 'AsynchronousQueue'` still turns the asynchronous queue on; any other value (or none) runs events at once, in the request. `enqueue($queueName, $eventName, array $eventData, $runAsUser = null)` keeps its signature and returns an id, or `false` when the event could not be queued. What differs from the old queue:

* **`Idno\Core\AsynchronousQueue` and `Idno\Core\SynchronousQueue` no longer exist.** A plugin that tested `$queue instanceof \Idno\Core\AsynchronousQueue` asks `Idno::site()->queue()->isAsynchronous()`. A site whose `event_queue` names any other class gets the events-run-at-once form and one warning in the log. `AsynchronousQueue::dispatch()` and `gc()` have no successor: nothing needs them.
* **Queued events run in the worker's process** (the command line), not in a web request the worker made to the site. A listener that reads the request (`$_SERVER`, the current page) sees none. The worker needs an explicit `url` in `config.ini` (or `IDNO_URL`) and refuses to start without one; the site is https there exactly when that `url` is. A site served over TLS must have an https `url` configured, or what its worker signs and sends (an ActivityPub `keyId`, for example) names http.
* **The worker runs for a long time, and re-reads nothing in between.** It empties its cache of loaded users and entities after every event, and runs each event as the user it was queued for, read fresh (a user who has been deleted since makes the event fail, it does not run as nobody). Settings and the plugin list are read when it starts: it stops itself after an hour (`--time-limit`, 0 for no limit) and after memory use, exiting 0, for a supervisor to start again; restart it to apply a changed setting at once. `messenger:stop-workers` stops it after its current message.
* **`service-event-queue` is the only worker.** Messenger's own `messenger:consume` is not available.
* **The error kept with a failed event** (`messenger:failed:show -vv`) can include the arguments of the failing call unless PHP's `zend.exception_ignore_args` is on (the production php.ini default): treat that output as sensitive.
* **`/service/queue/list`, `/service/queue/dispatch/<id>` and `/service/queue/gc` are gone** (404), and with them the `AsynchronousQueuedEvent` records of new events: a queued event is a message in the `idno_messages` table (a database that was upgraded earlier needs one more upgrade step, the upgrade page or `idno:upgrade`, to get it).
* **A failed event is kept** in the `failed` queue with its error, instead of being marked complete; nothing retries it by itself (`messenger:failed:show`, `retry`, `remove`). An event runs again only when an operator retries it with `messenger:failed:retry <id>` (the ids `messenger:failed:show` lists; without an id the command is refused, and it also needs the `url` configuration the worker needs), once for each retry. One that fails again is kept under a new id and is hidden from the plain `messenger:failed:show` list for a minute; Messenger's hint to run `messenger:consume failed` does not apply. Retrying an event that had partly succeeded sends it again to whoever already received it. **Completed events leave no record** (the old queue kept them for five minutes).
* **`isComplete()` and `getResult()` no longer report on asynchronous events** (false and null). They still report on an event that ran at once.
* **A worker that was killed mid-event** leaves its message in the queue, and nothing runs it again by itself; the worker says how many there are when it starts, and `--requeue-abandoned` puts them back. Use it only when no other worker is running: an event can take longer than an hour (a video transcode), and one still running would run twice.
* **A worker stops itself when it has used a lot of memory** (80% of PHP's `memory_limit`, at most 256 MiB), exiting 0: a supervisor (systemd `Restart=always`, or cron with `--once`) must start it again. `--once` waits out a busy database and gives up, exit 1, only after 30 seconds of it.
* **The command line and link previews.** Two side effects of events running in the worker: in a console process (no request) `Page::isSSL()` follows the configured `url`, and link previews are fetched for entities published from the console, since the link preview listener is now registered there too.

## Sessions, mail, outbound requests and queues

### Symfony Security knows who is making a request

Idno now runs Symfony Security's firewall on every request, so that new controllers can ask for a logged-in user or a role (`#[IsGranted('ROLE_USER')]`, `#[IsGranted('ROLE_ADMIN')]`). It authenticates nobody itself: the legacy session still does, and Symfony never reads or writes the session. What changes for sites and plugins:

* **An API request is a property of the request, not of the session.** A request authenticated by an API signature (`X-IDNO-USERNAME` and `X-IDNO-SIGNATURE`), a Micropub access token or a plugin's `user/auth/request` listener holds its user in memory for that request and writes nothing to the session. A signed request that also carries a browser's session cookie acts as the signed member and leaves the browser's session as it was; before, that session was destroyed when the request ended. `$_SESSION['is_api_request']` is no longer written or read.
* **`Session::setIsAPIRequest()` is deprecated** and logs one line a process. It now sets the request's flag only. A plugin that authenticates requests by a credential of its own either returns the `User` from its `user/auth/request` listener, or calls `Idno::site()->session()->authenticateStatelessly($user)` (see [Making and accepting API calls](api.md)). An administrator authenticated this way is still not an administrator for the request.
* **An anonymous session started by an API request is destroyed when the request ends**, as before, so API clients leave no session behind.
* **A refused controller answers 403**, never a login redirect: the site's 403 page for a browser, `{"error":"forbidden"}` for a client that asks for JSON.
* New dependency: `symfony/security-bundle`. Run `composer install` and clear `var/cache/`.

### Form tokens

Form tokens are now the session's own, kept by Symfony's CSRF token manager (`symfony/security-csrf`, new dependency: run `composer install` and clear `var/cache/`): one token for a session, 64 hex characters, the same in every form, posted as `__bTk`. The time (`__bTs`) and action (`__bTa`) a form still prints are ignored, and a token is valid for as long as the session is, so the `form_token_expiry` setting is read by nothing (it is harmless to leave). A token no longer comes from `site_secret` (which still signs ActivityPub quote stamps). A form that was open when the site was upgraded fails once with "Invalid token." and changes nothing; the member reloads the page. Logging in gives the session a new token. `Bonita\Forms::token()` keeps its signature and ignores its arguments; `Forms::validateToken()` keeps its signature and treats a malformed token as an invalid one (it used to be a server error). A plugin that built a token itself from the action, the time and the site secret must call `Forms::token()` instead. `Page::debugLogToken()` is gone: a token, or part of one, is never logged. The JSON and JSONP output of a form page no longer has a `csrf` list (it held the token of each form of the page, and JSONP is a script any other site can load), and no shell prints the token whatever puts it among a page's variables; an API client that logged in through the login form read its token from that list and now reads it from the HTML form of the same session (`__bTk`), as a browser does. The administrator's diagnostics report no longer prints the session's form token.

### Signing in and out

* **One message for a wrong password and a name nobody has**: "Oops! That username or password isn't right. Please try again." A theme or a language catalogue that translated the two old messages needs the new one (`languages/source/idno.pot`).
* **Changing a password ends the member's other sessions**, and so does a password reset; the session that makes the change stays signed in, and the browser of an ended session lands on a page that says so. A session started before the upgrade stays signed in only while the member has never changed their password since this release; after a first change it is ended too. Signed API requests are not affected. The replacement of an old password hash by a new one at login is not a change of password and ends nothing. A plugin that writes `$user->password` directly no longer has it stored by a save, and ends no sessions: use `User::setPassword()` (a change of the password) or `User::setPasswordHash($hash)` (a ready hash). A plugin that logs a user on through `Session::refreshSessionUser()` carries the user's fingerprint with the login.
* **Account settings ask for the current password** to change the email address or the password (a wrong one counts as a failed login for the account, and nothing is changed); other settings need none. A custom settings template should add the `current_password` field.
* **Signing out**: the redirect only goes to a page of the site (a foreign or odd `Referer` goes to the home page), and the "You've signed out" message is now shown on the page the visitor lands on (it was lost before). The session cookie is replaced by the cookie of a new, empty session instead of being expired. A logout by a signed request adds no message.

### Passwords

Passwords are hashed and checked by `Idno\Security\Passwords` (`symfony/password-hasher`). Existing hashes keep working: members log in as before, and a successful login stores a new hash (bcrypt at cost 12, as before) only when the stored one's cost or algorithm differs from what a new one would be. A password that someone sets from now on and that is longer than 72 bytes, or holds a NUL byte, is hashed in full. A hash made before this release of such a password is not replaced at login: it only ever covered the first 72 bytes (or the part before the NUL byte), so what a member types after that is not verified, and the login succeeds with the stored hash unchanged until the member sets the password again. For that reason the old check keeps accepting, for any bcrypt hash made before this release, a typed password of more than 72 bytes whose first 72 bytes are the whole stored password (someone who already has the password). `User::setPassword()` and `User::checkPassword()` keep their names and return values (a password longer than 4096 bytes is refused by `setPassword()`); a plugin that hashes or verifies `$user->password` with `password_hash()` and `password_verify()` itself still verifies, and should call these methods or `Idno\Security\Passwords` to get the upgrade. The account settings page now asks for the member's current password to change the email address or the password (see "Signing in and out"). A plugin's `user/auth/request` listener must authenticate only from a credential the request presents itself (a signature, a bearer token): never from a cookie, HTTP Basic, `REMOTE_USER` or a client certificate, which a browser sends without being asked; see [the API guide](api.md).

### The cache

The one cache pool is the container service `Psr\Cache\CacheItemPoolInterface` (also `Symfony\Contracts\Cache\CacheInterface`): a Symfony Cache `FilesystemAdapter` whose namespace is the md5 of the site's host, in `cachepath`, else `<cache base>/pool` (the cache base is `IDNO_CACHE_DIR` or `var/cache`, without the compiled container's per-build directory, so an upgrade does not empty it), else the system temporary directory. New code asks for the pool by injection; it needs the site booted (for the host). `Idno::site()->cache()` still works for one release: its `load($key)` (null on a miss), `store($key, $value, $ttl = null)`, `delete($key)`, array access and magic properties are an adapter over that pool, and any string is a key (a key with the characters `{}()/\@:`, or a long one, is hashed). `Idno::site()->cache()` is now a `PersistentCache` that is no longer an `Idno\Common\Component`, and its `size()` and `getCacheEngine()` methods are gone. A pool is shared by installs with the same host name on one cache base (give one of them a `cachepath`). The directory must be private to the web server's user: where `cachepath` and `var/cache` are trusted as the compiled cache is, a pool in the system temporary directory is used only if it is owned by that user and not writable by others, and otherwise the cache is disabled (one warning in the log; nothing breaks, HSTS is just not remembered). A plugin that named one of the removed cache classes, or set `cache` in its own configuration, should use the pool or `Idno::site()->cache()` instead. Idno itself keeps one thing in the cache: the HTTPS-only hosts it has seen (`Strict-Transport-Security`), each for its `max-age` (at most a year). As the specification says, only the final response of a request counts, only over https, and only for the host that sent it; a header with no `max-age` is ignored and `max-age=0` removes the host's entry.

### Outbound requests: `Webservice`

`Idno\Core\Webservice` keeps every public static method, its parameters and its result array (`header`, `content`, `response`, `effective_url`, `error`), and the `webservice:headers` event still fires. In new code, inject `Symfony\Contracts\HttpClient\HttpClientInterface` instead (a URL that a remote party supplied, such as a webmention source or an ActivityPub actor, goes through the client injected as `$remoteClient`, or `Webservice::safeSend()`, which refuse loopback, private, link-local and reserved addresses on the request and on every redirect). What differs from 1.x:

* **A certificate that does not verify is an error.** Verification used to be switched off whenever redirects could be followed. `error` says why; `disable_ssl_verify` still turns verification off.
* **Time limits.** A request that receives nothing for 10 seconds, or lasts 60 seconds, fails with a non-empty `error`.
* **A larger response is cut at the limit.** `webservice_max_download` (default 10 MB) was only checked against a declared `Content-Length`; a response with none is now cut at the limit, with a non-empty `error`. A response that declares a length over the limit is refused as before, except for a HEAD, which is never refused for the length it declares: the old client refused it, which made large files impossible to probe.
* **Remote-party URLs, and URLs members type.** A fetch through `safeSend()`, `safeFileGetContents()` (the same as `file_get_contents()`, on that client) or the `$remoteClient` service fails when any hop resolves to a private or reserved address (unless `http_allow_private` allows it, below). These are used for webmention sources and targets, ActivityPub actors, inboxes and keys, Micropub media URLs, feeds, WebSub hubs a followed site advertises, and URLs a logged-in member types or shares (sharing or bookmarking a URL, link previews). A member can no longer unfurl, share or bookmark a URL on the site's own private network or on localhost. A site that is itself served from a loopback or private address (a development or intranet install) can likewise no longer discover and subscribe to the hub of a profile or feed on that same address, since those fetches go through the client that refuses private networks. URLs the site's admin configures (the WebSub hub, a webhook) are unchanged; a webhook from a member's own list is a URL a member typed, and goes through the client that refuses private networks.
* **`http_allow_private`, the way back from the private-network refusal.** A new setting, read from `config.ini` or the environment only (never from the settings saved in the database): a list of IP addresses and CIDR ranges (IPv4 or IPv6) that remote-party and member URLs may reach although they are private, or the single entry `*`, which turns the refusal off. Intranet, single-user, split-horizon-DNS and development installs, which lose webmentions to their own posts, feeds, sharing and hub discovery under the refusal, set it: `http_allow_private[] = "192.168.1.0/24"` in `config.ini`, or `IDNO_HTTP_ALLOW_PRIVATE="192.168.1.0/24,fd00::/8"` in the environment. An entry that is not an address, a range (with a prefix length of 1 or more) or `*` stops Idno from starting, with a message naming the setting and the entry. `*` removes the protection against a remote party or a member steering the server at its own network: use it only on a site whose every member is trusted. A proxy from `proxy_string`, or from the standard proxy environment variables when that is empty (`http_proxy`, `https_proxy`, `all_proxy`, and `HTTP_PROXY` on the command line only), is recognised: its own address is not refused as the address Idno connected to, so a site behind a proxy works without further configuration. The target's address is checked before each request wherever the server can resolve it. Behind an HTTP proxy or a `socks5h` proxy the proxy resolves the target's name for the real connection, so the server's own lookup is only a pre-check: the protection against a name that resolves differently for the proxy (DNS rebinding) does not apply, and anything the proxy can reach, including services on the proxy host's own loopback, can be reached through a hostname; enforce egress rules at the proxy. With a `socks5` proxy (names resolved by the server) or no proxy, the address checked is the address connected to. A prefix length of 0 (`0.0.0.0/0`, `::/0`) is refused like any invalid entry: `*` is the way to switch the check off, and use it if the server cannot resolve external names at all.
* **No compression.** The client sends `Accept-Encoding: identity`, as the old one effectively did (it asked for none): the new client would otherwise decode a compressed body a chunk at a time, and a few kilobytes of gzip can decode to megabytes in one chunk, which `webservice_max_download` could not bound. A server that compresses anyway has its bytes returned as they were sent.
* **`error` holds Symfony's message, not curl's.** It is empty when a response was received and kept whole; it is not empty when no response arrived, or when one was refused or cut for its size (`response` is then its status). `send()` never throws for a transport failure.
* **Addresses the old client tolerated are errors.** An address with no scheme (`example.com/page`), a scheme other than http or https, a backslash, or a leading space gives an error result (`response` 0) instead of a request. Pass a full URL, or run the address through `Webservice::sanitizeURL()` first.
* **Headers given by name are sent.** `['Content-Type' => 'application/json']` used to be silently dropped (only `'Name: value'` lines reached curl); it is sent now, for every verb (the WebSub hub ping passes its Content-Type this way). A line with no colon is not sent.
* **After more than five redirects**, `file_get_contents_ex()` returns the failed result and `file_get_contents()` returns `false`; neither throws (they used to raise a PHP warning, an exception on a site with `pedantic_mode`).
* **No Referer on redirects**, and `Authorization`, `Cookie`, `Signature`, `X-Idno-Service-Signature` and `DPoP` headers are not sent to a different host on a redirect.
* **No cookie jar.** The `cookie_jar` setting is gone and nothing is written to the temporary directory.
* **`getLastRequest()`** returns the request line and the headers Idno sent, rebuilt, not curl's byte-exact copy, with the values of `Authorization`, `Proxy-Authorization`, `Cookie` and `Signature` replaced by `[redacted]`.
* **Micropub media downloads have limits.** When a Micropub client gives the site a URL to download a photo, audio or video from, the download is made by the client that refuses private networks, is cut off after 10 seconds without data or 60 seconds in all, and is refused when the file is larger than `webservice_max_download` (10 MB by default): the download fails, as for any other failed download, and no partial file is kept. Raise `webservice_max_download` if your Micropub clients send larger files by URL.
* **The Atmosphere (AT Protocol) plugin** makes its requests through the client that refuses private networks, because the addresses it contacts (a handle's server, the personal data server and authorization server a DID document names) come from a member's input and from remote documents. A response is read up to 1 MiB and cut there, which these small JSON documents never reach; a longer one fails as a document that does not parse. A request that gets a redirect on a POST (a token or authorization request) is not followed, as before; a GET follows up to five. A request fails after 30 seconds in all. Its error messages no longer quote a server's raw response: they hold the server's error text, or the status code.
* **`webservice_exec()` is removed** (it took a curl handle; nothing in Idno called it).

### WebSub (formerly PubSubHubbub)

The protocol that tells a hub when a site has published something was renamed WebSub when the W3C made it a standard, and Idno calls it that
everywhere: the settings page ("WebSub hub"), the documentation, the code and the tests. Nothing needs doing on a site: the hub setting (`hub`) is the
same setting, the address hubs call back (`/pubsub/callback/<subscriber>/<subscription>`) is the same address, so subscriptions made before the upgrade
go on working, and the fields stored on members (`pubsub_pending`, `pubsub_self`, `pubsub_hub`, `pubsub_secrets`) keep their names. No data is migrated.

For plugins, the earlier names still work, except the page class that was deleted, and are deprecated:

| Earlier name | Name now |
|---|---|
| class `Idno\Core\PubSubHubbub` | `Idno\Core\WebSub` |
| class `Idno\Pages\Pubsubhubbub\Callback` | deleted (see [Pages that controllers now serve](#core-pages-that-controllers-now-serve)); the page's name in its events and body class is `Idno\Pages\WebSub\Callback` |
| event `pubsubhubbub/ping` | `websub/ping` (`Idno\Core\WebSub::PING_EVENT`) |

* The earlier class name of the component is an alias of the new class, so `instanceof`, static calls and `new` behave the same under either name, and
  the autoloader finds it from its earlier file name.
* The two event names are one event. A listener added for either name is called when either is triggered, and a listener added for both is called
  once. Events that were waiting in the queue under the earlier name when the site was upgraded are still delivered.
* No template was named after the protocol, so there is nothing for a theme to rename. What a theme can see: the callback page's body class made from the name of its page class, `idno_pages_pubsubhubbub_callback`, is `idno_pages_websub_callback` (the page is answered to hubs only: a challenge is plain text), and the `page_class` of its events is `Idno\Pages\WebSub\Callback`; the classes made from its address (`page-pubsub...`) are as they were. The labels of the hub setting changed ("WebSub hub"), so a
  translation of the earlier labels needs the new ones. The comment `<!-- WebSub hub -->` in the head of a page replaces the earlier one.

### Console commands

Idno's container scans only the four bundled console plugins (`ConsolePlugins/BuildLanguage`, `Example`, `Export` and `GhostExport`, each with its command in `Console/`) as always-on commands. It does not scan a plugin of yours in `ConsolePlugins/`. A command of your own is an `#[AsCommand]` class in your plugin's own `Console/` folder, and Idno lists it only while the plugin is enabled. A class that extends `\Idno\Common\ConsolePlugin` is deprecated and still found; [Console commands](console.md) says where, and how to move one over.

## The bundled plugins

What you or your users may notice if you call the plugins that ship with Idno.

### What changed in the plugins that ship with Idno

These changes are in the plugins' own pages. Anyone who calls those addresses can notice them. The changelog lists each change with its reason, and the sections below say more about the endpoints.

* **A method a page does not list gets the site's 404 page.** Every page that moved to a controller answers only the methods it declares. GET, HEAD and OPTIONS come with the page, and a POST, PUT or DELETE to a page that does not take it is the site's 404 page. It used to be a refusal that a missing form token caused, a 405 or, for a few pages, an answer.
* **IndieAuth.** Approving a sign-in signs in the member who approved, at their own address, and the code goes only to a return address on the client's own scheme, host and port. An access token is found through an index of hashed tokens, so a token removed from a member's list stops working at once. The approval page is closed to signed API requests, as the account pages are.
* **Micropub.** The endpoint takes the same credentials as before, and PUT and DELETE answer the site's 404. The `indiepub/post/start`, `indiepub/post/success` and `indiepub/post/failure` events still carry the legacy page object as `page`. See [The Micropub endpoint](#the-micropub-endpoint).
* **ActivityPub.** An inbox takes a delivery only from the account that signed it: the owner of the signing key, confirmed by that owner's own actor document, must be the activity's actor exactly. An activity relayed by another server is refused, and a new follower is stored as the verified actor. NodeInfo names the software `idno` where it said `known`. See [ActivityPub's endpoints](#activitypubs-endpoints).
* **Webhooks.** The plugin calls only the webhooks an administrator saved on its settings page, and it no longer reads a `webhook_syndication` list stored on a member's record. It no longer queues a `video/transcode` event, which nothing handled.
* **StandardSiteSync is Atmosphere.** The plugin's namespace is `IdnoPlugins\Atmosphere`, its addresses and templates carry the new name, and its queue events are `atmosphere/sync`, `atmosphere/delete` and `atmosphere/backfill`. A stored or configured plugin list that names the earlier name means the new one, so the earlier name is reserved: a plugin of your own in a folder called `StandardSiteSync` is never loaded. The records keep their `standardsitesync_*` fields.
* **Styles.** The stylesheet at `/styles/site/` is kept by browsers for five minutes and answered with a 304 when it has not changed, and the link in every page's head carries a version of the CSS.
* **Headers.** The Micropub and ActivityPub answers carry `X-Content-Type-Options: nosniff` and `Vary: Accept`.
* **Events do not redirect.** `Event::forward()` is removed. A listener could use it to send a `Location` header and end the request from inside an event. Return a redirect from your controller instead, or from a `homepage/replace` listener with `$renderer->redirect()`.
* **A page that extends `\Idno\Common\Page` is served only while the Legacy pages plugin is enabled.** The class is deprecated, as are `addRoute()` for a page class and `hijackRoute()`. See [Page classes are no longer served](#page-classes-are-no-longer-served).

### Reordering static pages needs the form token

`/admin/staticpages/reorder/` and `/admin/staticpages/reorder/page` now check the session's form token (`__bTk`) like every other page. A script of yours that posts to them must send the token; read it from a `form_token()` field on the page. They answer a status and no body (202 done, 400 for a category or position that is not there, 404 for a page that is not there), whether or not the request is a script.

### The static pages' administration addresses

The static pages' administration is a controller. The unused `/admin/staticpages/categories/` address, which saved a whole list of categories at once, is gone; add, rename and delete a category one at a time at `/admin/staticpages/add/`, `edit/` and `delete/`. A POST to `/admin/staticpages/` does nothing now and gets the site's 404 page. A visitor or member who opens a home page address (`/staticpage/homepage/set/<id>/`, `clear/<id>/`) with GET is refused instead of being redirected, and a reorder request that is not a script answers its status instead of redirecting.

The plugin's `Main` no longer has `addCategory()`, `editCategory()`, `deleteCategory()`, `saveCategories()`, `getPagesAndCategories()` or the public `$cats_and_pages` property. A plugin that called them uses `IdnoPlugins\StaticPages\Service\Categories` (`add()`, `rename()`, `remove()`, `move()`, `all()`), built over the `SiteSettings` service; `getCategories()` and `getPagesByCategory()` remain. The administration page's styles moved into `IdnoPlugins/StaticPages/css/staticpages.css`; a theme that styled the old inline attributes now styles the `staticpages-` classes.

### The static pages' edit, delete and view pages

`IdnoPlugins\StaticPages\Pages\Edit`, `Delete` and `View` are gone: the plugin's `Http/PageController` serves `/staticpage[s]/edit/[id/]`, `/staticpage[s]/delete/{id}/` and `/pages/{slug}`, and `Http/StaticPageWebmentions` takes the webmentions of a page's address. A plugin that extended one of the classes must be disabled before the upgrade. The delete address answers POST only, a page's own address answers GET, HEAD and POST, and any other method (a DELETE to `/pages/{slug}` included) gets the site's 404 page. A form that cannot be saved is drawn again with a 400 status, and a POST to the form address of a page that does not exist is the 404 page (it used to make a new page). A static page the viewer may not read (private, or for members only) is the site's 410 page, the answer of a missing page (it was 403). `/pages/<id>` no longer saves, or receives a webmention for, an entity that is not a static page. A static page's own address no longer accepts DELETE although a post's address does: a signed client deletes a page with a POST to `/staticpage[s]/delete/{id}/` or `/delete/{id}`.

### The Micropub endpoint

`IdnoPlugins\IndiePub\Pages\MicroPub\Endpoint` is deleted: `/micropub/endpoint/` is served by `IdnoPlugins\IndiePub\Http\MicropubController`, and `IdnoPlugins\IndiePub\Main::authenticate()` is gone with it. A plugin that extended the page or called `authenticate()` stops working. To accept an IndieAuth access token in a controller of your own, look the token up with `IdnoPlugins\IndiePub\Service\Tokens::ownerOf()` and hold the member for the request with `Session::authenticateStatelessly()`; `Service\Micropub::authenticate()` is the endpoint's own rule (a member's token, then the first administrator's API key, then a signed request) and takes the endpoint's `PageContext`. The `indiepub/post/start`, `indiepub/post/success` and `indiepub/post/failure` events carry the page being served as `page`, as they did, so a listener that calls `getInput()` or `uploads()` on it keeps working. The endpoint answers GET, HEAD (as GET) and OPTIONS for queries and POST for writes; PUT and DELETE answer the site's 404. Its answers carry `X-Content-Type-Options: nosniff` and `Vary: Accept`.

### ActivityPub's endpoints

`IdnoPlugins\ActivityPub\Pages\Actor`, `Outbox`, `Followers`, `Following`, `QuoteStamp`, `NodeInfoIndex`, `NodeInfo` and `Admin` are deleted: the addresses are served by `IdnoPlugins\ActivityPub\Http\ActorController`, `DiscoveryController` and `AdminController`, and a plugin that extended one of the classes stops working. Whether the site federates is asked of `IdnoPlugins\ActivityPub\Service\Federation::federates()` (the same rule as `Main::federates()`: not on a private site). These addresses answer GET and HEAD; any other method is the site's 404 page, and the administration page's POST, which did nothing, is gone.

`Pages\Inbox`, `Pages\SharedInbox` and `Pages\NotFederating` are deleted too: both inboxes are served by `IdnoPlugins\ActivityPub\Http\InboxController`. They answer GET and HEAD with the empty collection and POST with a delivery; PUT and DELETE answer the site's 404 page. Code that checks a signature of its own changes with them: `HTTPSignature::verify()` takes the public key and the Symfony `Request`, and reads the method, the request target, the headers and the body from it; `HTTPSignature::getRequestHeaders()` is gone (`HTTPSignature::headersOf($request)` gives the headers by lower-case name); and `ActivityHandler::handle()` takes the `Request` and, for a member's inbox, the member's handle.

## Code that was removed

### Removed classes, pages and settings

* Scripts that started Idno themselves with `new Idno\Core\Idno()` must `require` `Idno/start.php` instead, which boots Idno (the Symfony kernel and the legacy application) and returns. While the database needs an upgrade, `Idno/start.php` prints one line saying so and exits with status 1. Command-line tools should be console commands (`bin/console`; `idno.php` and `known.php` are aliases).
* The hand-written SQL backend classes `Idno\Data\MySQL` and `Idno\Data\AbstractSQL` (see "The old SQL backend is gone", above).
* The queue's classes `Idno\Core\AsynchronousQueue` and `Idno\Core\SynchronousQueue`, its worker plugin `ConsolePlugins/EventQueueService`, and the pages `/service/queue/list`, `/service/queue/dispatch/<id>` and `/service/queue/gc` (they answer 404). See "The queue of events" below.
* SwiftMailer. Mail is sent by Symfony Mailer. Nothing changes for existing settings: `smtp_host`, `smtp_port`, `smtp_username`, `smtp_password`, `smtp_secure` and `from_email` mean what they did (an empty port is 25, with `ssl` too; empty `smtp_secure` sends without encryption; `tls` is STARTTLS; `ssl://host` and `tls://host` are encrypted from the start; credentials are ignored with an empty host). This is checked against a capture of SwiftMailer 6.3.0's behaviour on the wire, and `Idno\Core\Email` has the same methods and the same return value. See "Mail", above.
* The cache classes `Idno\Caching\FilesystemCache`, `APCuCache`, `ArrayCache`, `StaticArrayCache` and `EphemeralCache`, and the `cache` setting that chose one: it is ignored now, with one warning in the log. Idno has one cache, a Symfony Cache filesystem pool in `cachepath` (else `var/cache/pool`; see `docs/install/config.md`). Entries the old `FilesystemCache` wrote under `uploadpath` are not read or deleted (a cache may be lost); remove the directory named by the md5 of your host there if you like. See "The cache" below.
* The unused helper classes `Idno\Common\MappingIterator`, `Idno\Stats\Counter` and `Idno\Stats\TotalTimer`. Nothing in Idno called them. `Idno\Stats\Timer` and the statistics collector (`Idno::site()->statistics()`) are unchanged.
* The PHP `gettext` extension is no longer required. Translations are read from the same `.po` and `.mo` files by Idno itself (see `docs/developers/languages/index.md`), and Idno no longer calls `setlocale()` or `putenv()` for the language, so the process's locale is whatever PHP or the web server set. The core translation domain is now `idno` everywhere (it was `known` for the registration and `idno` for `build-lang`): a core catalogue is `languages/<locale>/LC_MESSAGES/idno.po`. Code that relied on that `setlocale()` call for dates, number formats or sorting (`strftime()` with a name, `sprintf('%f')`, `sort()` with `SORT_LOCALE_STRING`) must set the locale itself. Nothing in Idno or its bundled plugins does.
* **`Migration` is deprecated.** `Idno\Core\Migration`'s static methods (`exportToFolder()`, `archiveExportFolder()`, `createCompressedArchive()`, `cleanUpFolder()`, `importWordPressXML()`, `importBloggerXML()`, `importFeedXML()`, `importImagesFromBodyHTML()`, `getExportRSS()`) stay for this release as delegates to the services in `Idno\Portability`; call those instead (see "Import and export" below).

### The installer and onboarding

`Idno\Core\Installer`, `WebInstaller`, `CLIInstaller` and the `Idno\Pages\Onboarding\*` pages are removed; the installation is `Idno\Install\*` (see [Installing Idno](../../install/instructions.md) for what a site owner sees). The template `shell/simple` and its partials, the templates under `onboarding/`, and `DefaultTemplate::sendSimpleShellHeaders()` are removed: a plugin that drew a page in the simple shell draws it in the ordinary page shell (`drawPage()`). The `onboarding/connect/networks` extension point no longer exists. The registration page no longer takes `onboarding` or `set_name`, and no longer triggers `site/firstadmin` (the installation's last step does); the list of required PHP extensions is `Idno\Install\ServerChecks::EXTENSIONS`. A plugin that created the first user by posting to `begin/register` (a test helper, a provisioning script) uses `php bin/console idno:admin:create`, or the service `Idno\Install\FirstAdministrator`.

### Core pages that controllers now serve

Every core page is a Symfony controller now, not an `Idno\Common\Page` class. A controller draws a page through a service and `Idno\Http\Page\PageRenderer`; the page's events, body class, headers and access rules are the page's as they were. A legacy `Page` class of your own is served only while the Legacy pages plugin is enabled. This is every class that was deleted, and what serves its address now:

| Class | Address | Now |
|---|---|---|
| `Idno\Pages\Feed` | `/feed.xml`, `/feed`, `/rss.xml` | `HomepageController::feed()`, `HomePages::feed()` |
| `Idno\Pages\Search\Forward` | `/search` | `HomepageController::search()`, `HomePages::search()` |
| `Idno\Pages\Search\Tags` | `/tag/<tag>` | `HomepageController::tag()`, `HomePages::tag()` |
| `Idno\Pages\Txt\Robots` | `/robots.txt` | `SiteFilesController::robots()`, `Discovery\SiteFiles::robots()` |
| `Idno\Pages\Chrome\Manifest` | `/chrome/manifest.json` | `SiteFilesController::manifest()`, `SiteFiles::manifest()` |
| `Idno\Pages\Chrome\ServiceWorker` | `/service-worker.js`, `/service-worker.min.js` | `SiteFilesController::serviceWorker()`, `SiteFiles::serviceWorker()` |
| `Idno\Pages\Webfinger\View` | `/.well-known/webfinger` | `WebfingerController`, `Discovery\Webfinger::answer()` |
| `Idno\Pages\Search\Mentions` | `/search/mentions.json` | `MentionSearchController`, `Discovery\MentionSearch::answer()` |
| `Idno\Pages\Service\Security\CSRFToken` | `/service/security/csrftoken/` | `FormTokenController` |
| `Idno\Pages\Entity\Bookmarklet` | `/bookmarklet.js` | none: the address is gone |
| `IdnoPlugins\StaticPages\Pages\Homepage` | `/` (a subclass of the shell that hijacked the root) | the `homepage/replace` event, answered by `IdnoPlugins\StaticPages\HomepageReplacement` |
| `Idno\Pages\Homepage` | `/`, `/content/<types>` | deleted: `HomepageController` and `HomePages` serve the page, which keeps the name for its body class and events |
| `Idno\Pages\Entity\Shortlink` | `/s/<code>` | `ShortlinkController::go()`, `Idno\Http\Controller\Permalink\ShortlinkPages::go()` |
| `Idno\Pages\Annotation\View` | `<post address>/annotations/<id>?`, `/view/<id>/annotations/<id>?` | `AnnotationController::show()`, `Idno\Http\Controller\Permalink\AnnotationPages::show()` |
| `Idno\Pages\Annotation\Post` | `/annotation/post` (a member's like or reply) | `AnnotationController::post()` |
| `Idno\Pages\Annotation\Delete` | `<post address>/annotations/<id>/delete`, `<post address>/annotation/delete` | `AnnotationController::delete()` |
| `Idno\Pages\Entity\Share` | `/share/` (the bookmarklet's page) | `ContentController::share()`, `Idno\Http\Controller\Content\ContentPages::share()` |
| `Idno\Pages\Entity\View` | a post's permalink (every content type's, and `/view/<id>`) | kept as the route table's placeholder for a permalink pattern, and no page: `PermalinkController::view()` and `Idno\Http\Controller\Permalink\PermalinkPages` serve it |
| `Idno\Pages\User\View` | a member's profile (`/profile/<handle>`, its friendly content paths, and `/actor/<handle>` where the ActivityPub plugin is not enabled) | kept as the route table's placeholder for a profile pattern, and no page: `ProfileController::view()` and `Idno\Http\Controller\Profile\ProfilePages` serve it |
| `Idno\Pages\File\View` | `/file/<id>` and `/file/<id>/<name>` | `FileController::serve()`, `Idno\Http\Controller\File\FilePages::serve()` |
| `Idno\Pages\Webmentions\Endpoint` | `/webmention/` | `WebmentionController`, `Idno\Http\Webmention\WebmentionEndpoint` |
| `Idno\Pages\Pubsubhubbub\Callback` | `/pubsub/callback/<subscriber>/<subscription>` | `WebSubController`, `Idno\Http\Controller\WebSub\WebSubCallbacks` |
| `Idno\Pages\Drafts` | `/drafts/` | `MemberPagesController::drafts()`, `Idno\Http\Controller\Member\MemberPages::drafts()` |
| `Idno\Pages\Session\Login` | `/session/login` | no longer a page: `SessionController::login()` and `Idno\Http\Controller\Session\SessionPages` serve the form |
| `Idno\Pages\Session\CurrentUser` | `/currentUser` | `CurrentUserController::show()` |
| `Idno\Pages\Session\Logout` | `/session/logout` | `SessionController::logout()` |
| `Idno\Pages\Account\Register` | `/account/register` | `RegistrationController::register()` |
| `Idno\Pages\Account\Password`, `Idno\Pages\Account\Password\Reset` | `/account/password`, `/account/password/reset` | `PasswordResetController::request()` and `reset()` |
| `Idno\Pages\Admin\About`, `Welcome`, `Statistics` and `Diagnostics` | `/admin/about/`, `/admin/welcome/`, `/admin/statistics/`, `/admin/diagnostics/` | `AdminController` and `Idno\Http\Controller\Admin\AdminPages` |
| `Idno\Pages\Admin\Home` | `/admin/` | `AdminController` and `Idno\Http\Controller\Admin\AdminPages` |
| `Idno\Pages\Admin\Homepage` | `/admin/homepage/` | the bundled `HomepageTypes` plugin's `IdnoPlugins\HomepageTypes\Http\AdminController` |
| `IdnoPlugins\Like\Pages\Callback` | `/like/callback/` | the bundled `Like` plugin's `IdnoPlugins\Like\Http\CallbackController` |
| `IdnoPlugins\Webhooks\Pages\Admin` | `/admin/webhooks/` | the bundled `Webhooks` plugin's `IdnoPlugins\Webhooks\Http\AdminController` |
| `IdnoPlugins\IndiePub\Pages\Account`, `Add` and `Revoke` | `/account/indiepub/`, `/account/indiepub/add/`, `/account/indiepub/revoke/` | the bundled `IndiePub` plugin's `IdnoPlugins\IndiePub\Http\AccountController` |
| `IdnoPlugins\IndiePub\Pages\IndieAuth\Approve` | `/indieauth/approve/` | the bundled `IndiePub` plugin's `IdnoPlugins\IndiePub\Http\ApproveController` |
| `IdnoPlugins\IndiePub\Pages\IndieAuth\Auth` and `Token` | `/indieauth/auth/`, `/indieauth/token/` | the bundled `IndiePub` plugin's `IdnoPlugins\IndiePub\Http\AuthController` and `TokenController` |
| `IdnoPlugins\Styles\Pages\Admin` | `/admin/styles/` | the bundled `Styles` plugin's `IdnoPlugins\Styles\Http\AdminController` |
| `IdnoPlugins\Styles\Pages\Styles\Site` | `/styles/site/` | the bundled `Styles` plugin's `IdnoPlugins\Styles\Http\StylesheetController` |
| `Idno\Pages\Admin\Plugins` and `Themes` | `/admin/plugins/`, `/admin/themes/` | `ExtensionsController` and `Idno\Http\Controller\Admin\ExtensionPages` |
| `Idno\Pages\Admin\LegacyTables` | `/admin/legacytables/` | `LegacyTablesController` and `Idno\Http\Controller\Admin\LegacyTablesPages` |
| `Idno\Pages\Admin\Email` and `EmailTest` | `/admin/email/`, `/admin/emailtest/` | `MailSettingsController` and `Idno\Http\Controller\Admin\MailSettingsPages` |
| `Idno\Pages\Admin\Users` | `/admin/users/` | `UsersController` and `Idno\Http\Controller\Admin\UserPages` |
| `Idno\Pages\Search\User` | `/search/users/` | `UsersController` and `Idno\Http\Controller\Admin\UserPages` |
| `Idno\Pages\Account\Export`, `Export\RSS` and `Export\WXR` | `/account/export/`, `/account/export/rss/`, `/account/export/wxr/` | `PortabilityController` and `Idno\Http\Controller\Portability\PortabilityPages` |
| `Idno\Pages\Admin\Export`, `Export\Generate`, `Export\RSS` and `Export\WXR` | `/admin/export/`, `/admin/export/generate/`, `/admin/export/rss/`, `/admin/export/wxr/` | `PortabilityController` and `PortabilityPages` |
| `Idno\Pages\Admin\Import` | `/admin/import/` | `PortabilityController` and `PortabilityPages` |
| `Idno\Pages\Account\Settings` | `/account/settings/` | `AccountController` and `Idno\Http\Controller\Account\AccountPages` |
| `Idno\Pages\Account\Settings\Tools` and `Following` | `/account/settings/tools/`, `/account/settings/following/` | `AccountController` and `AccountPages` |
| `Idno\Pages\Account\Settings\Following\Bookmarklet` | `/account/settings/following/bookmarklet/` | `FollowController` and `Idno\Http\Controller\Account\FollowPages` |
| `Idno\Pages\Admin\Dependencies` | `/admin/dependencies/` | none: what it showed is a section of the Diagnostics page |
| `Idno\Pages\Account\Settings\Feedback`, `FeedbackConfirm`, `Idno\Pages\Admin\Logs` and `Idno\Pages\Service\Db\Optimise` | `/account/settings/feedback/`, `/admin/logs/`, `/service/db/optimise` | none: nothing used them |
| `Idno\Pages\Following\Home`, `Add`, `Confirm` and `Refresh` | `/following/`, `/following/add/`, `/following/confirm/`, `/following/refresh/` | none: the feed reader is removed |
| `Idno\Pages\Stream\Home` | `/stream/` | none: the address is gone and is the site's 404 page |
| `Idno\Pages\Entity\Autosave` and `Idno\Core\Autosave` | `/autosave/` | none: the Idno 2026 look never saved a draft as a member typed, and the Text and Event forms no longer fill a new post from what the server stored |
| `Idno\Pages\Entity\Withdraw` | `/withdraw/<id>` | none: nothing linked to it |
| `Idno\Pages\File\Upload` and `Picker`, with the templates `file/picker` and `file/picker/*` | `/file/upload/`, `/file/picker/`, `/filepicker/` | none: the only callers were two functions of the editor script that nothing used |
| `Idno\Pages\File\Mint` | `/file/mint/` | none: it failed on every request |
| `Idno\Pages\Service\System\Log` | `/service/system/log/` | none: nothing bundled used it |
| `Idno\Core\Reader`, `Idno\Entities\Reader\Feed`, `FeedItem` and `Subscription` | none | none: the feed reader is removed |

A plugin that extends one of the deleted classes stops the site booting (the autoloader throws while the plugin registers its pages): disable it before you upgrade. What differs for your plugin, in one list:

* A legacy page of yours registered for one of these paths takes it only while the Legacy pages plugin is enabled.
* POST, PUT, PATCH and DELETE of a moved path answer the site's 404 page, and a request with a malformed `Host` is refused with a 400 (a POST to `/feed.xml` was a redirect to the home page).
* A webmention aimed at one of the moved non-content paths (the feeds, the search, the tags and the small endpoints) is refused with `target_not_found`.
* `/bookmarklet.js` is gone. `/tag//` is the 404 page (it was the tag `/`). A static home page's body class and `page_class` are `idno_pages_homepage` and `Idno\Pages\Homepage`.
* A feed or a tag page fires the page's events once, with `page_class` `Idno\Pages\Homepage`.
