# Services

The classes in three of your plugin's folders are services of Idno's container:

* `Http/`: controllers, the classes that serve your pages. See [Pages](pages.md).
* `Console/`: commands. See [Console commands](console.md).
* `Service/`: everything else your controllers, commands and listeners use.

Idno builds a service when something asks for it and gives its constructor what it asks for, by type. You do not register a service and you do not write a configuration file. A class that is in none of these folders is not a service: `Main`, `ContentType`, entities and the classes in `Pages/` are made by your own code. Keep anything that is not a service, and anything that needs Idno to be running when its class is loaded, in other folders.

## Asking for what you need

A service lists what it needs in its constructor:

    final class PageTitles
    {
        public function __construct(private readonly HttpClientInterface $remoteClient)
        {
        }
    }

A controller does the same, and so does a command. Make your classes `final` and the properties `private readonly`, and take everything you use as a constructor argument. Do not call `Idno::site()` or `Idno::container()` from a class the container builds (the ones in `Http/`, `Service/` and `Console/`): the constructor is where a class says what it depends on. `Main`, entities, content types, legacy pages and any plain class of yours that the container does not build have no constructor to inject into, so they reach Idno through `Idno::site()` or `Idno::container()->get(...)`. See [the plugin class](class.md).

## What Idno gives you

A class can ask for these by their type:

