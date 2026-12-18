# Site settings

This page shows you how to set your site's name, description and language, who can join, whether the site is private,
and what appears on your homepage, and where to find the information pages about your installation.

## The site settings page

Open `/admin/` ("Dashboard" in the menu; the page itself is headed "Site Settings"). Change what you need and press
**Save updates** at the bottom.

![The Site Settings page with its three groups of settings](../img/screens/admin-site-settings.png)

The page has three groups of settings.

### Site Details

**Site name**
: The name shown in the browser's title bar, in your site's header, and in the emails your site sends.

**Site summary**
: A sentence about what your site is for. It is used as the description of your homepage, for example in the preview
  other sites show when someone shares a link to it.

**Site language**
: The language the whole site is shown in, or "Each visitor's own language" to let each visitor's browser choose.
  See [Choosing your site's language](../install/site-language.md). If the server's configuration sets the language,
  the field is greyed out and says so.

**Homepage title**
: What the browser shows as the title of your homepage. Leave it empty to use the site name.

**Items per page**
: How many posts each page of a list shows: your homepage, a member's profile, a tag. The default is 10. It can be
  any whole number from 1 to 100; anything else is refused and the setting stays as it was.

**Single user site**
: Turn this on when the site belongs to one person. Your profile is then shown at the top of the homepage (when the
  site has exactly one administrator), and IndieWeb sign-in uses your site's own address as your identity instead
  of your profile address. It is on for a new site; turn it off for a site with several members.

A post's address is always its year and a name made from its title, such as `/2026/my-first-post`. There is no
setting for it.

### Registration and privacy

**Allow registration**
: When this is on, anyone can create an account from the sign-up page. When it is off, people can join only with an
  invitation from an administrator (see [Members and invitations](users.md#inviting-people)). Registration is closed
  on a new site as soon as its first account is made. On a private site people join by invitation only, whatever
  this says.

When registration is closed, the sign-in page has no "Register" link. Someone who opens `/account/register` without an
invitation is told "You need an invitation to join", with a button to sign in. Someone who follows an invitation link
that has expired, was withdrawn or was used already is told so and asked for a new one. Members who already have an
account are not affected.

**Make site private**
: When this is on, only members who are signed in can see anything on the site, and the site stops telling other
  servers about its posts, and people can join only with an invitation. Read [Private sites](private-sites.md) before you turn it on. A plugin can prevent a site
  from being made private; when one does, the setting is not shown.

**Per-post privacy**
: When this is on, the form for writing a post lets the author choose who can see it. When it is off, the choice is
  hidden and new posts are public; a post that already has another setting still shows the choice when it is edited.
  It is on for a new site.

### Technical Settings

**WebSub hub**
: When a public post is published, your site tells this hub, which passes the news on to feed readers that have
  subscribed through it. A new site starts with a hub address already filled in. Empty the field if you don't want
  your site to tell any hub. The address must start with `http://` or `https://`; one that doesn't is not used, and
  the page says so. See [WebSub](federation.md#websub).

**Avatar as favicon**
: On pages that belong to a member, such as their profile and their posts, use the member's profile picture as the
  page's icon, and as the picture other sites show in a link preview. It is on for a new site.

**Backup share image**
: The address of an image to show in link previews instead of Idno's logo. It is used only while **Avatar as
  favicon** is off.

**Include permalinks when syndicating**
: The setting is saved, but nothing in Idno uses it at present.

Plugins can add their own settings to this page.

If the server's `config.ini` or environment fixes one of these settings, the value there wins over what you save
here. See [the configuration reference](../install/config.md#which-one-wins).

## Homepage content

Open `/admin/homepage/` ("Homepage content" in the menu). This page belongs to the **Homepage content** plugin: turn
the plugin on from the [Plugins page](plugins-and-themes.md) first. Without it, your homepage shows every kind of
post.

The page lists every kind of post the site has, such as status updates, posts and photos, with a switch for each.
Turn a kind off to keep it off your homepage. Those posts are still published: they appear on their own pages, on
members' profiles, and in the list for their kind (for example `/content/photos/`). Press **Save** when you are done.
When everything is turned on, or nothing is, the homepage shows every kind.

## Statistics

`/admin/statistics/` ("Statistics" in the menu) is a count of what your site holds. Under "Basic" it lists "Users", the
number of accounts, and then one line for each kind of post, with how many there are. Each kind is named by the
name of the code that handles it, such as `IdnoPlugins\Text\Entry` for text posts and `IdnoPlugins\Photo\Photo`
for photos. A kind from a plugin that is turned off, and that holds no posts, is not listed. Plugins can add their own
figures under headings of their own.

Use it to see how fast a community is growing and which kinds of post members use, and to check, after an import or
an upgrade, that the numbers are about what you expect. The page changes nothing and shows nothing that is not
already yours to see as an administrator.

![The Statistics page showing the number of users and the number of posts of each kind](../img/screens/admin-statistics.png)

## Diagnostics

`/admin/diagnostics/` ("Diagnostics" in the menu) runs some basic checks on your installation and tells you about
anything that looks wrong:

- whether the site is served over HTTPS (it should be);
- whether your version of PHP is recent enough, and whether the PHP extensions Idno needs are there;
- whether the database holds exactly one stored configuration;
- whether the place your uploads go (a folder, or an object storage bucket) can be written to and read;
- whether you are running Idno straight from a copy of its source code rather than a released package (that works,
  but a release may be steadier).

When every check passes, the page says "Basic checks on installation discovered no problems." Otherwise it lists each
problem in a yellow box. Under "What Idno needs from this server" it shows the PHP version Idno needs against the
one you have, and a badge for each required PHP extension, marked "missing" for any the server lacks. Asking your
host to install a missing extension, or to upgrade PHP, is the fix for either.

**Generate detailed report** makes a fuller report in plain text, to paste to whoever is helping you: the site's
settings, the session and the server's variables. Secrets such as passwords and keys are replaced by markers, but
the report still has the address and setup of your site, so share it only with the person helping you. See
[Logs and diagnostics](../install/debugging.md).

![The Diagnostics page with the basic checks, the PHP requirements and the Generate detailed report button](../img/screens/admin-diagnostics.png)

When a newer version of Idno has been published, the Site Settings page tells you. To find out, your site asks the
project's published version file at most once every twelve hours.

## About

`/admin/about/` ("About" in the menu) shows which version of Idno your site runs. Have it handy when you ask for help
or report a problem.

## Legacy tables

After an upgrade from Idno 1.x, `/admin/legacytables/` ("Legacy tables" in the menu, shown only while there is
something to look at) holds what the upgrade left behind. See [Upgrading](../install/upgrade.md) for the upgrade
itself. The page shows:

- the old database's tables, kept under their old names with `legacy_` in front, with the number of rows each held
  (an estimate). Idno no longer reads them. Keep them until you are sure the upgrade went well, then delete them
  with **Delete the legacy tables**: type `delete` in the box to confirm. Deleting cannot be undone and the upgrade
  can no longer be reversed afterwards, so take a [backup](backups.md) first. The button is not offered while the
  upgrade is unfinished;
- "Rows that were not carried over": records from the old database that could not be moved, each with the reason. They
  are kept in the table `idno_upgrade_rejects`, which deleting the legacy tables does not touch;
- "References that name no record": links from one record to another that could not be matched when the site was
  upgraded. They were left as they were and nothing was deleted;
- "Tables created by an old Idno process": tables with 1.x names that appeared after the upgrade, because a queue or
  cron job was still running the old version. Stop that process.

## Where next

- Decide who can join: [Members and invitations](users.md).
- Make the site members-only: [Private sites](private-sites.md).
- Settings that are not on these pages live in `config.ini`: see [the configuration reference](../install/config.md).
- Something not working? [Log files and diagnostics](../install/debugging.md).
