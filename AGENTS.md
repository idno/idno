# Idno (Known)

Idno is an IndieWeb-first social publishing platform written in PHP. Users publish
notes, articles, photos, events, bookmarks, check-ins, and media on their own
domain and syndicate to social networks. It federates with the Fediverse via
ActivityPub.

## A note about the name

This system was originally called Idno. For a startup in 2014-2026, it was called Known. You
may find references to both in the codebase, but any new code should refer to the
system as Idno.


## How to use this file

This file holds what every change needs. The detail lives in `docs/agents/`, one file per area.
Before you change code in an area, read its file (the table below says which). When behaviour
changes, update that area file in the same change; update this file only if a rule that applies to
every change moved. `docs/` is never served over HTTP and is not part of the published
documentation site.

| Area file | What it covers | Read before you touch |
|---|---|---|
| `docs/agents/testing.md` | Test tiers, the rig (SQLite and MySQL), private sites, rule tests over HTTP, the page matrices, goldens, CI, memory guard | `Tests/`, `phpunit*.xml`, `Tests/rig/`, `.github/workflows/` |
| `docs/agents/directory-layout.md` | The full directory tree with what each directory holds | any new directory or file placement |
| `docs/agents/entry-points-and-request-lifecycle.md` | `index.php`, `bin/console`, `Idno/start.php`, the request lifecycle and the two request paths | `index.php`, `bin/console`, `Idno/Kernel.php`, `Idno/Http/FrontController.php` |
| `docs/agents/installation.md` | Web installer, setup step, install commands | `Idno/Install/`, `Idno/Console/Install*.php`, `AdminCreateCommand.php`, `SetupLinkCommand.php` |
| `docs/agents/routes-and-site-pages.md` | Adding a route, routed pages, the fallback, the Legacy pages plugin, the route convention, the page lifecycle, errors, drawing, headers | `Idno/Http/Controller/`, `Idno/Http/Page/`, `Idno/Legacy/Legacy*Page*`, `Idno/Pages/`, `IdnoPlugins/LegacyPages/`, `config/routes*` |
| `docs/agents/pages/permalink-and-annotations.md` | Post permalink, shortlink, annotation pages | `PermalinkController`, `AnnotationController`, `Idno/Http/Controller/Permalink/`, `Idno/Pages/Entity/` |
| `docs/agents/pages/content-editing.md` | A content type's form and delete (`addContentEditRoute()` and `addContentDeleteRoute()`, the generic content pages) | `ContentController`, `Idno/Http/Controller/Content/`, `Idno/Legacy/LegacyContentEditing.php`, `Idno/Legacy/Placeholder/Content*`, `IdnoPlugins/*/Main.php` |
| `docs/agents/pages/profile.md` | Member profile page | `ProfileController`, `Idno/Http/Controller/Profile/`, `Idno/Pages/User/` |
| `docs/agents/pages/files.md` | The page of a stored file | `FileController`, `Idno/Http/Controller/File/` |
| `docs/agents/pages/session-and-registration.md` | Login, logout, current user, registration, password reset | `SessionController`, `RegistrationController`, `PasswordResetController`, `Idno/Http/Controller/Session/`, `.../Account/Registration*`, `.../Account/PasswordReset*` |
| `docs/agents/pages/account-pages.md` | Drafts, account settings, tools, following, follow bookmarklet | `AccountController`, `FollowController`, `MemberPagesController`, `Idno/Http/Controller/Account/`, `.../Member/` |
| `docs/agents/pages/admin-pages.md` | Admin information, site settings, plugins, themes, email, users, user search, home page types | `AdminController`, `ExtensionsController`, `MailSettingsController`, `UsersController`, `Idno/Http/Controller/Admin/` |
| `docs/agents/pages/home-feeds-discovery.md` | Home page stream, feeds, search, tags, small public endpoints, `homepage/replace`, the removed feed reader | `HomepageController`, `Idno/Http/Controller/Home/`, `.../Discovery/`, `SiteFilesController` |
| `docs/agents/pages/webmention-and-websub.md` | Webmention targets and endpoint, WebSub callback | `Idno/Http/Webmention/`, `WebmentionController`, `WebSubController`, `Idno/Core/Webmention.php`, `WebSub.php` |
| `docs/agents/console.md` | Console commands and legacy console plugins | `Idno/Console/` (`ConvertFieldCommand.php`: a plugin author's reference conversion), `ConsolePlugins/`, `bin/console` |
| `docs/agents/kernel-and-services.md` | Kernel, container, legacy shims, storage services wiring, HTTP clients, `Webservice`, logging, entity and plugin patterns | `Idno/Kernel*`, `config/`, `Idno/Legacy/`, `Idno/Http/Client/`, `Idno/Core/Webservice.php` |
| `docs/agents/storage.md` | Database support, schema migrations, record stores, indexed fields, settings store, file store | `Idno/Storage/` (`Files/` included), `Idno/Identity/`, `Idno/Entities/`, `Idno/Common/Entity.php` |
| `docs/agents/upgrade.md` | Schema gate, the upgrade, copying 1.x, legacy tables, MongoDB import | `Idno/Upgrade/` (`References/` included), `UpgradeCommand.php`, `ImportMongoCommand.php` |
| `docs/agents/queue.md` | The queue of events, the worker, webmention sending | `Idno/Queue/`, `QueueWorkCommand.php`, `Idno/Legacy/MessengerEventQueue.php` |
| `docs/agents/mail.md` | Mail transport, `Email`, mail templates, mail tests | `Idno/Mail/`, `Idno/Core/Email.php`, `templates/email*` |
| `docs/agents/templates.md` | Template cascade, Twig, the built-in look, Markdown output, translation | `Idno/Templating/`, `templates/`, `IdnoPlugins/*/templates/`, `Idno/Markdown/`, `Idno/Translation/`, `Themes/` |
| `docs/agents/cache.md` | The one cache pool, HSTS state | `Idno/Cache/`, `Idno/Caching/` |
| `docs/agents/portability.md` | Import and export, the archive, feeds, importers | `Idno/Portability/` |
| `docs/agents/plugins.md` | Content and feature plugins, ActivityPub, IndieWeb standards, WebSub names | `IdnoPlugins/`, `Idno/Core/Webmention.php`, `Idno/Core/WebSub.php` |
| `docs/agents/configuration.md` | Boot config, site settings, environment variables, key settings | `Idno/Config/`, `Idno/Core/Config.php`, `configuration/` |
| `docs/agents/security.md` | Every security rule and the known limits, the Security architecture (firewall, sessions, stateless requests) | any code that handles input, sessions, tokens, access, files, outbound requests or output |

## Build & Test

```bash
composer install        # install dependencies
composer test:up        # start the rig on SQLite (needs only PHP): a database and php -S on http://127.0.0.1:8089/
composer test:up:mysql  # the same on MySQL 8.4 in Docker (IDNO_RIG_MYSQL_IMAGE=mariadb:10.6 for MariaDB)
composer test           # the full suite (core, plugins, unit tier); needs the rig
composer test:down      # stop the rig and delete its database
composer test:unit      # the dependency-free unit tier (Tests/Unit/): no rig, no database server, no configuration
composer test -- Tests/Kernel      # one directory or file (one path per command)
composer test:mongo-import         # the MongoDB import test, in Docker
composer test:mail                 # the mail delivery test against Mailpit, in Docker
composer test:s3                   # the file store against an S3-compatible service, in Docker
vendor/bin/phpcs -n                # coding standard
php -l path/to/File.php            # syntax check
composer console -- list           # bin/console against the rig (idno:upgrade, idno:import:mongo, ...)
```

- Run tests with `composer test`, never bare `vendor/bin/phpunit` locally: the script sets the rig's
  address and leaves PHP deprecations out (the rig's `pedantic_mode` turns them into exceptions).
- The rig has two modes with the same web server and plugins. SQLite is the default. Use MySQL or MariaDB
  for anything that touches the SQL dialect, search, or schema migrations on MySQL; CI runs all three.
  Starting one mode stops the other.
- A unit test (`Tests/Unit/`) uses nothing but PHP and the autoloader: no `Idno::site()`, no kernel,
  no database server, no network, no web server.
- Tests never assume a site URL, plugin list or stored content beyond what the rig's and CI's
  configurations give; take the URL from `$this->site()->baseUrl()`.
- The whole suite takes about half an hour on SQLite. Run the narrow test while you work and the
  whole suite (on the database your change touches) before you finish.
- Everything else about tests (tiers, private sites, goldens, the page matrices, CI): `docs/agents/testing.md`.

## Architecture

Idno is a legacy PHP application running inside a Symfony 8 kernel (`Idno\Kernel`). The legacy
application (its services, router, page classes and templates) still does most of the work; it is
being moved onto Symfony step by step, keeping the site working. The full tree is in
`docs/agents/directory-layout.md`. The shape:

```
index.php, bin/console          HTTP front controller; command line (idno.php and known.php are aliases)
Idno/Kernel.php, Kernel/        The Symfony kernel and its compiler passes, cache directory, code fingerprint
Idno/Config/                    Boot configuration and site settings
Idno/Http/                      Front controller, page attributes and lifecycle, controllers of site pages, HTTP clients
Idno/Legacy/                    Shims between the kernel and the legacy application (adapters, placeholders)
Idno/Core/, Common/             Legacy singletons, services and base classes (Idno, Config, Session, Entity, Plugin, ...)
Idno/Pages/                     The placeholders of the permalink and the profile (and the login helpers); no page handler is left
Idno/Entities/                  Core entity types (User, File, AccessGroup, ...)
Idno/Storage/                   Record stores, entity repository, schema migrations, file store (`Files/`)
Idno/Identity/                  Record ids and published ids: what an address names (`RecordResolver`), the site's addresses
Idno/Queue/, Mail/, Cache/      Event queue on Messenger, mail on Symfony Mailer, the cache pool
Idno/Templating/                Template cascade and the Twig and PHP engines
Idno/Security/, Install/        Who is making the request, passwords, sessions; the installation
Idno/Upgrade/                   The schema gate, the upgrade and the 1.x copy, the MongoDB import
Idno/Portability/, Markdown/, Translation/   Import and export; Markdown output; translation
Idno/Console/                   Console application and commands
config/, var/, data/            Kernel configuration; compiled container and sessions; SQLite database
templates/, css/, js/, frontend/   Templates (Twig and .tpl.php), shipped assets, their Vite sources
IdnoPlugins/, ConsolePlugins/, Themes/   Bundled and third-party plugins (a plugin's `Http/`, `Service/`, `Console/`), console plugins, themes
Tests/                          Unit, kernel, storage, console, upgrade, import, characterisation, acceptance tests, the rig
docs/agents/                    The area reference files this file points to
```

Two kinds of page take two paths through the kernel (`docs/agents/entry-points-and-request-lifecycle.md`):

- A **site page** (a controller marked `#[SitePage]`): the controller holds the page's logic, draws
  through `PageRenderer` and returns a `Response`. A listener runs the page's lifecycle around it
  (events, template type, walled garden, form token, headers) and its exceptions are drawn as the site's
  own error pages. This is how every new page is written (`docs/agents/routes-and-site-pages.md`).
- A **routed page** (a `#[RoutedByLegacyTable]` action, for addresses decided at run time such as a
  post's permalink): the route table chooses a placeholder class, which names the action, and the
  controller serves the request as a site page.

An address no route takes reaches the fallback route, the site's 404 page. Core never runs an
`Idno\Common\Page`: the bundled Legacy pages plugin (`IdnoPlugins/LegacyPages`, off on a new site, switched on once by the upgrade of a 1.x site) serves a
1.x plugin's page classes while it is on.

New HTTP endpoints are Symfony controllers, not `Idno\Common\Page` classes. A controller that changes
state for a logged-in browser asks for both a user (`#[IsGranted]`) and the form token
(`#[IsCsrfTokenValid]`). A plugin's controllers go in its `Http/` directory and are served only while the
plugin is enabled (`docs/agents/routes-and-site-pages.md`). To replace the home page from a plugin, listen to `homepage/replace`.

Console commands are classes under `Idno/Console/` with `#[AsCommand]`; run them as
`composer console -- <command>` against the rig (`docs/agents/console.md`). A plugin's commands are `#[AsCommand]` classes in its
`Console/` folder, listed and run only while the plugin is enabled (`PluginCommandPass`, `PluginCommandLoader`); the four bundled
console plugins (`ConsolePlugins/<Name>/Console/`) are always-on commands.

## Code Style

- PHP 8.4+ and Symfony 8 (`^8.0`) required; uses PSR-4 autoloading (`Idno\`, `IdnoPlugins\`, `Themes\`, `ConsolePlugins\`)
- Namespace hierarchy matches directory structure exactly
- `vendor/bin/phpcs -n` must pass (`phpcs.xml`; CI runs it)
- Entity properties are dynamic (magic `__get`/`__set` via `$this->attributes` array)
- Plugins use braced namespace blocks: `namespace IdnoPlugins\Foo { class Main extends \Idno\Common\Plugin { } }`
- Legacy core uses indented namespace blocks (historical style); edits to legacy files keep
  that file's style and stay minimal
- Text a person reads goes through translation (`t()`, `t_html()`, `t_plural()` in Twig; `Language::_()` and `plural()` in PHP): a sentence is one string, a count is a plural. A new
  string is filled in all nine languages before the change ships: `composer console -- build-lang all`, then `composer console -- idno:translations:check --complete` passes
  (`docs/agents/templates.md`, "Adding visible text").
- No code of the project is without a comment: every class, interface, trait, enum, function and method has a doc block whose summary says what it
  does (a test method's name may say it instead). A parameter or a return value that has no type in the signature gets a `@param` or `@return`;
  where the signature gives the type the tag may be left out, as long as the summary is there. Every tag that is written gives the type and then
  a description: a `@param` says what that value is and what it is for (what it names, what it changes, what its values mean); a `@return` says
  what comes back and when (what `null` or `false` means). Never write a tag that only repeats the type or the name (`@param string $value`,
  `@return bool`).

### New code conventions

New code (the kernel, `Idno\Config`, `Idno\Http`, `Idno\Console`, controllers, commands
and services), unlike the legacy code. New tests follow the first three points too, but may
reach into the legacy application (`Idno::site()`) where that is what they test.

- `declare(strict_types=1);` and a file-scoped namespace (`namespace Idno\Foo;`, no braces)
- typed properties, parameters and return types
- classes `final` by default
- dependencies by constructor injection (autowired); no `Idno::site()`, `Idno::container()`
  or other service lookups
- no superglobals (`$_GET`, `$_POST`, `$_SERVER`, ...): take input from the `Request`. Only
  the boundary that builds the kernel and the request reads them (`Kernel::fromGlobals()`,
  `FrontController::requestFromGlobals()`)
- PHP's session is touched only through `Idno\Security\NativeSession` (no `session_*` call but `session_status()`, and no `ini_set('session.…')`, anywhere else:
  `SessionOwnerTest`); to close it early call `Idno::site()->session()->finishEarly()`
- no dependency on `Idno\Legacy\` (see "Site pages, routed pages and legacy pages")
- a new top-level directory that must not be served (code, configuration, data), or a new
  script meant to be run from the command line, needs
  deny rules in the root `.htaccess`, every sample config in `warmup/webserver-configs/`,
  `docker/caddy/Caddyfile`, `Tests/rig/router.php` and `Tests/build/router.php` (and a
  `Require all denied` `.htaccess` in the directory, as `var/`, `config/`, `bin/`, `frontend/` and
  `Tests/` have), plus a SAPI guard at the top of each command-line script: under any SAPI
  but `cli`/`phpdbg`, `http_response_code(404)` and `exit` before loading anything (see
  `bin/console`, whose guard, and that of `idno.php` and `known.php`, also lets the CGI binary through from a shell: none of the variables a web server sets). Scripts for PHP's built-in web server (routers) allow `cli-server` only.
  `Tests/Kernel/SapiGuardTest` and `Tests/Characterisation/DeniedPathsTest` pin these. A rule
  for a directory matches it in any letter case (`[F,NC]` on Apache, `~*` on nginx, `(?i)` on Caddy,
  `#...#i` in the routers): on a file system that ignores case `uploads/` is `Uploads/`.
- New code logs by type-hinting `Psr\Log\LoggerInterface` in its constructor. Autowiring gives
  the site's logger (`Idno\Core\Logging`), which honours the configured log level and the line
  format. Never inject or fetch `monolog.logger.idno` (or any `monolog.logger.*` service)
  directly, and never call `error_log()`: both bypass the log level.
- The one exception: code in `Idno\Upgrade\` (and the web installer, `Idno\Install\WebInstaller`, wired the same way) runs while the legacy application is NOT booted, so
  the site's logger does not exist there. It must not take `Psr\Log\LoggerInterface` by autowiring
  (that is the legacy logger); it logs its failures, and nothing else, on the Monolog channel
  `upgrade` (declared in `config/packages/monolog.php`, written by the `symfony` handler at warning
  and above), wired by name in `config/services.php`
  (`->arg('$logger', service('monolog.logger.upgrade'))`). Its argument is named `$logger`, not
  after the channel.
- The same code has no legacy `Language` service either: the installer's pages translate through `Idno\Translation\StandaloneTranslator` (the core catalogue read from the file alone,
  the language chosen from the boot configuration or the browser) and what its value classes say to a visitor is an `Idno\Translation\Message` (`docs/agents/installation.md`).
- `Psr\Log\LoggerInterface $idno` / `$idnoLogger` (and any other channel-named argument, such as
  `$request` or `$consoleLogger`) hand out the raw Monolog channel and bypass the log level and
  line format: do not use channel-named logger arguments.
- Temporary restriction: that logger is backed by the legacy application, so it exists only once
  legacy has booted. A service that takes `Psr\Log\LoggerInterface` cannot be constructed in a
  `bootLegacy: false` kernel, nor by anything Symfony instantiates during kernel boot (such as a
  `kernel.request` listener built at boot); `LegacyServiceFactory::logging()` throws a
  `\LogicException` saying so. In a unit test, pass a `Psr\Log\NullLogger` (or a test double) to the
  class's constructor directly. The restriction is that the site's level filter is the legacy `Idno\Core\Logging`'s.
- Never put request data or other untrusted input into a log message without replacing control
  characters and bounding its length (`Idno\Http\Page\LogText::clean()`).
- `\Idno\Core\Idno::site()->logging()` is the legacy accessor for the same object; do not use
  it in new code.
- Always pass `$overrideAccess = true` to `save()` on system-level entities (queue events, followers)
  to bypass `canEdit()` checks when no user session exists


## Security essentials

These apply to every change. Each points to the file that holds the full rule and its reasons; read
`docs/agents/security.md` before touching anything that handles input, sessions, tokens, access, files,
outbound requests or output.

- Check permission before any side effect: a valid form token or a signed request proves only who is asking, so a handler that changes an entity asks `canEdit()` itself, and a refusal ends the handler (`docs/agents/security.md`, "Security").
- State-changing requests need the session's form token (`#[IsCsrfTokenValid]` on a plain controller; the lifecycle checks it for a site page), unless a site page declares `formTokenReplacedBy` and is listed in `Tests/Kernel/fixtures/form-token-exemptions.php` (`docs/agents/routes-and-site-pages.md`).
- Never decide what a request is for by matching `REQUEST_URI`, and never call `Session::setIsAPIRequest(true)` or `authenticateStatelessly()` for a request that has not presented a credential (`docs/agents/security.md`).
- Account pages (under `/account/`) are closed to signed API requests; credentials live there (`docs/agents/security.md`).
- Every value a person or another site supplied is escaped where it is printed; an address in `href` or `src` goes through `UrlValidator::httpUrl()` (`|http_url` in Twig); `|raw` is for markup the code itself made and is listed in `Tests/Templating/fixtures/raw-allowlist.php` (`docs/agents/security.md`, `docs/agents/templates.md`).
- A request value reaches a lookup as text or finds nothing: finders that take request values answer "not found" for anything but a non-empty string (`docs/agents/security.md`).
- Redirects built from user input go through `RedirectTarget::sanitize()` (`docs/agents/security.md`).
- Every URL a remote party supplied is fetched through the remote client (`Webservice::safeSend()`, or the injected `$remoteClient`), never the plain site client (`docs/agents/kernel-and-services.md`, `docs/agents/security.md`).
- Never log request data without replacing control characters and bounding its length, and never log a secret, token, signature or password; show settings only through `SettingsRedactor` (`docs/agents/security.md`).
- Unpublished entities are visible only to their owner and administrators; a private site announces nothing and names no member to other servers (`docs/agents/security.md`).
- Passwords go through `Idno\Security\Passwords`; secrets are never template variables of a page (JSON and JSONP print every variable) (`docs/agents/security.md`).
- Exception messages shown to visitors follow `ExceptionMessage::forVisitor()`: throw `TechnicalException` for messages written for the maintainer (`docs/agents/security.md`).
- Don't add another way to create a site's first administrator, and never one a request alone can reach (`docs/agents/installation.md`, `docs/agents/security.md`).
- Records refer to each other by record id (`_id`); a value that is not an id grants nothing and matches nothing. A URL becomes a record only through `RecordResolver` (`Entity::getByURL()`); the public id (`publicId()`) is read only at the edge, for federation and feeds (`Tests/Kernel/IdentityReferenceGuardTest` lists the few places that may; `docs/agents/storage.md`, `docs/agents/security.md`).
- Never commit `.env`, `config.ini` or anything in `configuration/`.

## Git Conventions

- `IdnoPlugins/*` is gitignored with an explicit `!` exception for each bundled plugin (so another plugin dropped into the folder is not tracked, and a new file in a bundled plugin is)
- `ConsolePlugins/` follows the same pattern
- `vendor/` is gitignored — use `composer install` to restore
- A new bundled plugin needs its own `!IdnoPlugins/<Name>` (or `!ConsolePlugins/<Name>`) line in `.gitignore`; files inside a bundled plugin need no `git add -f`, but `*.json` is still ignored there
- `*.json` is gitignored (except `composer.json` which was tracked before the rule)

## Indieweb compatibility

All content is published as HTML, with Microformats2 markup. Any new content types 
that are publicly accessible should  include appropriate microformats classes: 
h-entry, h-card, h-event as appropriate.

## Agents code

Idno allows code that has been generated using AI models. When new code is written, 
it should be tested using the existing test suite. Every new test names, in its name or a one-line comment, the bug or behaviour it would catch that someone using or extending
the site would notice; if you cannot name one, do not write the test. No test scans for a name or pins wording, and no test asserts that
deleted code is absent; a guard that scans code for a forbidden call or shape is fine. Add tests where functional coverage is missing; existing
tests MUST always pass. When there are architectural changes, 
the existing tests MUST be updated, and appropriate edits MUST be made to AGENTS.md.
