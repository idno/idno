# A tour of the codebase

This page shows what each folder is for, which classes are worth reading first, and how to find the code behind anything you see on a site. It assumes you have [a development site](setup.md) to look at.

## The big picture

Idno is two layers. The outer layer is a Symfony 8 kernel, `Idno\Kernel`. The inner layer is the application Idno has always been: a site object, entities, plugins, events and templates, written before the Symfony layer existed. The kernel boots the inner layer and the two share one container and one event dispatcher. New code goes in the outer layer, and the inner layer is being moved across a step at a time while the site keeps working.

A request goes like this:

1. `index.php` builds the request and hands it to `Idno\Http\FrontController`, which asks the kernel to handle it.
2. The kernel boots. A site with no `configuration/config.ini` is shown the installer. `Idno\Legacy\LegacyBootstrap` starts the inner layer: the settings, `Idno::site()`, the session and the enabled plugins.
3. Symfony's router picks a controller. A page of the site is a controller class with `#[Route]` (where it answers) and `#[SitePage]` (what kind of page it is). The controller does its work and returns a `Response`, usually drawn through `PageRenderer`.
4. Around the controller, a listener, `Idno\Http\Page\PageRequestListener`, runs what every page shares: the page events, the template type, the walled garden, the form token and the headers.

Addresses that are decided while the site starts are the exception. A post's permalink, a member's profile and a content type's form are registered at run time by the core and by plugins, through `addRoute()` and `addContentEditRoute()`. The route table picks a placeholder class for such an address, and a controller serves it as a site page all the same.

Idno no longer serves classes that extend `Idno\Common\Page`; a 1.x plugin that has them needs the Legacy pages plugin (see [Upgrading a plugin or theme](plugins/upgrading.md)).

Four ideas carry most of the rest:

* **Entities** are the things a site stores: posts, members, files. Each is an object of a class that extends `Idno\Common\Entity`, stored as one record.
* **Templates** turn data into output: HTML, but also JSON, RSS, Markdown and mail.
* **Events** let code react to what other code does. Saving a post triggers `saved`, and a plugin listens.
* **Plugins** add to all of the above. Each kind of post is a plugin, and so is most of what Idno does beyond the basics.

## The folders

| Folder | What it holds |
|---|---|
| `index.php`, `bin/console` | The web entry point and the command line. `idno.php` and `known.php` are older names for the console |
| `Idno/` | The core. Subfolders below |
| `IdnoPlugins/` | One folder for each plugin: the bundled ones, and yours |
| `ConsolePlugins/` | Four always-on console commands: `Example`, `Export`, `GhostExport`, `BuildLanguage` |
| `Themes/` | One folder for each theme |
| `templates/` | The core's templates, one folder for each template type (`default`, `json`, `rss`, `email` and more) |
| `config/` | Symfony's configuration: the services and the route table |
| `configuration/` | Your site's `config.ini`. Never committed |
| `css/`, `js/`, `frontend/` | The shipped style sheets and scripts, and the Vite sources they are built from |
| `languages/` | The core's translations |
| `Tests/` | The test suites and the test rig |
| `data/`, `var/`, `Uploads/` | The SQLite database; the compiled container, cache and sessions; uploaded files |
| `docs/` | This documentation |

Inside `Idno/`:

| Folder | What it holds |
|---|---|
| `Http/` | The front controller, the controllers of the site's pages in `Http/Controller/`, and `Http/Page/` with the lifecycle, `PageRenderer` and `SitePage` |
| `Core/`, `Common/` | The inner layer: `Idno`, the services it hands out, and the base classes you extend (`Entity`, `Plugin`, `ContentType`, `Theme`) |
| `Legacy/` | Adapters between the two layers. New code does not depend on them |
| `Entities/` | Core entity types: `User`, `File`, `AccessGroup` and others |
| `Storage/`, `Identity/` | Record stores, the entity repository, migrations and the file store; record ids |
| `Templating/` | The template cascade and the Twig and PHP engines |
| `Security/` | Who is making the request, passwords, form tokens |
| `Config/` | Boot configuration and the site's settings |
| `Queue/`, `Mail/`, `Cache/` | Work done later, mail, the cache |
| `Install/`, `Upgrade/` | The installer; the schema upgrade and the copy of a 1.x site |
| `Console/` | The console application and Idno's commands |

## Classes worth reading first

| File | Why |
|---|---|
| `Idno/Kernel.php` | How the kernel is built, what `APP_ENV` and `APP_DEBUG` do, and when the inner layer boots |
| `Idno/Http/Page/PageRequestListener.php` | What happens around every site page |
| `Idno/Http/Page/SitePage.php` | The attribute that makes a controller a page, with every option it takes |
| `IdnoPlugins/Webhooks/Http/AdminController.php` | A small, complete controller (the [Pages](plugins/pages.md) page explains it) |
| `Idno/Core/Idno.php` | The site object. Its `registerPages()` registers the core's permalink routes |
| `Idno/Common/Entity.php` | Saving, finding, drawing, permissions, comments. Long: read `save()`, `canEdit()` and `canRead()` first |
| `Idno/Common/Plugin.php` and `ContentType.php` | What a plugin and a kind of post are, and the order a plugin's methods run in |
| `Idno/Core/EventDispatcher.php` | How events are triggered and heard |
| `Idno/Templating/TemplateCascade.php` | How a template name becomes a file |
| `Idno/Storage/EntityRepository.php` | How entities are stored and queried |

