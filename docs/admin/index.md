# Administering an Idno site

This section shows you how to run an Idno site from its administration pages: its settings, its members, its email,
its plugins and themes, and how it talks to the rest of the web.

## The administration area

The administration area is a set of pages under `/admin/` on your site. If your site lives at
`https://example.com/`, its settings are at `https://example.com/admin/`.

Only administrators can open these pages. Anyone else who tries gets a "not allowed" page instead.

## Who is an administrator

- **The first account on a new site.** When you finish installing Idno, the first account you create becomes the
  site's administrator. On a brand-new site, registration then closes, so nobody else can sign up until you open
  it again or invite them.
- **Anyone an administrator promotes.** On the Users page, an administrator can make any member an administrator,
  or invite someone as an administrator. See [Members and invitations](users.md).

Administrators can change every setting, manage members, turn plugins on and off and install themes. A site can have
as many administrators as you like. Idno always keeps at least one: it will not let you take away the rights of, or
delete, the last administrator who can sign in. Banning an administrator takes their administrator rights away too (see
[Moderation](moderation.md)).

!!! note "Programs never count as administrators"
    Apps that post to your site with an API key or an access token (for example a Micropub app) act as their
    member, but never as an administrator, even when that member is one. Only a person signed in with a browser can
    use the administration pages.

## Finding your way around

The administration pages share a side bar with a link to each page, and a "Back to site" link at the bottom.

| Page | Address | Menu label |
|---|---|---|
| Site settings | `/admin/` | "Dashboard" |
| Themes | `/admin/themes/` | "Themes" |
| Plugins | `/admin/plugins/` | "Plugins" |
| Users | `/admin/users/` | "Users" |
| Email | `/admin/email/` | "Email" |
| Statistics | `/admin/statistics/` | "Statistics" |
| Import | `/admin/import/` | "Import" |
| Export | `/admin/export/` | "Export" |
| Diagnostics | `/admin/diagnostics/` | "Diagnostics" |
| About | `/admin/about/` | "About" |

After an upgrade from Idno 1.x, a "Legacy tables" entry (`/admin/legacytables/`) also shows for as long as there is
something left over to look at. See [Upgrading](../install/upgrade.md).

### Pages that plugins add

Plugins add their own pages to the menu, between "Email" and "Statistics", when they are turned on. The bundled
ones are:

| Menu label | Address | Plugin | Where it is explained |
|---|---|---|---|
| "ActivityPub" | `/admin/activitypub/` | ActivityPub | [Federation](federation.md#activitypub) |
| "Atmosphere" | `/admin/atmosphere/` | Atmosphere | [Federation](federation.md#the-at-protocol-atmosphere) |
| "Homepage content" | `/admin/homepage/` | Homepage content | [Site settings](site-settings.md#homepage-content) |
| "Moderation" | `/admin/moderation/` | Moderation | [Moderation](moderation.md) |
| "Video" | `/admin/video/` | Video | [Plugin settings](plugin-settings.md#video) |
| "Custom CSS" | `/admin/styles/` | Custom CSS | [Plugin settings](plugin-settings.md#custom-css) |
| "Pages" | `/admin/staticpages/` | Static pages | [Plugin settings](plugin-settings.md#pages) |
| "Webhooks" | `/admin/webhooks/` | Webhooks | [Plugin settings](plugin-settings.md#webhooks) |

![The administration side bar listing Dashboard, Themes, Plugins, Users, Email, the plugin pages, Statistics, Import, Export, Diagnostics and About](../img/screens/admin-menu.png)

## In this section

- [Setting up a new site](new-site.md): a checklist for the first day.
- [Site settings](site-settings.md): the site's name, language, registration, privacy, links, homepage and the
  information pages.
- [Members and invitations](users.md): inviting people, administrators, blocking, and deleting accounts.
- [Email](email.md): connecting your site to a mail service so that invitations and password resets arrive.
- [Private sites](private-sites.md): what happens when you make your site members-only.
- [Plugins and themes](plugins-and-themes.md): turning features on and off, installing more, and changing the look.
- [Importing and exporting](import-export.md): moving your posts in and out, and the full archive.
- [Moderation](moderation.md): handling reports from members, taking content down and banning accounts.
- [Federation](federation.md): ActivityPub (Mastodon and the fediverse), the AT Protocol (Bluesky), and the IndieWeb.
- [Plugin settings](plugin-settings.md): video sources, custom CSS, static pages and webhooks.
- [Backups](backups.md): what to copy, how often, and how to check that you can restore.

Statistics, Diagnostics, About and Legacy tables are covered at the end of [Site settings](site-settings.md#statistics).
What each plugin does, and how each kind of post appears on the fediverse and on Bluesky, is in
[Official plugins](../plugins/project.md) and [Content types](../plugins/content-types.md).

## Where next

- New site? Work through [Setting up a new site](new-site.md).
- Setting up a server: [Installing and Upgrading Idno](../install/index.md).
- Settings that live in `config.ini`: [the configuration reference](../install/config.md).
