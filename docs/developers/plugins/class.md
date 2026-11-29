# The plugin class

## Name, namespace and inheritance

The main plugin class must have the name Main, and sit inside the IdnoPlugins\PluginName namespace, where PluginName is
the name of your plugin.

It must also inherit the \Idno\Common\Plugin class.

For example, a declaration of the main plugin class for a plugin called Banana might look like:

     namespace IdnoPlugins\Banana {
        class Main extends \Idno\Common\Plugin {
        }
     }

At its very simplest, this is all the code you need for a working plugin. For example, if you just want to replace or
add some templates, this is fine.

## Useful methods

Idno provides a handful of useful methods that you can register in your main plugin class.

### registerPages()

If this exists, this function will be called when the plugin is loaded. It's suggested that you define your
page URLs here.

If you're extending any templates, it's a good idea to include those declarations here too.

For example, a plugin with pages of its own registers them like this:

    function registerPages() {
        \Idno\Core\Idno::site()->routes()->addRoute('/recipe/print/:id/?', '\IdnoPlugins\Recipe\Pages\PrintView');
    }

A content type can use the site's own form and delete instead of writing those pages, as the Status plugin does:

    function registerPages() {
        $routes = \Idno\Core\Idno::site()->routes();
        $routes->addContentRoute('/status/edit/?', \Idno\Legacy\Placeholder\ContentEdit::class, ContentType::class);
        $routes->addContentRoute('/status/edit/:id/?', \Idno\Legacy\Placeholder\ContentEdit::class, ContentType::class);
        $routes->addContentRoute('/status/delete/:id/?', \Idno\Legacy\Placeholder\ContentDelete::class, ContentType::class);
    }

See [pages](pages.md) for more on routes.

This is also where plugins should [extend templates](../templating/extending.md). For example, this is how the
`Checkin` plugin adds some mapping JavaScript to the HTML page header:

    \Idno\Core\Idno::site()->template()->extendTemplate('shell/head', 'checkin/head');

### registerEventHooks()

If this exists, this function will be called when the plugin is loaded. It's suggested that you define your
event hooks here.

For example, to run some code whenever an entity is saved:

    function registerEventHooks() {
        \Idno\Core\Idno::site()->events()->addListener('saved', function (\Idno\Core\Event $event) {
            $eventdata = $event->data();
            $object    = $eventdata['object'];
            // Do something with $object
        });
    }

### registerTranslations()

If this exists, this function will be called when the plugin is loaded. Use it to register the plugin's
translations. See [Translating Idno](../languages/index.md).

### init() and registerLibraries()

`registerLibraries()` is the place to register any autoloaders. `init()` is for any other set-up your plugin needs; if
you override it, call `parent::init()` so that your content type is registered and your templates are found.
