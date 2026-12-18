# Pages in Idno

A page of your plugin is a controller: a class in your plugin's `Http/` folder with a route that says where it answers and `#[SitePage]` that says what kind of page it is. The controller takes its input from a `PageContext`, draws through `PageRenderer`, and returns a `Response`. It never calls `header()`, `echo` or `exit`.

If you have a page that extends `\Idno\Common\Page`, it still works, and [Upgrading](upgrading.md) shows how to move it.

## A controller

This is the Webhooks plugin's settings page. It is for an administrator, answers GET with the form and POST with the save, and goes back to the form after saving. The `form()` method draws the form, and `save()` stores what was posted:

    <?php

    declare(strict_types=1);

    namespace IdnoPlugins\Webhooks\Http;

    use Idno\Config\SiteSettings;
    use Idno\Http\Page\PageContext;
    use Idno\Http\Page\PageRenderer;
    use Idno\Http\Page\SessionMessages;
    use Idno\Http\Page\SiteAddresses;
    use Idno\Http\Page\SitePage;
    use Idno\Templating\TemplateTranslation;
    use IdnoPlugins\Webhooks\Service\WebhookList;
    use Symfony\Component\HttpFoundation\Response;
    use Symfony\Component\HttpKernel\Attribute\AsController;
    use Symfony\Component\Routing\Attribute\Route;
    use Symfony\Component\Security\Http\Attribute\IsGranted;

    #[AsController]
    #[IsGranted('ROLE_ADMIN')]
    final class AdminController
    {
        private const SETTING = 'webhook_syndication';

        public function __construct(
            private readonly PageRenderer $renderer,
            private readonly SiteSettings $settings,
            private readonly TemplateTranslation $translation,
            private readonly SessionMessages $messages,
            private readonly SiteAddresses $addresses,
        )
        {
        }

        #[Route('/{lead}admin/webhooks{slash}', name: 'admin', requirements: ['lead' => '/?', 'slash' => '/?'], defaults: ['lead' => '', 'slash' => ''], methods: ['GET', 'HEAD', 'OPTIONS', 'POST'])]
        #[SitePage(name: 'IdnoPlugins\Webhooks\Pages\Admin', settingsPage: true, methods: ['GET', 'POST'])]
        public function __invoke(PageContext $page): Response
        {
            return $page->request()->isMethod('POST') ? $this->save($page) : $this->form($page);
        }

        private function form(PageContext $page): Response
        {
            $webhooks = $this->settings->get(self::SETTING);

            return $this->renderer->page($page, [
                'title' => $this->translation->translate('Webhooks'),
                'body' => $this->renderer->templateOnACopy('webhooks/admin/home', ['webhooks' => is_array($webhooks) ? $webhooks : []]),
            ]);
        }

        private function save(PageContext $page): Response
        {
            $form = WebhookList::fromForm($page->input('webhooks'), $page->input('titles'));
            foreach ($form['refused'] as $text) {
                $this->messages->addError(htmlspecialchars($this->translation->translate("%s doesn't seem to be a valid URL.", [mb_substr($text, 0, 200)]), ENT_QUOTES));
            }
            if (!$this->settings->isOverridden(self::SETTING)) {
                $this->settings->set(self::SETTING, $form['hooks']);
                $this->settings->save();
                if ($form['refused'] === []) {
                    $this->messages->add($this->translation->translate('The webhooks were saved.'));
                }
            }

            return $this->renderer->redirect($page, $this->addresses->displayUrl() . 'admin/webhooks/');
        }
    }