| Type | What it is |
|---|---|
| `Idno\Http\Page\PageRenderer` | Draws a page and gives the error pages and redirects. See [Pages](pages.md#drawing-the-page) |
| `Idno\Http\Page\SessionMessages` | `add()`, `addError()` and `addAtStart()` put a message, as HTML you have already escaped, on the next page the member sees |
| `Idno\Http\Page\SiteAddresses` | `configuredUrl()` and `displayUrl()` are the site's address, and `back($page)` is where to send a member back to |
| `Idno\Config\SiteSettings` | `get()`, `set()`, `save()` and `isOverridden()` for the settings an administrator saved. `set()` throws a `LogicException` for a setting that `config.ini` or the environment sets, so a settings page checks `isOverridden()` first, as the Webhooks page does |
| `Idno\Templating\TemplateTranslation` | `translate($text, $substitutions)` |
| `Idno\Http\Controller\Session\SignIn` | `loginAddress($forward)`, the sign-in page's address |
| `Idno\Templating\TemplateHelpers` | `currentUrlFor($requestUri)` and the other helpers templates use |
| `Symfony\Bundle\SecurityBundle\Security` | The signed-in member, as Symfony's security sees it. The IndiePub plugin's `Members` uses it |
| `Psr\Log\LoggerInterface` | The site's logger. See [Logging](#logging) |
| `Symfony\Contracts\HttpClient\HttpClientInterface` | The site's HTTP client, and with the argument named `$remoteClient`, the remote client. See [HTTP clients](#http-clients) |

The older services of Idno are services too, by their class: `Idno\Core\Config`, `Session`, `Language`, `Template`, `EventDispatcher`, `EventQueue`, `Syndication`, `Actions`, `Plugins`, `PageHandler` (the router) and `Themes`, `Idno\Core\DataConcierge` (the database), `Idno\Core\Logging`, `Idno\Caching\PersistentCache` and `Idno\Files\FileSystem`. The IndiePub plugin's `Micropub` service takes `Session`, `Config`, `Syndication` and `EventDispatcher` that way. They are the same objects `Idno::site()` hands out. Prefer the newer services above when there is one for the job.

Symfony's own services, such as `Symfony\Component\Routing\Generator\UrlGeneratorInterface`, can be asked for by type too.

## Needing Idno's older application later

A service built before Idno's older application is running, such as a command that runs while the database is being upgraded, cannot take a service that needs the older application in its constructor. Ask for a closure instead, and call it when you use the service:

    use Symfony\Component\DependencyInjection\Attribute\AutowireServiceClosure;

    public function __construct(
        private readonly Permalinks $permalinks,
        #[AutowireServiceClosure(LoggerInterface::class)]
        \Closure $logger,
    )

    ($this->logger)()->error('...');

The StaticPages plugin's webmention receiver does this. [Console commands](console.md) says when a command needs it.

## The signed-in member

A page gated with `#[IsGranted('ROLE_USER')]` is never reached by a visitor, and an action that needs to know which member is asking asks Symfony's `Security` service. Its `getUser()` is the member as a `SessionUser`, or null for a visitor. `SessionUser` is not the `User` entity: its `getUserIdentifier()` is the member's record id (the `getID()` of the `User`, not the public id other sites know them by), its roles are `ROLE_USER` for every member and `ROLE_ADMIN` for an administrator whose session made the request. To get the entity, look the id up with `User::getByID()` and check the result is a `User`. To ask whether a stored value (a post's `owner`, say) is that member, use `$member->refersTo($value)`.

The IndiePub plugin's account and approval pages share one small service that does this, `IdnoPlugins\IndiePub\Service\Members`:

    final class Members
    {
        public function __construct(private readonly Security $security)
        {
        }

        public function current(): ?User
        {
            $id = (string) $this->security->getUser()?->getUserIdentifier();
            if ($id === '') {
                return null;
            }
            $member = User::getByID($id);

            return $member instanceof User ? $member : null;
        }
    }

The controllers take `Members` in their constructor and call `$this->members->current()`. Copy it into your plugin if you need the same.

The older way is `Idno\Core\Session::currentUser()`, which gives the `User` directly. On a browser request it gives the signed-in member's `User`, and `false` (not `null`) when nobody is signed in, so test it with `instanceof User` or `!empty()`. On a request that carries an API signature or token it gives the member that credential authenticated, and `false` otherwise, whatever session cookie the request has. Prefer `Security`.

## Session state

Keep what a page needs to remember between requests in the session with `Idno\Core\Session`, not `$_SESSION`:

    $session->set('name', $value);
    $session->get('name');      // false when the value is empty (0, '' and [] too) or was never stored
    $session->remove('name');

Do not call `session_*` functions or change PHP's session settings. If a page has finished with the session and wants to release it before a long job, call `Idno::site()->session()->finishEarly()`, which is the one place a page reaches for `Idno::site()`.

## Logging

Type-hint `Psr\Log\LoggerInterface` in the constructor. You get the site's logger, which follows the configured log level and line format. Do not use `error_log()`, and do not ask for a `monolog.logger.*` service: both skip the log level.

Do not put what a request carries in a log line unless you clean it first. `Idno\Http\Page\LogText::clean($value, $length)` replaces control characters and bounds the length:

    $this->logger->debug('Attempting to pull title from ' . LogText::clean($url));

Never log a secret, a token, a signature or a password.

## HTTP clients

Ask for `Symfony\Contracts\HttpClient\HttpClientInterface` to get the site's client, which is for addresses the site chose. Name the argument `$remoteClient` to get the remote client, which refuses to connect to a private network. Use the remote client for every address a remote party or a member supplied:

    public function __construct(
        private readonly HttpClientInterface $remoteClient,
    )

The Like plugin's `PageTitles` fetches the page a member typed that way. [Making outbound HTTP requests](http.md) has the rest, including the limits and how to test your code without a network.

A class that lives for a long time, such as a queue worker's, should not keep the injected `$remoteClient`, which keeps a cache of the addresses it looked up. Make it a plain class the container does not build, and ask the container for a client each time you need one, as the StandardSiteSync plugin's `ATProtoClient` does: `\Idno\Core\Idno::container()->get('idno.http_client.remote')`. That is the one lookup a plugin's own code should make.

## Twig functions

A service in `Service/` that extends Twig's `AbstractExtension` is added to Twig for you. The Styles plugin's extension provides `stylesheet_version()` to its template:

    final class StylesheetTwigExtension extends AbstractExtension
    {
        public function __construct(private readonly Stylesheet $stylesheet)
        {
        }

        public function getFunctions(): array
        {
            return [new TwigFunction('stylesheet_version', $this->version(...))];
        }
    }

Twig has one set of functions for the whole site, so your plugin's functions are there whether or not the plugin is enabled. A function should do nothing and reveal nothing by itself: work out its answer only when a template calls it, and call it only from your plugin's own templates. The extension itself is built whenever Twig starts, enabled or not, so keep its constructor light. Give your functions and filters names of your own (a prefix of your plugin's name works well): one that shares a name with a function or filter of the site's can replace it for every page.

## What a plugin's services cannot do

A plugin's routes, listeners and commands are switched on and off with the plugin. Nothing else is, so a plugin cannot register anything the site would use on its own. Idno leaves a plugin out, and the plugins page says why, when one of its services:

- decorates another service (`#[AsDecorator]`), such as the mailer or the HTTP client;
- is tagged for anything but a controller, a listener, a command, a webmention receiver or a Twig extension: an argument value resolver, a security voter, a Messenger handler, a cache warmer, a Monolog processor or channel, a route loader, or a tag of your own;
- is aliased (`#[AsAlias]`) to an id that is not your plugin's own, which would put your service where one of the site's or another plugin's is: alias your own interfaces and classes (names that start `IdnoPlugins\YourPlugin\`), not a site service or a name like `my.service`;
- is a webmention receiver for a page that is not your plugin's own: a receiver may take the webmentions of the pages your plugin adds (`IdnoPlugins\YourPlugin\...`), never those of a page of the site's.

To change how the site behaves, listen to its events, which your plugin only hears while it is enabled.

## When a plugin does not load

Idno loads every class in `Http/`, `Console/` and `Service/` when it builds the container, whether or not the plugin is enabled. If a class does not load (a syntax error, a parent class that does not exist, a misspelled attribute argument), or a service cannot be wired or asks for a service the site does not have, Idno leaves your plugin out, with any plugin that needs it, and the rest of the site keeps working. The plugins page shows why.

Some mistakes stop PHP outright while a class loads. A method whose declaration no longer matches the class or interface it comes from is the usual one. The request that meets it fails, and from the next one your plugin is left out until its `Http/`, `Service/` or `Console/` classes, its `Main.php` or its `plugin.ini` change, or you delete the site's `var/cache/` folder. A request that runs out of memory or time in Idno's own code while your plugin is checked does not count against it.

Idno notices a change to those folders, `Main.php` and `plugin.ini` by itself. If an update changes only your other classes, delete `var/cache/` afterwards.
