# Plugins and themes

This page shows you how to turn your site's features on and off with plugins, add plugins written by others, and
change how your site looks with a theme.

## Plugins

A **plugin** adds something to Idno: a kind of post (photos, events, check-ins), a connection to another network
(ActivityPub, the AT Protocol), or a tool (moderation, custom CSS). Idno comes with a set of plugins; see
[Official plugins](../plugins/project.md) for what each one does.

A new site starts with six turned on: Status updates, Text posts, Photos, IndiePub, ActivityPub and Portfolios. Every
other bundled plugin is off until you turn it on.

### Turning a plugin on or off

Open `/admin/plugins/` ("Plugins" in the menu). Every plugin installed on the server is listed in alphabetical
order, with its version, its author and a short description. Press **Enable** to turn one on, or **Disable** to turn it
off. The change takes effect at once, without leaving the page.

![The Plugins page listing each plugin with its version, author, description and an Enable or Disable button](../img/screens/admin-plugins.png)

Turning a plugin off doesn't delete anything it stored, so you can turn it on again later and carry on. While a plugin
is off, its page leaves the administration menu, and a federation plugin stops sending and receiving. Posts that were
already delivered to other servers stay there.

Turning on a plugin that adds a page to the administration menu (ActivityPub, Atmosphere, Homepage content,
Moderation, Video, Custom CSS, Pages, Webhooks) adds that page between "Email" and "Statistics". Each is explained in
[Federation](federation.md), [Moderation](moderation.md), [Site settings](site-settings.md#homepage-content) or
[Plugin settings](plugin-settings.md).

A plugin whose code Idno could not load says "Could not be loaded" and gives the reason. It cannot be enabled until
that is fixed. One that is on the site's list but cannot load still has a **Disable** button, so you can take it off.

### Installing another plugin

Plugins written by other people are listed on [Community plugins](../plugins/community.md). To install one:

1. Get the plugin's folder, for example by downloading it from its project page.
2. Copy the folder into the `IdnoPlugins/` folder of your Idno installation. The folder's name matters: it must be
   the name the plugin's code uses, so keep the name its instructions give. Inside it you should see a `Main.php`
   and a `plugin.ini` file.
3. Open `/admin/plugins/`. The plugin is now in the list: press **Enable**.

Read the plugin's own instructions too: some need extra steps, such as installing libraries.

A plugin made for an earlier version of Idno may not work on this one. If a plugin breaks your site, take its folder
out of `IdnoPlugins/`, or ask whoever runs the server to name it in `antiplugins[]` (below).

!!! warning "Only install plugins you trust"
    A plugin runs with the same access as Idno itself: it can read and change everything on your site, including
    members' accounts. Install plugins only from people you trust.

### Plugin settings in config.ini

Whoever runs the server can control plugins from `config.ini`, which wins over the Plugins page:

`alwaysplugins[]`
: Plugins that are always on. On the Plugins page they say "Always on" and have no Disable button.

`antiplugins[]`
: Plugins that are never loaded. On the Plugins page they say "Turned off" and have no Enable button.

`hiddenplugins[]`
: Plugins left out of the list on the Plugins page. Whether they are loaded does not change.

For example, to make sure the Moderation plugin is always on and the Webhooks plugin is never used:

    alwaysplugins[] = 'Moderation'
    antiplugins[] = 'Webhooks'

Use the plugin's folder name. See [the configuration reference](../install/config.md#plugins-and-themes) for more.

## Themes

Idno comes with one look, shown when no theme is chosen. It is the look you see on a new site, and it also draws the
administration pages.

A **theme** changes how that look appears. Open `/admin/themes/` ("Themes" in the menu) to see the themes installed
on the server. The theme in use is marked "Active". Press **Enable** on another one to switch to
it. The change is immediate, and your posts and settings stay as they were. A new Idno has no extra themes
installed.


If the server's configuration fixes the theme, the page says so and the choice here has no effect.

### Installing another theme

Copy the theme's folder into the `Themes/` folder of your Idno installation. It needs a `theme.ini` file to be
listed. Then open `/admin/themes/` and press **Enable**.

To leave a theme out of the list, name its folder in `config.ini`:

    hiddenthemes[] = 'ThemeFolder'

### Changing the look yourself

To adjust colors and fonts without writing a theme, use the [Custom CSS](plugin-settings.md#custom-css) plugin. To
write a theme of your own, see [Writing themes](../developers/themes/index.md).

## Where next

- What each bundled plugin does: [Official plugins](../plugins/project.md).
- Settings of the bundled plugins: [Plugin settings](plugin-settings.md) and [Federation](federation.md).
- Writing a plugin: [Writing plugins](../developers/plugins/index.md).
