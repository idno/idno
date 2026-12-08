# The plugin class

## Name, namespace and inheritance

The main plugin class must be called `Main`, sit in the `IdnoPlugins\PluginName` namespace, where `PluginName` is the name of your plugin, and extend `\Idno\Common\Plugin`.

A plugin called Banana has this `IdnoPlugins/Banana/Main.php`:

     namespace IdnoPlugins\Banana {
        class Main extends \Idno\Common\Plugin {
        }
     }

That is all a working plugin needs. A plugin that only adds or replaces templates can stop here.

Idno creates `Main` when the plugin is enabled, and keeps it for the request. The container does not build it, so its constructor takes no arguments, and `Main` reaches Idno through `\Idno\Core\Idno::site()`, which is allowed here and in the other classes the container does not build (your entities and content types). The examples on this page do so. A few services are also public, and `Main` can ask the container for them: `Idno\Config\SiteSettings`, `Idno\Http\Page\PageRenderer`, `Idno\Templating\TemplateHelpers` and the two HTTP clients.

    \Idno\Core\Idno::container()->get(\Idno\Config\SiteSettings::class)

Other services, such as `SessionMessages`, `TemplateTranslation` and the logger, are private: a class the container builds takes them in its constructor.

Your controllers, services and commands are built by the container and take what they need in their constructors. See [Services](services.md).

## What the constructor does

The constructor calls these methods in order. Override the ones you need.

* `registerLibraries()` includes the plugin's own `vendor/autoload.php`, if it has one.
* `init()` registers your `ContentType` and adds the plugin's folder to the places Idno looks for templates. If you override it, call `parent::init()`.
* `registerEventHooks()` registers your event listeners.
* `registerPages()` registers your addresses and your template extensions.
* `registerTranslations()` registers your translations.

## registerPages()

This is where a plugin tells the site about its pages and extends templates. Pages are controllers in your `Http/` folder, and Idno finds their routes by itself. What `registerPages()` adds is the rest: a content type's post page and its forms, a reservation for a controller where the older router would also match the address, and template extensions. This is the whole `registerPages()` of the Like plugin, a content type with a form, a delete and a controller of its own:

    function registerPages()
    {
        $routes = \Idno\Core\Idno::site()->routes();
        $routes->addContentEditRoute('/like/edit/?', ContentType::class);
        $routes->reserveForController('/like/callback/?');
        $routes->addContentEditRoute('/like/edit/:id/?', ContentType::class);
        $routes->addContentDeleteRoute('/like/delete/:id/?', ContentType::class);
        $routes->addRoute('/bookmark/:id/.*', '\Idno\Pages\Entity\View');
    }

Each line does one job:

* `addContentEditRoute()` and `addContentDeleteRoute()` serve the content type's form and delete with the site's own pages. The pattern is the address, and `ContentType::class` is your content type. The form draws your entity's `entity/<YourEntityClass>/edit` template. See [A content type's form and delete](pages.md#a-content-types-form-and-delete).
* `addRoute('/bookmark/:id/.*', '\Idno\Pages\Entity\View')` is the post's own page. A content type gets the page that shows one of its posts from this line: the pattern is the address your entity's `getURL()` makes (the Like entity makes `bookmark/<id>/<title>`), and `Idno\Pages\Entity\View` is the site's permalink page, which draws the post, answers its `.md` form, takes webmentions and deletes it. Without the line your posts have no page. `:id` is the post's id. `Entity\View` is a deprecated shell that Idno keeps for this registration and removes in 3.0; until then this is the way to register a permalink, and it is the one use of `addRoute()` that is not deprecated.
* `reserveForController('/like/callback/?')` is for a controller of yours, and is needed only where the older router has a page for the address too. See [Reserving an address](pages.md#reserving-an-address).

A settings or account page of yours needs a link in the menu, which a template extension adds. The Webhooks plugin puts its page in the administration menu:

    \Idno\Core\Idno::site()->template()->extendTemplate('admin/menu/items', 'webhooks/admin/menu');

`webhooks/admin/menu` is the template `IdnoPlugins/Webhooks/templates/default/webhooks/admin/menu.html.twig`, which holds the link:

    <a href="{{ site_url() }}admin/webhooks/"
       class="idno-admin-nav-item{% if path_matches('/admin/webhooks/') %} active{% endif %}">
        {{ idno_include('shell/icon', {icon: 'webhook'}) }}
        <span>{{ t('Webhooks') }}</span>
    </a>

`admin/menu/items` is the administration menu. A page for each member goes in `account/menu/items`, as the IndiePub plugin does with `extendTemplate('account/menu/items', 'account/menu/items/indiepub')`. Other [template extensions](../templating/extending.md) work the same way. The Styles plugin adds a link to its style sheet to the page head, and only when it has style sheet text to link to:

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

For example, the IndiePub plugin tells clients where its endpoints are with `Link` headers. It does not send them while it registers. It adds a listener that sends them as each page begins. A listener may call `header()`, because it runs while a page is being answered; a controller may not, and sets headers on its `Response`.

    function registerEventHooks()
    {
        \Idno\Core\Idno::site()->events()->addListener(
            'page/ready', function (\Idno\Core\Event $event) {
                if (headers_sent()) {
                    // Output has begun (a page built on the command line, as a test does): a header can no longer be added
                    return;
                }
                $url   = \Idno\Core\Idno::site()->config()->getURL();
                $sent  = array_map('strtolower', headers_list());
                $links = [
                    '<' . $url . 'indieauth/auth>; rel="authorization_endpoint"',
                    '<' . $url . 'indieauth/token>; rel="token_endpoint"',
                    '<' . $url . 'micropub/endpoint>; rel="micropub"',
                ];
                foreach ($links as $link) {
                    // A page that is built twice (a PATCH is) says page/ready twice: each line goes out once
                    if (!in_array(strtolower('Link: ' . $link), $sent, true)) {
                        header('Link: ' . $link, false);
                    }
                }
            }
        );
    }
