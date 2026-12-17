# Official Plugins

The following plugins for Idno were created by the core project team. Most are bundled with Idno
and live in the main repository under `IdnoPlugins/`. They are listed here so you know what each one does.

## Bundled plugins

### Content types

* **Status updates** – Simple status updates and replies.
* **Text posts** – A lightweight blogging engine for long-form articles.
* **Photos** – Simple photo uploader.
* **Audio** – Upload audio or music and turn your site into a podcast (the `Media` plugin; it also handles video).
* **Events** – A lightweight way to post or reply to events, including RSVPs.
* **Checkin** – An easy way to check into a geographic location.
* **Bookmark** – Bookmark a page (the `Like` plugin).
* **Static pages** – Host static pages in Idno.
* **Homepage content** – Choose which content types the home page lists (the `HomepageTypes` plugin). Without it, the home page lists every type.

### Federation, syndication and APIs

* **ActivityPub** – Federation support. Lets people follow your profile from Mastodon and other compatible
  platforms, and delivers your posts to followers. Works best with the asynchronous event queue: without it, each post is delivered while the member waits.
* **IndiePub** – Support for IndieAuth and Micropub for every member of the site, so apps such as Micropub clients can sign in and post for them.
* **Webhooks** – Syndicate via webhooks.
* **Atmosphere** – Save members' posts to their own accounts on the Atmosphere (the AT Protocol network) as
  standard.site records. Supports OAuth authentication, automatic sync of new content, and backfill of existing
  posts. See [Atmosphere](atmosphere.md).

* **Video** – Share videos from PeerTube and Loops sites. Not switched on for a new site. See [Video](video.md).
* **Portfolios** – Collect your posts into named lists shown from your profile. Switched on for a new site. See [Portfolios](portfolios.md).
* **Moderation** – Members report posts and comments; administrators review reports and take things down. Not switched on for a new site. See [Moderation](../admin/moderation.md).

### Appearance

* **Custom CSS** – A stylesheet editor to modify the visual style of your site (the `Styles` plugin).

## Console plugins

These add commands to Idno's command-line interface (they live under `ConsolePlugins/`). The event queue worker, `service-event-queue`, is part of core: see [Advanced options](../install/advanced.md).

* **Export** – Exports Idno posts to a simple JSON format.
* **GhostExport** – Exports Idno posts to Ghost's Lexical JSON format (`ghost-export`). Public posts are written as published posts and unpublished ones as drafts. Posts that are not public are left out, and so are the posts of accounts that are being deleted; the command tells you how many it left out. Add `--include-private` to write the non-public posts too, as drafts that are not public, so that importing the file never publishes them.
* **BuildLanguage** – Extracts translatable strings from PHP files and generates `.pot` files.
* **Example** – An example plugin showing how to use the console plugin interface.

## Plugins distributed separately

### [Markdown](https://github.com/idno/Markdown)

Replaces Idno's rich text editor with a markdown editor.

Requires: Idno 0.7
