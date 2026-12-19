# Official Plugins

The plugins on this page were made by the Idno project and ship with Idno, in the `IdnoPlugins/` folder of the
installation. Each one is turned on or off from the Plugins page of the administration (see
[Plugins and themes](../admin/plugins-and-themes.md)). A new site starts with Status updates, Text posts, Photos,
IndiePub, ActivityPub and Portfolios turned on, and the rest turned off.

The first column is the name shown on the Plugins page. Where the plugin's folder has another name, it is in
parentheses: that is the name to use in `config.ini` settings such as `alwaysplugins[]`.

## Content types

How each of these appears on the fediverse and on the AT Protocol is on [Content types](content-types.md).

| Plugin | On for a new site | What it does |
|---|---|---|
| Status updates (`Status`) | Yes | Short status updates and replies. |
| Text posts (`Text`) | Yes | Articles with a title and a longer body. |
| Photos (`Photo`) | Yes | Photo posts with one or several pictures, each with its own alt text. Several pictures are shown as a carousel. |
| Audio (`Media`) | No | Upload audio or music, and turn your site into a podcast. |
| [Video](video.md) | No | Post a video from YouTube, Vimeo, Dailymotion, TikTok, Bluesky, PeerTube or Loops. The video stays where it is. |
| Events (`Event`) | No | Post an event, and reply to events with an RSVP. |
| Checkin | No | Check in to a place, with its position. |
| Bookmark (`Like`) | No | Bookmark a page, with your own comment. The same plugin makes likes and reposts. |
| Static pages (`StaticPages`) | No | Pages that stand apart from the stream, such as an "about" page. Administrators make them. See [Plugin settings](../admin/plugin-settings.md#pages). |
| [Portfolios](portfolios.md) | Yes | Members collect their own posts into named lists shown from their profile. |

## Federation, sign-in and syndication

| Plugin | On for a new site | What it does |
|---|---|---|
| ActivityPub | Yes | Lets people follow members from Mastodon and other fediverse servers, and delivers public posts to their followers. Works best with the asynchronous event queue: without it, each post is delivered while the member waits. See [Federation](../admin/federation.md#activitypub). |
| [Atmosphere](atmosphere.md) | No | Saves members' posts to their own accounts on the AT Protocol network (Bluesky is one of its apps), with sync of new posts and a backfill of older ones. See [Federation](../admin/federation.md#the-at-protocol-atmosphere). |
| IndiePub | Yes | IndieAuth and Micropub for every member: apps and sites that support them can sign a member in and post for them. See [Federation](../admin/federation.md#indieauth-and-micropub). |
| Webhooks | No | Sends a message to a web address, such as a Slack webhook, when a member publishes a status update, text post, bookmark or event and chooses it. See [Plugin settings](../admin/plugin-settings.md#webhooks). |

## Running the site

| Plugin | On for a new site | What it does |
|---|---|---|
| Moderation | No | Members report posts, comments and people. Administrators review the reports, take content down and ban accounts. See [Moderation](../admin/moderation.md). |
| Homepage content (`HomepageTypes`) | No | Choose which kinds of post your homepage lists. Without it, the homepage lists every kind. See [Site settings](../admin/site-settings.md#homepage-content). |
| Custom CSS (`Styles`) | No | A stylesheet editor to change how your site looks without writing a theme. See [Plugin settings](../admin/plugin-settings.md#custom-css). |
| Legacy pages (`LegacyPages`) | No | Keeps the pages of plugins written for Idno 1.x working until those plugins are updated. Enable it only if a plugin you rely on shows "page not found" for its pages. See [Upgrading Idno](../install/upgrade.md). |

## Console plugins

Console plugins add commands to Idno's command line tool, `bin/console`. They live under `ConsolePlugins/`, are always
on, and do not appear on the Plugins page. The event queue worker, `service-event-queue`, is part of Idno itself: see
[Running background services](../install/advanced.md).

| Plugin | What it does |
|---|---|
| Export | `export` writes your posts, and the members who wrote them, as JSON. |
| GhostExport | `ghost-export` writes your posts in the format of the Ghost publishing platform (Lexical JSON). Public posts become published posts and unpublished ones become drafts. Posts that are not public are left out, and so are the posts of accounts that are being deleted. The command tells you how many it left out. Add `--include-private` to write the non-public posts too, as drafts, so that importing the file never publishes them. |
| BuildLanguage | `build-lang` collects the translatable text of the code into the files translators work from. For people who translate or write plugins. |
| Example | `example` is a small plugin that shows how a console plugin is written. |

## More plugins

Plugins made by other people are listed on [Community plugins](community.md).