To call a service from legacy code, such as an entity or a plugin's `Main`, you use the site object: `\Idno\Core\Idno::site()->events()`. Controllers, services and commands do not. They take what they need in their constructor and the container supplies it, which is what makes them easy to test. Both rules are in [Services](plugins/services.md).

## The bundled plugins, and what each is a good example of

| Plugin | Read it to see |
|---|---|
| `Status` | The smallest content type: an entity, a content type, a form and a template. Start here |
| `Text` | A post with a title and a body |
| `Like` | A controller and a service that fetch a page the member typed, safely |
| `Photo`, `Media` | Taking file uploads and attaching them to a post |
| `Event` | Two related kinds of post, events and RSVPs |
| `Checkin` | A post type that brings JavaScript of its own |
| `Video` | A post that embeds a video from another site, with a settings page |
| `StaticPages` | Pages outside the stream, with their own routes and administration |
| `HomepageTypes` | Changing what the home page lists, by listening to an event |
| `Styles` | A small administration page that stores a setting and adds to the page head |
| `Webhooks` | An administration settings page, and sending posts somewhere else |
| `Portfolios` | Your own entities, pages under a member's profile and a menu entry |
| `Moderation` | A larger plugin: entities, several controllers, its own style sheet and script |
| `IndiePub` | Token authentication (IndieAuth) and an API endpoint (Micropub) |
| `ActivityPub` | Federation: signed requests both ways, and delivery through the queue |
| `Atmosphere` | Writing posts to the AT Protocol through the queue |
| `LegacyPages` | Keeping 1.x plugins' page classes working. Off on a new site |

A plugin can add commands in a `Console/` folder (see [Console commands](plugins/console.md)); `ConsolePlugins/Example` is the smallest command to read.

## How to find the code behind something

**Behind a page address.** Page routes are attributes on controllers. Search for the address without its leading slash, because routes are written as `/{lead}account/settings{slash}` (`{lead}` and `{slash}` make `/account/settings`, `/account/settings/` and the doubled-slash forms one route):

    grep -rn "account/settings" Idno/Http IdnoPlugins/*/Http

The match is a `#[Route]` above a method, in a controller. On a running site, `composer console -- debug:router --show-controllers` lists every route with its controller. It does not list the addresses decided at run time (a post, a profile, a content type's form). Those are registered with `addRoute()` or `addContentEditRoute()`, in `Idno/Core/Idno.php` for the core and in a plugin's `Main::registerPages()`.

**Behind a template name.** A name such as `entity/Status` is a path under a `templates/<type>/` folder, with the extension `.html.twig` or `.tpl.php`. The page's HTML is the `default` type, so look in `templates/default/` and in each plugin's `templates/default/`:

    find templates IdnoPlugins Themes -path '*/default/entity/Status*'

You find `IdnoPlugins/Status/templates/default/entity/Status.html.twig`, and `Status/edit.html.twig` beside it is the form. A plugin's or a theme's template of the same name replaces the core's. Feeds, JSON, Markdown, ActivityPub and mail look in their own type's folder first, then `classic`, then `default`. [Templates](templating/index.md) explains the cascade.

**Behind an event.** An event's name is a string. Search for it quoted, and read the three kinds of match:

    grep -rn "'saved'" Idno IdnoPlugins

`triggerEvent('saved', ...)` is where it happens (`Idno/Common/Entity.php`). `addListener('saved', ...)` in a `Main::registerEventHooks()` is a listener. `#[AsEventListener(event: 'saved')]` on a service method is also a listener. On a running site, `composer console -- debug:event-dispatcher saved` lists the listeners that are registered. [Events](plugins/events.md) lists the events a plugin hears.

**Behind a setting.** A setting is a property of the configuration, `config()->loglevel` in legacy code, or `SiteSettings::get('webhook_syndication')` in a new class. Search for its name. The defaults are in the array in `Idno/Core/Config.php`. `config.ini` and the environment (`IDNO_LOGLEVEL`) set it before anything else, and the code in `Idno/Config/` reads both. What an administrator saves on a settings page is stored in the database, and is overridden by `config.ini` or the environment. Everything a setting means is in the [configuration reference](../install/config.md).

## Conventions that help you read the code

* **Two styles side by side.** The inner layer keeps its historical style: indented `namespace Idno\Core { ... }` blocks, untyped methods and `Idno::site()` calls. New code, in the folders `Http/`, `Console/`, `Config/`, `Install/` and the like, uses `declare(strict_types=1);`, a file-scoped namespace, typed properties, `final` classes and constructor injection.
* **Namespaces match folders.** `Idno\Http\Page\PageRenderer` is `Idno/Http/Page/PageRenderer.php`. `IdnoPlugins\Recipe\Main` is `IdnoPlugins/Recipe/Main.php`. `Themes\` and `ConsolePlugins\` work the same way.
* **Entity properties are dynamic.** An entity reads and writes any property you name, so `$post->title` has no declaration to find. Look for where it is assigned.
* **Idno was called Known** for some years, so older files, `known.php` and `X-KNOWN-` headers still use that name. New code says Idno.
* **Plugins' classes are services.** A class in a plugin's `Http/`, `Service/` or `Console/` folder is built by the container. `Main`, entities and content types are built by plugin code.

## Where next

* [Set up a development site](setup.md)
* [Your first plugin](plugins/first-plugin.md)
* [How a plugin is laid out](plugins/index.md)
* [Events](plugins/events.md)
* [Templates](templating/index.md)
* [Running the tests](testing.md)