`addError()` and `add()` of `SessionMessages` queue a message that is shown on the next page. A message is HTML, so text from outside goes through `htmlspecialchars()` first, as above. The settings page needs a link in the administration menu: see [the plugin class](class.md#registerpages).

Idno builds the class, passes the constructor what it asks for, and calls the action that matches the request. The constructor takes services; see [Services](services.md) for what you can ask for.

## Routes

A route is a `#[Route]` attribute on the action. Idno reads the routes of every class in `Http/` while your plugin is enabled. A route follows one convention:

    #[Route('/{lead}admin/webhooks{slash}', name: 'admin', requirements: ['lead' => '/?', 'slash' => '/?'], defaults: ['lead' => '', 'slash' => ''], methods: ['GET', 'HEAD', 'OPTIONS', 'POST'])]

* The path is `/{lead}`, then the address without its leading slash, then `{slash}`. `{lead}` and `{slash}` make one route answer `/x`, `/x/`, `//x` and `//x/`, as the legacy patterns did. A page at the site's root is `/{slash}`.
* `requirements` and `defaults` give `lead` and `slash` as above.
* `methods` lists what the route answers. A page that reads lists `GET`, `HEAD` and `OPTIONS`. A page that also takes a form lists `POST` as well.
* `name` is yours and must be unique in your plugin. Idno prefixes it with `plugin_` and your plugin's name in lower case: the `callback` route of the Like plugin is `plugin_like_callback`. Use that name with `debug:router` and the URL generator.

A part of the address that changes is a placeholder with a requirement. The static page's edit address takes an id:

    #[Route('/{lead}staticpage/edit/{id}{slash}', name: 'edit', requirements: ['lead' => '/?', 'slash' => '/?', 'id' => '[A-Za-z0-9\-]+'], defaults: ['lead' => '', 'slash' => ''], methods: ['GET', 'HEAD', 'OPTIONS', 'POST'])]

The action takes it as an argument: `public function edit(PageContext $page, string $id): Response`. Always give a placeholder a requirement. A placeholder that may hold any byte also needs `utf8: false` (the ActivityPub inbox's `{handle}` does). `$page->arguments()` gives the placeholders in order, for an action that does not name them.

More than one `#[Route]` can sit on one action when one page has several addresses. Do not give an action default values for its arguments when its routes have a different number of placeholders: the router would take them for optional parts of the first route.

A route for a plugin that is not enabled answers with the site's 404 page. When a plugin route and one of Idno's controllers both claim the same address and method, Idno's controller serves it. An address that Idno's older route table serves (`/profile/...`, `/actor/...`) goes to your controller only when you reserve it with `reserveForController()` (see [Reserving an address](#reserving-an-address)). A route Idno cannot compile (a placeholder used twice, a requirement that is not a valid pattern) leaves the plugin out as one that could not be loaded, and the plugins page says why.

### Pages under /account/ and /admin/

A page under `/account/` is closed to signed API requests, because credentials live there. A controller on an address that starts with `/account/` must say so with `accountPage: true` in `#[SitePage]`. An address under `/admin/` needs `settingsPage: true` or `accountPage: true`. A route that does neither, or whose controller has no `#[SitePage]` at all (a plain JSON endpoint, say), is dropped, and Idno logs a warning. Both kinds also need `#[IsGranted]`: `ROLE_ADMIN` for the administration pages and `ROLE_USER` for an account page.

## What #[SitePage] says

`#[SitePage]` marks an action as a page of the site, so that the page gets its events, its template type, its body class and its form token check. Its arguments:

* `name`: the label the body class and the page events know the page by. The bundled plugins keep the name of the class that used to serve the page, for example `IdnoPlugins\Like\Pages\Callback`.
* `methods`: the methods the page serves. The default is `['GET']`. HEAD comes with GET and OPTIONS is always answered. A page that adds POST, PUT, DELETE or PATCH lists `GET` as well: `['GET', 'POST']`. A method not listed gets the site's 404 page.
* `publicOnPrivateSite`: a visitor of a private site may see the page, where the site would otherwise ask them to sign in. The Styles plugin's stylesheet is one, so a private site's sign-in page is styled.
* `settingsPage` and `accountPage`: see above.
* `defaultType`: the template type the page answers when the request asks for none. `defaultType: 'json'` is a page that answers JSON.
* `markdownPermalink`: the page is a post's address and answers its `.md` form. The StaticPages plugin's page does.
* `formTokenReplacedBy`: see [the form token](#the-form-token).
* `shell`: only for a deprecated shell. A new page does not set it.

## Reserving an address

Idno's older router keeps a table of patterns, and it still looks an address up there first. When the table has a page for the address too, because core registers one (`/profile/...`, `/actor/...`) or because a broader pattern would match first, the router has to be told that a controller serves it. Do that with `reserveForController()` in `Main::registerPages()`:

    function registerPages()
    {
        $routes = \Idno\Core\Idno::site()->routes();
        $routes->reserveForController('/like/callback/?');
    }

The pattern is the legacy one: a leading slash and a trailing `/?`. A pattern with placeholders uses regular expressions, as the StaticPages plugin's does: `reserveForController('/staticpages?/edit/([A-Za-z0-9\-]+)/?')`. If the table has the same pattern, the reservation replaces it in place, and if it does not, the reservation is added in front of the others.

An address that is new, and that no other pattern matches, works without a reservation. The bundled plugins reserve every address of their controllers all the same, so that the choice never depends on which pattern was registered first. Reserving costs nothing, so reserve when you are not sure.

A plugin that is not enabled reserves nothing, and its addresses answer with the site's 404 page.

## Input

`PageContext` gives a controller what the request carries:

* `$page->text('name')` is a field of the request as text: an empty string when it is missing or is not text. Prefer it.
* `$page->input('name', $default)` is a field of the request, whether it came in the query, the form or a JSON body. It may be an array.
* `$page->file('photo')` is one uploaded file and `$page->files('photos')` a list of them.
* `$page->request()` is the Symfony `Request`, for the method, the headers and the rest.
* `$page->isXhr()`, `$page->requestUri()` and `$page->arguments()` say how the page was asked for.
* `$page->entity()` and `$page->owner()` are the post and the member a page is about, when it has set them with `setEntity()` and `setOwner()`.

A value from a request is text or it is nothing. Escape a value where you print it, and do not log a request's value without `LogText::clean($value, $length)`, which removes control characters and bounds the length.

## Drawing the page

`PageRenderer` draws and answers:

* `$renderer->page($page, ['title' => ..., 'body' => ...])` draws the page in the site's shell, or as JSON, Markdown or another template type when the request asks for one. Every variable you pass is printed in a JSON answer, so a secret is no variable of the page.
* `$renderer->template('plugin/template', $variables)` draws a template to text, for the page's `body`. `$renderer->templateOnACopy(...)` draws it on a copy of the page's template object, for a template that holds a secret.
* `$renderer->redirect($page, $address)` is the redirect. An address that came from a request goes through `\Idno\Http\RedirectTarget::sanitize()` first.
* `$renderer->notFound($page)`, `gone($page)`, `denied($page)` and `error($page, $exception)` are the site's own error pages, with the right status.

The page can also set what the answer carries: `$page->setStatus(201)`, `$page->addHeader('X-Name', 'value')`, and `$page->setCaching([...])`, which is the only way a page asks for caching. It takes the caching headers by name, each a string or a list of strings: `$page->setCaching(['Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0', 'Pragma' => 'no-cache'])` asks for no caching, and the Styles stylesheet asks for five minutes with `Cache-Control`, `Pragma` and `Expires`. `$page->answerConditionally($timestamp)` and `$page->setLastModified($timestamp)` answer a conditional request. Do not call `header()`, `echo` or `exit`.

The Styles plugin's stylesheet shows a page that is not HTML: it builds its own `Response`, sets its type and its ETag, and asks for five minutes of caching.

## Templates and translations

A template of your plugin is in `templates/default/` and is found by name: `$renderer->template('webhooks/admin/home', ...)` is `IdnoPlugins/Webhooks/templates/default/webhooks/admin/home.html.twig`. Use Twig. See [Templating](../templating/index.md) and [Extending templates](../templating/extending.md).

A text a controller shows goes through `Idno\Templating\TemplateTranslation::translate($text, $substitutions)`, and a template uses `{{ t('Text') }}`. Register the plugin's translations in `registerTranslations()`; see [Translating Idno](../languages/index.md). A helper of your controller that translates the text it is given marks that parameter `#[TranslatedText]`, so that `build-lang` finds the strings its callers pass, as long as the calls are literals in the same file (see [A method that translates the text it is given](../languages/index.md#a-method-that-translates-the-text-it-is-given)).

## Permissions

A permission is an attribute on the class or the action:

* `#[IsGranted('ROLE_USER')]`: a signed-in member. A visitor gets the site's 403 page.
* `#[IsGranted('ROLE_ADMIN')]`: an administrator.
* `#[IsGranted(\Idno\Security\SitePermission::WRITE)]`: a member the site lets write.

`ROLE_ADMIN` is never granted to a request that is authenticated by an API signature or token, even for an administrator, where the 1.x gatekeeper `adminGatekeeper()` let an administrator's signed request through. An administration page is for a person in a browser.

A page that needs a finer check, such as whether this member may edit this post, checks in the action with `canEdit()` and returns `$renderer->denied($page)` before it changes anything. A valid form token or signature proves only who is asking. To learn who is asking, see [the signed-in member](services.md#the-signed-in-member).

## The form token

A page that changes something is asked for a form token. For a state-changing method (anything but GET, HEAD and OPTIONS) Idno checks the session's token before it calls the action of a page marked `#[SitePage]`, so that controller has no `#[IsCsrfTokenValid]`. A controller without `#[SitePage]` is a plain Symfony controller and gets none of this: it asks for both a member and the token itself, with `#[IsGranted('ROLE_USER')]` and `#[IsCsrfTokenValid(\Idno\Security\FormToken::ID, tokenKey: \Idno\Security\FormToken::FIELD)]`. Use `#[SitePage]` for any page a person sees. A form prints the token with `{{ form_token('/admin/webhooks/') }}`; see [Forms](forms.md).

Some pages are asked by other servers, which have no browser session: an ActivityPub inbox, the Micropub endpoint, the IndieAuth token endpoint. Such a page says what proves the request instead, and Idno makes the request stateless, so it is never served as the signed-in member of a browser session it happens to carry:

    #[SitePage(name: 'IdnoPlugins\ActivityPub\Pages\Inbox', publicOnPrivateSite: true, methods: ['POST', 'PUT', 'DELETE'], formTokenReplacedBy: self::SIGNED)]

`formTokenReplacedBy` is a sentence that names the credential, such as "the HTTP signature of the sending server, verified against its actor's published key before anything is stored". The page must verify that credential itself. It needs a state-changing method, cannot be an account or settings page, and never carries `#[IsGranted]`.

## Receiving webmentions

A webmention aimed at a page of yours is accepted only if a service says the page takes it. Write a service in `Service/` or `Http/` that implements `Idno\Http\Webmention\ReceivesWebmentions` and is tagged with the page's `#[SitePage]` name. The StaticPages plugin's page takes mentions like this:

    #[AsTaggedItem(index: 'IdnoPlugins\StaticPages\Pages\View')]
    final class StaticPageWebmentions implements ReceivesWebmentions
    {
        private const ROUTE = 'plugin_staticpages_view';

        public function receivesFor(string $route): bool
        {
            return $route === self::ROUTE;
        }

        public function accepts(string $route, array $arguments): bool
        {
            // whether the address names something there, that a visitor may see
        }

        public function receiveWebmention(string $route, array $arguments, ReceivedWebmention $mention): bool
        {
            // keeps the mention
        }
    }

`receivesFor()` says which of the page's routes takes a mention, by the route's full name. `$arguments` are the route's placeholders in order. `ReceivedWebmention` holds `source` and `target` (the two addresses), `sourceResponse` (the fetched source, as `Webservice` answers: `response` and `content`) and `sourceMf2` (its parsed microformats). `accepts()` is asked before the sender's page is fetched, and answers false for what is not there and for what a visitor may not see, in one answer. `receiveWebmention()` keeps the mention. A page with no receiver is a target that does not exist.

## A content type's form and delete

A content type does not write its own form, delete or post pages. Three registrations in `registerPages()` give it all three with the site's own pages:

    $routes = \Idno\Core\Idno::site()->routes();
    $routes->addContentEditRoute('/like/edit/?', ContentType::class);
    $routes->addContentEditRoute('/like/edit/:id/?', ContentType::class);
    $routes->addContentDeleteRoute('/like/delete/:id/?', ContentType::class);
    $routes->addRoute('/bookmark/:id/.*', '\Idno\Pages\Entity\View');

The first two are the form of a new post and of a stored one, and the third is the delete. The last is the page that shows a post: its pattern is the address your entity's `getURL()` makes, and `Idno\Pages\Entity\View` is the site's permalink page. See [the plugin class](class.md#registerpages) for what the Like plugin's `registerPages()` holds, and why this `addRoute()` is not deprecated.

The form draws `entity/<YourEntityClass>/edit` and saves with your entity's `saveDataFromInput()`. Your `ContentType` class can say more, each with a default:

* `formTitle(Entity $entity)`: the page's title (`New <title>` for a new post, `Edit <title>` for a stored one).
* `formVariables(Entity $entity, \Closure $input)`: the template's variables (`['object' => $entity]`). `$input('name')` is a field of the request as text, or null when it has none.
* `newEntity()`: the post a new form describes. It is also built when the form is posted, so it must have no side effect.
* `protected $editWrapper`: whether the form is drawn inside `entity/editwrapper` (true).

An XHR GET of the form answers the whole page, with the headers of the request that is not XHR. A form that must answer an XHR with only the form is a controller. Idno's pages refuse the form of a stored post to a member who may not edit it, answer the site's 404 page for an id that names no post of this type, and draw a form that cannot be saved again with what was typed, at status 400.

## Replacing the home page

To replace the home page from a plugin, listen to `homepage/replace` instead of taking the route; see [Replacing the home page](upgrading.md#replacing-the-home-page-the-homepagereplace-event).

## Pages written as Page classes

A page that extends `\Idno\Common\Page` and is registered with `addRoute()` or `hijackRoute()` still works, and is deprecated. It writes with `header()` and `echo` and keeps its own exceptions. New pages are controllers. [Upgrading](upgrading.md#moving-a-legacy-page-to-a-controller) walks through moving one, and lists what replaces each helper.
