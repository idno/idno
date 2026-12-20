# Getting started writing Idno plugins

A plugin adds to Idno without changing its code: a new kind of post, a page, a setting, a way to syndicate, a command, or a different look. Because the plugin lives in its own folder, you can update Idno without losing it.

If you have never written one, start with [Your first plugin](first-plugin.md): a complete content-type plugin you can copy and switch on. This page covers what a plugin is made of and how Idno finds it. The other pages go deeper:

* [The plugin class](class.md): `Main` and what it registers.
* [Pages](pages.md): controllers, routes and templates for a page of your own, an administration settings page included.
* [Forms](forms.md) and [API calls](api.md): how a page takes input, and how a client signs a request.
* [Services](services.md): what your classes can ask Idno for.
* [Events](events.md): listening to what happens on the site.
* [Console commands](console.md): commands for `bin/console`.
* [Storing and finding data](data.md) and [Indexed fields](indexed-fields.md).
* [Permissions and escaping](security.md): the rules that keep a plugin safe.
* [Making outbound HTTP requests](http.md).
* [Testing a plugin](../testing.md#testing-a-plugin).
* [Upgrading a plugin or theme to Idno 2.0](upgrading.md): if you have a plugin written for Idno 1.x.

## The plugin's folder

A plugin sits in a folder named for the plugin, inside `IdnoPlugins/`. Its name is letters and digits, and starts with a letter. A plugin called `Recipe` is in `IdnoPlugins/Recipe/`, and its classes are in the namespace `IdnoPlugins\Recipe`. The path of a class follows its namespace: `IdnoPlugins\Recipe\Main` is `IdnoPlugins/Recipe/Main.php`.

Every plugin has two files:

* `Main.php`: the main plugin class
* `plugin.ini`: the plugin's description, which the administration page shows

A plugin may also have:

* `ContentType.php`: a class that describes a new type of content. If it is called `ContentType`, extends `\Idno\Common\ContentType` and sits in the plugin's namespace, Idno registers it for you.
* An entity class: each post of your content type is an object of this class. Name it for the content, not `Entity`.
* `Http/`: controllers, the classes that serve your pages. See [Pages](pages.md).
* `Service/`: classes your controllers and listeners use. See [Services](services.md).
* `Console/`: commands for `bin/console`. See [Console commands](console.md).
* `templates/`: templates. They override Idno's templates of the same name. See [Templating](../templating/index.md).
* `languages/`: translations. See [Translating Idno](../languages/index.md).
* `Pages/`: pages written as `\Idno\Common\Page` classes, in a plugin written for Idno 1.x. Idno serves them only while the Legacy pages plugin is enabled; see [Upgrading](upgrading.md#page-classes-are-no-longer-served).
* Any other static files or libraries you need.

Idno builds a service from each class in `Http/`, `Service/` and `Console/`, and from no other class. Entities, `ContentType`, `Main` and the classes in other folders are made by your own code.

## A small plugin to read

The Like plugin, which adds bookmarks, is a small one to read from (the [first plugin](first-plugin.md) page builds a simpler one step by step). Its files:

    IdnoPlugins/Like/
        plugin.ini                     the description
        Main.php                       registers the pages (see The plugin class)
        ContentType.php, Like.php      the content type and its entity
        Http/CallbackController.php    the title lookup page (see Pages)
        Service/PageTitles.php         what the controller uses (see Services)
        templates/default/             the form and the post's template
        languages/                     translations

Its `plugin.ini` is:

    [Plugin description]
    name = 'Bookmark'
    version = '1.0.2'
    author = 'Idno'
    author_email = 'feedback@idno.co'
    author_url = 'https://idno.co'
    description = 'Bookmark a page in Idno.'

[The plugin class](class.md) shows its `Main`, [Pages](pages.md) its controller, and [Services](services.md) the service.

## Structure of plugin.ini

The `plugin.ini` file holds a few text entries:

    [Plugin description]
    name =              "The name of the plugin"
    version =           "The plugin's version number"
    url =               "URL to the repository where this plugin can be downloaded"
    author =            "Author's name"
    author_email =      "Author's email address"
    author_url =        "http://authors-url/"
    description =       "A short description that will be displayed in the administration panel"

The administration panel shows these entries.

You can add a `[requirements]` section with the PHP extensions and other plugins your plugin depends on. A plugin may name a minimum version of another plugin after a comma:

    [requirements]
    extension[] =       "php extension"
    extension[] =       "second php extension"
    plugin[] =          "Idno plugin"
    plugin[] =          "Another Idno plugin,0.8"

The section may also name a minimum PHP version, Idno version and build:

    php =               8.4
    idno =              2.0
    build =             2017020301

`known` is an older name for `idno` and is read the same way. A build is Idno's machine version, and the requirement means a build greater than or equal to the one you give.

These requirements are for information. Idno does not check them and does not stop a plugin from being enabled when they are not met, so make your plugin's code check for what it cannot work without.

## Where Idno finds plugins

Idno looks for a plugin in three places, in this order, and the first one it finds wins:

1. the `IdnoPlugins/` folder of Idno itself
2. the `IdnoPlugins/` folder of the directory named by `external_plugin_path`
3. the folders named by `directloadplugins` in `config.ini`, one line for each plugin: `directloadplugins[MyPlugin] = '/path/to/MyPlugin'` (the path has no trailing slash, and the setting is marked alpha in [Configuration](../../install/config.md))

`external_plugin_path` and `directloadplugins` are read from `config.ini` or the environment only, never from settings saved in the database; see [Configuration](../../install/config.md). A folder in `directloadplugins` never replaces a plugin that Idno or `external_plugin_path` already has under that name. To use your own copy of a plugin Idno ships, give it a name of its own: its folder, its namespace and the name in `directloadplugins`.

## Enabling a plugin

An administrator turns a plugin on from the plugins page of the administration panel. The site's `config.ini` or environment can also force plugins on with `alwaysplugins[]`, keep them off with `antiplugins[]`, or load some before the others with `prerequisiteplugins[]` (these are read from there only, too). When a plugin is enabled, Idno builds its `Main` class before it writes anything to the page.

A plugin that is not enabled does nothing on the site: its pages answer with the site's 404 page, its listeners hear nothing, and its commands are not listed. Idno still loads the classes in its `Http/`, `Console/` and `Service/` folders when it builds the site, so it can tell you about a problem before you switch the plugin on, and a plugin's Twig functions are there whether or not it is enabled (see [Services](services.md#twig-functions)).

## A plugin that cannot be loaded

If a plugin's code does not load, or it needs another plugin that could not be loaded, Idno leaves it out and the rest of the site keeps working. The plugins page shows the reason next to the plugin: "This plugin could not be loaded". [Services](services.md#when-a-plugin-does-not-load) says what counts, and how to get the plugin back.

## What happens when a plugin is enabled

`IdnoPlugins\PluginName\Main` is created and kept for the request. Its constructor calls these methods in order (see [the plugin class](class.md)):

* `registerLibraries()` includes the plugin's own `vendor/autoload.php`, if it has one
* `init()` registers `IdnoPlugins\PluginName\ContentType` if it exists, and adds the plugin's folder to the places Idno looks for templates
* `registerEventHooks()` registers the plugin's event listeners
* `registerPages()` registers its addresses and its template extensions
* `registerTranslations()` registers its translations

Nothing in these methods may send a header or output, or read the request, the session or the current member: see [Send nothing while registering](class.md#send-nothing-while-registering).

## Templates

A plugin's `templates/` folder overrides [Idno's templates](../templating/index.md) of the same name. You could replace the whole page shell by saving a template as `IdnoPlugins/Recipe/templates/default/shell.html.twig`.

## How your content type appears on the fediverse

When the ActivityPub plugin is on, each public post of your content type is sent to the people who follow its author on Mastodon and other servers. Every post is sent as a Note, or as an Article if its `getActivityStreamsObjectType()` is `article`, with the text of its `body`, its hashtags and the images in its body. That is enough for most content types.

If your type has more to say, override `asActivityPubObject()` on your entity class. It receives the object the site would send and returns it changed:

    public function asActivityPubObject(array $object): ?array
    {
        $object['content'] = '<p><strong>' . htmlspecialchars((string) $this->title, ENT_QUOTES) . '</strong></p>' . $object['content'];
        $object['attachment'] = [[
            'type'      => 'Image',
            'mediaType' => 'image/png',
            'url'       => $this->diagramUrl(),
            'name'      => 'A diagram of the recipe',
        ]];

        return $object;
    }

* `$object` holds `id`, `type`, `url`, `attributedTo`, `published`, `to`, `cc` and `content`, and, where they apply, `name`, `updated`, `tag`, `attachment`, `inReplyTo` and `location`. Add whatever else other servers understand, such as `startTime` for an event.
* Escape anything that is not already clean HTML. A title is plain text, so `htmlspecialchars()` it before it goes into `content`.
* Return `null` for a record that is not a post (a settings page, a page of the site): nothing is sent for it, and it is not in the member's outbox.
* You cannot change who the post is by or who it is for. `id`, `attributedTo`, `to`, `cc`, `published` and `interactionPolicy` are put back after your method runs.
* The `content` is cleaned like the rest of the site's HTML before it is sent, so scripts and event-handler attributes never leave the site, and some attributes (`target`, `rel`) are removed.
* The place a post has in general (`location` in `$object`) follows the post's privacy rule, so a protected place is never sent. If your type has a place of its own (an event's), you may set `location` yourself; a type that keeps its place from visitors (see `Checkin`) should give it through `locationFor()`.
* If your method throws, the post is treated as not federated: nothing is sent for it and it stays out of the outbox, and the rest of the site carries on.


## How your content type is written to AT Protocol

When the Atmosphere plugin is on and a member has connected an account, each public post of your content type is written to their AT Protocol account. By default a post becomes a standard.site document, which suits a text post. If your type is something else, override `asAtProtoSource()` on your entity class. It receives what the site would write and returns it changed:

    public function asAtProtoSource(array $source): ?array
    {
        $source['kind'] = 'status';
        $source['text'] = (string) $this->body;
        $source['reply_to'] = [];

        return $source;
    }

* `$source` holds `kind` (`document`), `title`, `fallback_title`, `html`, `url`, `created`, `created_at`, `tags` and `langs`.
* None of these kinds has to fit. Your type can be written as a record in any lexicon, your own or a shared one, with the kind `record`: see [Your own records on AT Protocol](atproto.md).
* The kinds are `document` (the default), `status` (give `text`, and `reply_to` for the addresses it answers), `video` (give `video_url`, and optionally `provider`, and `quote_of` for a Bluesky post the video is) `media` (give `file` with `url`, `type` and `length`; an audio file also becomes a podcast episode) and `photo` (give `images`: up to four pictures in order, each with `url` (its address on this site), `type` (`image/jpeg`, `image/png`, `image/webp` or `image/gif`), `alt` (its description as plain text), and `file` (the id of the stored file) with `renditions` (the ids of smaller stored files of the same picture, largest first) so Bluesky can be given a picture within its 2 MB limit; a photo with no valid picture is written as a document instead; `image/jpg` and `image/pjpeg` count as `image/jpeg`). Only files that your post holds (`getAttachedFileIDs()`) are ever read.
* Return `null` for something that is not a post to share (a settings page, a like): nothing is written, and a record written for it earlier is removed the next time it is saved.
* You cannot change the address the record points to or when the post was made. A value that is not the type its kind needs is left out. Only `null` means "do not write this". If your method throws, or gives a kind Atmosphere does not know, Atmosphere cannot tell what you meant: it writes nothing for that post and leaves everything the post already has on the member's account as it is.
* Do not refer to Atmosphere's classes: the plugin may be off or not installed, and your type must work without it.
