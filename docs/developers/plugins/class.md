# The plugin class

## Name, namespace and inheritance

The main plugin class must be called `Main`, sit in the `IdnoPlugins\PluginName` namespace, where `PluginName` is the name of your plugin, and extend `\Idno\Common\Plugin`.

A plugin called Banana has this `IdnoPlugins/Banana/Main.php`:

     namespace IdnoPlugins\Banana {
        class Main extends \Idno\Common\Plugin {
        }
     }

That is all a working plugin needs. A plugin that only adds or replaces templates can stop here.

Idno creates `Main` when the plugin is enabled, and keeps it for the request. The container does not build it, so its constructor takes no arguments. To use one of Idno's services in `Main`, ask the container for it when you need it:

    \Idno\Core\Idno::container()->get(\Idno\Config\SiteSettings::class)

Your controllers, services and commands are built by the container and take what they need in their constructors. See [Services](services.md).

## What the constructor does

The constructor calls these methods in order. Override the ones you need.

* `registerLibraries()` includes the plugin's own `vendor/autoload.php`, if it has one.
* `init()` registers your `ContentType` and adds the plugin's folder to the places Idno looks for templates. If you override it, call `parent::init()`.
* `registerEventHooks()` registers your event listeners.
* `registerPages()` registers your addresses and your template extensions.
* `registerTranslations()` registers your translations.

## registerPages()

This is where a plugin tells the site about its pages and extends templates. Pages are controllers in your `Http/` folder, and Idno finds their routes by itself. What `registerPages()` adds is a reservation: it says that a controller serves an address, so a page of the legacy router with a broader pattern does not answer it first. This is how the Like plugin reserves its title lookup:

    function registerPages()
    {
        $routes = \Idno\Core\Idno::site()->routes();
        $routes->addContentEditRoute('/like/edit/?', ContentType::class);
        $routes->reserveForController('/like/callback/?');
        $routes->addContentEditRoute('/like/edit/:id/?', ContentType::class);
        $routes->addContentDeleteRoute('/like/delete/:id/?', ContentType::class);
    }

A content type can use the site's own form and delete pages instead of writing them, with `addContentEditRoute()` and `addContentDeleteRoute()`, as above. See [Pages](pages.md) for reservations, routes and the content type pages.

This is also the place to [extend templates](../templating/extending.md). The Styles plugin adds a link to its custom style sheet to the page head, and only when it has style sheet text to link to:

    if (!empty(\Idno\Core\Idno::site()->config()->styles['css'])) {
        \Idno\Core\Idno::site()->template()->extendTemplate('shell/head/final', 'styles/shell/head');
    }

## registerEventHooks()

Add your event listeners here. For example, to run code whenever a post is saved:

    function registerEventHooks()
    {
        \Idno\Core\Idno::site()->events()->addListener('saved', function (\Idno\Core\Event $event) {
            $eventdata = $event->data();
            $object    = $eventdata['object'];
            // Do something with $object
        });
    }

A listener can also be a method of a service marked `#[AsEventListener]`. See [Events](events.md).

## registerTranslations()

Register the plugin's translations here, as every bundled plugin does:

    function registerTranslations()
    {
        \Idno\Core\Idno::site()->language()->register(
            new \Idno\Core\GetTextTranslation(
                'like', dirname(__FILE__) . '/languages/'
            )
        );
    }

See [Translating Idno](../languages/index.md).

## init() and registerLibraries()

`registerLibraries()` is the place to register any autoloaders. `init()` is for any other set-up your plugin needs.

## Other methods

* `getAdminIcon()` returns the name of the [Lucide](https://lucide.dev/icons/) icon the plugin shows in the administration menu. The default is `box`.
* `getVersion()` returns the `version` from your `plugin.ini`, and `getManifest()` returns all of it.

## Send nothing while registering

Idno builds `Main` on every request, in the command line and in the queue worker too, and at that moment no page is being answered. While `init()`, `registerPages()`, `registerEventHooks()`, `registerTranslations()` and `registerContentTypes()` run, your plugin must not:

* send a header, or print anything
* read the request (`$_SERVER`, `$_GET`, `$_POST`, `$_COOKIE`)
* read the session or the current member (`$_SESSION`, `Idno::site()->session()`)

If what you register depends on a member or on the request, register it for everyone and decide when it runs. The code of a function you pass to `addListener()` runs later, when its event fires, so it may read the request and the member. Reading the site's configuration while you register is fine.

For example, the IndiePub plugin tells clients where its endpoints are with `Link` headers. It does not send them while it registers. It adds a listener that sends them as each page begins:

    function registerEventHooks()
    {
        \Idno\Core\Idno::site()->events()->addListener(
            'page/ready', function (\Idno\Core\Event $event) {
                $url   = \Idno\Core\Idno::site()->config()->getURL();
                $links = [
                    '<' . $url . 'indieauth/auth>; rel="authorization_endpoint"',
                    '<' . $url . 'indieauth/token>; rel="token_endpoint"',
                    '<' . $url . 'micropub/endpoint>; rel="micropub"',
                ];
                foreach ($links as $link) {
                    header('Link: ' . $link, false);
                }
            }
        );
    }
