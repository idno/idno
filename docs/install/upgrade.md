# Upgrading Idno

Upgrading Idno is designed to be simple: back up, replace the files, and load your site. This page
tells you what to expect, in the order you need it. Plugin and theme authors find what changed for them in
[Upgrading a plugin or theme](../developers/plugins/upgrading.md).

If your site runs on **MongoDB**, it cannot start on this version: Idno 2.0 no longer runs on
MongoDB. The site shows a page that says so (and every command but `idno:import:mongo` and
`idno:upgrade` prints the same line; `idno:upgrade` exits with an error), and nothing is changed. Move
its data to MySQL, MariaDB or SQLite first, as "Moving a MongoDB site" describes, then follow the rest
of this page for the new database.

## Before you start

1. **Check your server.** Idno 2.0 needs PHP 8.4 or later, and MySQL 8.0 or later or MariaDB 10.6
   or later (see [System requirements](requirements.md)). On an older database server the site shows
   a page saying so and changes nothing.
2. **Check your version.** Upgrade a 1.x site to Idno 1.99, the last 1.x release, and load it once in
   a browser first, then upgrade to this version. `version.idno` in your Idno directory says which
   version you have. The upgrade can read a site as old as Idno 1.6.4; if yours is older than that, the
   site tells you and changes nothing.
3. **Back up** the database and your Idno directory (including your upload directory and
   `configuration/config.ini`). The upgrade keeps your old data (see "What happens to your data"), but
   a backup is the only way back from anything else going wrong.
4. **Stop every Idno process that runs the old code**: the event queue worker
   (`service-event-queue`), the cron service, and anything else that runs Idno from the command line
   or on a schedule. Do this before you replace the files. Two reasons:
    * anything those processes write while the upgrade runs is not carried over to the new database;
    * an old process running after the upgrade has renamed the old tables creates some of them again.
      While the upgrade is still checking its copy, that stops it with a message until it is sorted
      out (see "If the upgrade stops"); once the upgrade has finished, the site ignores those tables,
      and whatever the old process writes into them is lost.

    You start them again, with the new code, once the upgrade is finished.

5. **Check the on/off settings in your environment variables.** Until now an `IDNO_` (or `KNOWN_`) variable set to `false`, `off`, `no`, `none` or `null` counted as ON, because it is text that is not empty. After the upgrade it is OFF, as the same word is in `config.ini`. Look for the variables that change who can see or join your site, or how safe it is:
    * `IDNO_WALLED_GARDEN` set to one of those words: the site was private until now and becomes public (and, being public, federates and announces posts again);
    * `IDNO_OPEN_REGISTRATION` set to one of them: registration was open and is now closed;
    * `IDNO_DISABLE_SSL_VERIFY=false`: it used to turn certificate checks OFF and no longer does, so a connection to a server with a self-signed certificate can now fail;
    * `IDNO_DEBUG=false`: it now really hides error messages from visitors.

    Remove a variable you do not want, or set the value you really want, before you upgrade. A value of `0` or `1`, and settings that hold text (a password, the title), are read as before.

6. **Disable a plugin that extends a core page class that Idno 2.0 deleted** (see "Plugins that extend a page class that is gone stop the site", below), and look in the plugin's folder or its release notes for a version made for 2.0.

## How to upgrade

1. Replace your Idno files with the new release, **except** your upload directory, your
   `configuration/config.ini` file and, on a site that uses SQLite, the `data/` directory, which holds
   the database. If you copy the new files over the old ones instead of replacing the directory, delete
   the files this version removed (see "Upgrading by overwriting files leaves removed files behind",
   below).
2. Fetch the libraries Idno uses, from your Idno directory (on the server, or on your own computer
   before you upload the files, `vendor/` included). Idno 2.0 needs libraries a 1.x site does not have:

        composer install

3. If your server runs PHP's opcache with `opcache.validate_timestamps=0`, restart PHP now (see the
   warning under "Other changes in 2.0").
4. Load any page of your site in a browser.

While the database is not up to date, every page of the site shows an upgrade page instead of the
site, to everyone. For a 1.x site it says "Idno is upgrading its database" and shows how far the
copy of each part of your site has got (posts and people, the feed reader, site records, settings),
for example `1500 of 12000 copied`. On a large site this takes several minutes. The page does the
work in short steps and reloads your site by itself when it is done.

* You can close the page and open it again later: the upgrade carries on from where it stopped.
  It only moves on while the page is open in a browser somewhere (or while the command below runs).
* Feeds, the API and other programs that ask the site for something get a short "Idno is upgrading
  its database." answer until it is done.
* You need no shell access. If you have one, you can instead run, from your Idno directory:

        php bin/console idno:upgrade

    It does the whole upgrade in one run, printing what it does, and does nothing when the database is
    up to date. `php bin/console idno:upgrade --status` shows where the upgrade stands without changing
    anything. Run it as the user your web server runs as (for example `sudo -u www-data php bin/console
    idno:upgrade`): it creates cache directories under `var/` (and, on SQLite, a lock file beside the
    database) that the web server must be able to write to afterwards. If the database cannot be
    reached, the command prints Idno's database error page and stops, as every command does.
* If the page says **"The old tables are in use by something else, such as a database backup or an
  old Idno process, so they cannot be renamed yet."**, the copy is done and the upgrade is waiting to
  rename the old tables, which something else is reading or writing (a nightly backup that is still
  running, or an Idno process you have not stopped). Nothing is wrong: the upgrade goes on by itself
  when that has finished. If it does not, stop the old Idno processes. (`idno:upgrade` waits up to a
  minute, then stops with the same sentence; run it again later.)

A new installation, and any later release that changes the database, shows the same page for a few
seconds ("Idno is setting up its database", "Idno is updating its database").

## What happens to your data

* **Nothing is deleted.** Idno copies your 1.x data into new tables (`idno_entities`, `idno_settings`
  and others). When the copy is done, it renames all your old tables at once, adding `legacy_` in
  front of their names (`entities` becomes `legacy_entities`), checks the copy against them, and then
  opens the site. No row of the old tables is changed (on MySQL 8.4 or later they lose their internal foreign keys, which that server refuses to rename). They stay until you delete them (see
  "Afterwards").
* **Rows that cannot be carried over are kept and listed.** A row of the old database that the new
  one cannot hold is not copied. It is kept, with its full contents, in the table
  `idno_upgrade_rejects` (which is never deleted), and listed with its reason on the admin page
  "Legacy tables" (see "Afterwards"). The page shows how many there are while it runs (`3 not
  carried over`). The reasons you may see:
    * *contents are not valid UTF-8*, *contents are not valid JSON*, *contents are not a JSON object
      or array*: the stored record was damaged before the upgrade (it could not have been read by
      Idno 1.x either).
    * *contents are nested deeper than 512 levels*: the record is nested more deeply than PHP can
      read.
    * *the database refused the document: ...*: the database server will not store it. The most
      likely case is a record nested more deeply than the server allows: MariaDB accepts JSON nested
      at most 31 levels deep (MySQL 100). Another is a record whose `access` value is longer than
      255 characters.
    * *its uuid equals that of the copied record ...*: two records whose addresses differ only in a
      way the new database treats as equal. The new database compares text the way the last 1.x
      versions compared post contents: ignoring capital letters, accents and trailing spaces, and
      treating `ß` as `ss`. So `…/straße` and `…/strasse` are now the same address. The first one
      copied is kept; the other is listed here.
    * *its _id ... is that of the copied record ...*: two records with the same internal id.
    * A row that had no search text in the old database (its row in the `_search` table was missing)
      is copied with empty search text: it is not found by the site's search until it is saved again
      (edit and save the post).
    * *superseded configuration*: an older copy of your site's settings. Idno 1.x could keep several;
      the newest became your settings. This one is normal and needs nothing from you.
    * *cannot be the settings: ...*: a settings record that the new settings table cannot hold.
    * *the database refused the settings: ...*: the database server would not store the newest
      settings record (for example a value it cannot hold). The next-newest usable record becomes your
      settings instead; if none can, the site starts with empty settings, and you set them again on
      the admin pages.

* **Posts, groups and follows are tied to each other by record id.** Idno 1.x recorded who owns a post, who may read it and who follows whom by the address of the member or group. The upgrade now writes the record's own id instead, so those links no longer depend on your site's address, and a file stays attached to the post it belongs to. It runs as the last step, after the check, and can be stopped and started again at any time (the upgrade page says "Updating the references between records"); running it a second time changes nothing. The old tables are not touched, and each file keeps the old address it had, so going back to 1.x still works. A member's pending WebSub subscriptions are cleared: they expire after a day anyway.
* **Your uploaded files have to be where Idno can find them.** The upgrade looks for the files your posts attach in the upload directory (`uploadpath`), in the folder named after your site (the host of `url`, without `www.`). If it finds none of them, it stops with a message and changes nothing in your files. Set `file_path_host = "the-folder-name"` in `configuration/config.ini` (or `IDNO_FILE_PATH_HOST`), check `uploadpath`, and load the page again. When it finds your files in the folder, it stores `file_path_host` as a site setting, so later changes of the address do not lose them. A file that is not there at all is only counted, not an error.

    If your site was moved to another address or server before you upgrade, give it its new `url` and list the old address in `previous_addresses` first, and set `file_path_host` to the name of the folder your files are in (it is named after your old domain). Your posts and your members' profiles still carry the old address, and the upgrade needs both to recognize them. [Moving your site](data_migration.md) has the steps.

    If your site truly has no files in its upload directory (they were lost, or you kept them somewhere else), run `php bin/console idno:upgrade --without-files`. The upgrade then does not stop on a folder that holds none of them: it still marks every file that is in the folder, and it counts the files that are not (`php bin/console idno:upgrade --status` shows the count again). The posts and everything else upgrade as usual. A file that is not marked is served to anyone who has its address, as on 1.x, including the attachments of posts that are not public: so a file you put in the folder later is public until you run `php bin/console idno:upgrade --convert-files`, which marks it with its post and closes it. You can run that as often as you like; it says how many files it marked and how many are still missing.

## Afterwards

### What to do

* **Set the site's `url`.** Links in the mails the site sends (a password reset, an invitation) are built from it as written; without it they use the address of the request that caused the mail. If your site uses the queue it is required: the worker never guesses the site's address: it refuses to start unless `configuration/config.ini` has `url = "https://your.domain/"` (the way to do it: every console command reads it; `IDNO_URL=https://your.domain/` in the environment works too, for each command that needs it). A site made by the 1.x installer has no `url` there: the address was worked out from each request. The worker has no request, and the address with its scheme is part of what it signs and sends to other servers, so it must be the address visitors use, `https` for a site served over TLS.
* **Start your queue worker again**, with the new code (for example
  `php bin/console service-event-queue`; see [The event queue](advanced.md)). The first time the queue worker starts it
  moves any events the old queue left waiting into the new queue (it says so, and says if one could not
  be moved: such a record, including one whose data holds an object of a class that no longer exists, is
  left where it is). It also removes the old queue's completed records (a few hundred each time it
  starts; nothing reads them any more).
* **Run `php bin/console cache:warmup` after replacing the files,** as the web server's user. It compiles the templates into `var/cache/`; without it each is compiled the first time a page draws it.
* **Plugin indexes.** Plugins can ask for database indexes on fields they look up often. The upgrade
  page creates Idno's own indexes, not the plugins'. A plugin's indexes are created when you enable
  the plugin on the admin Plugins page, or for every enabled plugin when you run
  `php bin/console idno:upgrade` once. Without a shell, disable and enable each plugin again. Until
  then some plugin pages may be slower on a large site. They show the same content with and without
  the indexes as long as the plugin's records hold a single value in each field it declares, which is
  what declaring an index promises; a record that holds a list in such a field (a plugin that broke
  that promise) is found by the plugin's lookups only until the index exists.
* **Review what was not carried over.** Site administrators see a "Legacy tables" entry in the
  admin menu while there are legacy tables or rows that were not carried over. The page
  (`/admin/legacytables/`) lists the old tables with their row counts, and every row that was not
  carried over with its address and its reason. Their full contents are in the table
  `idno_upgrade_rejects`, which you can read with your database tool (phpMyAdmin, for example).
* **Review the references that were left as they were.** A link between records that names a record the site does not have (a post whose owner was deleted before the upgrade, a follow of an account that was removed, or an address that differs from the member's in capitals or `http` against `https`; a comment made on your own site whose author's profile address names no single member any more is listed as `annotations.owner_url`, and stays as it was) is left exactly as it was, and listed: the "Legacy tables" page shows how many there are and the first of them, `php bin/console idno:upgrade` prints the same, and the whole list is the table `idno_upgrade_unresolved` (collection, record, field and value). Nothing was deleted or guessed, and usually nothing needs doing: a post whose owner no longer exists simply has no owner, as before. The upgrade converts once, so running it again changes nothing, and the list does not shrink. If you do want to repair one, change the value in the record's `data` with your database tool (and, for an `owner`, the record's `owner` column too) to the id of the member or group it should name; the list still shows it.
* **Deleting the old tables.** When you are sure the upgrade went well, delete the `legacy_` tables
  to free the space they take: on the "Legacy tables" admin page, type `delete` in the box and press
  "Delete the legacy tables". With a shell, `php bin/console idno:upgrade --drop-legacy` lists them
  with their row counts, and `php bin/console idno:upgrade --drop-legacy --yes` deletes them. (The
  row counts are the database's own estimates, so they are approximate.) Only
  the renamed 1.x tables are deleted; the rows that were not carried over (`idno_upgrade_rejects`)
  are kept. **This cannot be undone**: once they are deleted, the only way back to Idno 1.x is your
  backup. If the page or the command stops part-way, run it again to finish. If it says that a table
  outside the Idno 1.x tables refers to a legacy table, run again cannot help: a table of an old
  plugin, say, has a foreign key into one of them. The server's error log (or the command) names that
  table; remove it, or its foreign key, first. Idno also refuses to delete anything while the old
  1.x tables are back beside the upgraded site (see "If the upgrade stops").
* **Tables created by an old Idno process.** If an old Idno process was still running after the
  upgrade, it may have created some tables with the old names again (`reader`, `versions`,
  `entities_metadata`, `entities_search`, `site`, `site_metadata`, `site_search`). The site
  never reads them, and the "Legacy tables" page lists them under "Tables created by an old Idno
  process". Stop that process; then remove those tables with your database tool if you wish. Idno
  does not delete them for you. The one exception: if the table `entities` is back as well, so that
  `entities`, `entities_metadata` and `entities_search` are all there, an old Idno process did not make
  them (it never creates `entities`); Idno takes it that the 1.x site was restored, and closes the
  site with the message described under "If the upgrade stops".
* **`external_plugin_path` is read from `config.ini` only.** If you stored it in the database, put `external_plugin_path = '/path'` in `configuration/config.ini` (or `IDNO_EXTERNAL_PLUGIN_PATH`); a stored value is ignored.
* **A `directloadplugins` folder no longer replaces a plugin Idno ships.** If your `config.ini` points `directloadplugins` at your own copy of a bundled plugin under the bundled plugin's name, Idno now loads its own copy. To keep using yours, give it a name of its own (its folder, its namespace and the name in `directloadplugins`), and enable it under that name.

### What you will find changed

* **Everyone logs in again.** Logged-in sessions are not carried over.
* **A private site stops federating.** If the site is private (`walled_garden`), its members' followers on other servers stop receiving their posts, the members can no longer be found or followed from other servers (the actor and WebFinger addresses answer 404), and the site no longer pings its hub, sends webmentions or syncs posts to an AT Protocol server. Visitors of a private site also stop getting uploaded files (photos, audio, avatars) from their addresses. Syndication, webhooks and follows that people set up themselves are not changed. The followers are kept, and are sent posts again if you make the site public.
* **Invitations made before the upgrade read as expired.** An invitation now works once, for 14 days (`invitation_lifetime_days` changes that), and one made before this version counts its 14 days from the day it was made, so an older invitation shows as "Expired" on the Users page and its link is refused until an administrator presses "Send again", which renews it with a new code and mails it.
* **Deleting an account now deletes what it owns, for good.** Deleting a member on the Users page used to remove the account and leave their posts; it now removes every post, draft, file and the avatar as well, and this cannot be undone (export first if you want a copy). Static pages, access groups and invitations stay. The account is closed at once and the removal can take a while on a large account; the Users page shows what remains. The username is kept back, so nobody can take it, until you release it on the Users page.
* **The home page content choice is a plugin now.** Idno's home page lists every kind of post. Choosing which types it lists (Admin, Homepage) moved to the bundled "Homepage content" plugin. If your 1.x or MongoDB site had made that choice, the plugin is switched on for you as part of the upgrade (once), and your choice is kept. If you would rather list every type, switch the plugin off under Admin, Plugins: it stays off, and the home page lists everything. If your site never chose, the plugin is off; switch it on under Plugins whenever you like. A site that lists its plugins in `config.ini` (`plugins[]`) must add `HomepageTypes` there, because that list replaces the one stored in the database. A plugin your `config.ini` turns off (`antiplugins`) is never loaded. A site already running a pre-release build of this version is not switched on automatically: enable the plugin under Plugins.
* **StandardSiteSync is called Atmosphere, and members connect again.** A site that had the StandardSiteSync plugin on has Atmosphere on, with the site-wide switch as the administrator left it, and every post keeps its link to its record. The plugin's addresses changed (`/admin/atmosphere/` and `/account/settings/atmosphere/`), and because the plugin proves who it is with the address of its client metadata, which is new, each member who had connected an account opens **Account settings**, **Atmosphere**, chooses **Disconnect** and connects again; "Sync all my posts" then sends anything saved in between. Posts that were waiting to be synced when you upgraded are not sent: use "Sync all my posts" for them. If your `config.ini` lists `StandardSiteSync` in `antiplugins`, `alwaysplugins` or `plugins`, it means Atmosphere now; a setting you fixed there as `standardsitesync_enabled` still counts and is shown as fixed, and `atmosphere_enabled` is the name to use from now on. Jobs that were queued under the old name are dropped, and an `antiplugins` entry under the old name still keeps the plugin off. Bookmarks, check-ins, events, RSVPs and static pages are no longer written to a member's account; a record an earlier version wrote for one is removed the next time that post is saved.
* **Moderation records and portfolios come with you.** If your 1.x site used the Moderation or Portfolios plugin, its reports, cases, log and portfolios are kept. The upgrade keeps the list of plugins your site had on, so a plugin that was on in 1.x stays on and one that was off stays off (Portfolios is on by default only for a new site): switch Moderation or Portfolios on from the Plugins page of the administration if it was off. Cases made before the upgrade can be reopened, restored or banned like new ones, and a portfolio lists its posts as before. A post that was deleted drops out of its portfolio's page. A report about a comment whose author could not be matched to one member can still be dismissed or removed, but the author cannot be banned from it.
* **Videos show once the Video plugin is on.** The Video plugin is not on for a new site, and an upgraded site has it on only if it was on in 1.x. Videos that were saved are kept, and are drawn again as soon as you switch it on from the Plugins page.
* **Two stored settings are read more strictly.** A stored `items_per_page` above 100 is read as 100, and a stored WebSub `hub` that is not a plain `http://` or `https://` address is no longer advertised or pinged; the site settings page now keeps both within those rules.
* **The old default WebSub hub is cleared.** 1.x filled in `https://withknown.superfeedr.com/` as every site's hub. If your settings still hold exactly that address, the upgrade leaves the hub empty, and the site no longer tells that service about new posts. A hub you chose yourself is kept. To use a hub, set one on the Site settings page.
* **Apps signing in during the upgrade must ask again.** If someone was approving an IndieAuth sign-in (a Micropub app, say) in the ten minutes before the upgrade, the app's code is no longer recognized: they approve it again. Apps that are already signed in keep working; on a site with many members, the first time such a token is presented after the upgrade Idno indexes the earlier tokens, and an app that presents one while that runs is refused once and works on its next request.

## If the upgrade stops

The upgrade page says why it stopped, in one of the messages below. It never shows the technical
details to visitors: those are in the server's error log, and `php bin/console idno:upgrade --status`
prints them (on a `Detail:` line). After you have dealt with the cause, load the page again (or run
`php bin/console idno:upgrade`): the upgrade carries on from where it stopped.

* **"The upgrade stopped. The details are in the server's error log, and php bin/console idno:upgrade
  --status shows them."** Something failed that may involve your content or the server's settings.
  Common causes, each named in the details: a record too large for the memory PHP may use (raise
  `memory_limit`), a record too large for one database statement (raise the database server's
  `max_allowed_packet`), or a database error.
* **"This site's database is from a version of Idno older than 1.6.4 ..."** Upgrade the site to
  Idno 1.6.4 first and load it once in a browser, then install this version again. Nothing was
  changed.
* **"Idno needs MySQL 8.0 or later, or MariaDB 10.6 or later. This database server is ..."** The
  database server is too old. Upgrade it, or move the database to one that is new enough, then load
  the page again. Nothing was changed.
* **"The database cannot be reached right now. The upgrade carries on once it can be."** The
  database server is down or refusing connections (too many at once, for example). It usually passes
  by itself; if it does not, check the server and the settings in `configuration/config.ini`.
* **"The tables of an Idno 1.x site exist under their renamed names ... but no upgrade is on
  record."** The renamed `legacy_` tables are there but the new tables that record the upgrade are
  not (someone deleted them to start again, for example). Nothing was changed. To upgrade that site,
  rename the tables back with the statement under "Undoing the upgrade", then load the page again. To
  set up a new, empty site instead, remove the `legacy_` tables.
* **"This database holds a site already upgraded to this version of Idno and, again, the tables of
  an Idno 1.x site ..."** The upgrade finished once, and then the tables `entities`,
  `entities_metadata` and `entities_search` came back: the upgrade was undone (the tables renamed
  back), or a backup of the 1.x database was restored into the same database. Idno will not choose
  for you, because opening the upgraded site would hide everything written to the 1.x site since,
  and nothing was changed. Choose one:
    * **to upgrade the 1.x site again** (the usual case after going back to 1.x for a while): remove
      ALL the tables whose names begin with `idno_`, then load the page again. If you miss one that
      holds rows, the upgrade does not start and says which (the message "The 1.x tables cannot be
      copied: ... already hold data"); remove it too. The upgrade starts afresh
      from the 1.x tables. **Back up the database first**: removing the `idno_` tables throws away
      everything written to the upgraded site since its upgrade (posts, comments, likes, users'
      changes, settings). If the earlier upgrade's `legacy_` tables are still there as well (you
      restored a backup of the 1.x tables rather than renaming the `legacy_` ones back), the new
      upgrade does not start, because the `legacy_` names the 1.x tables would be renamed to are
      taken (the message "The 1.x tables cannot be renamed"; nothing is copied). Those `legacy_` tables are the earlier
      upgrade's copy of the old site. Once you are sure the restored 1.x tables are the data you want,
      move the old `legacy_` set out of the way with your database tool, for example by renaming it
      (`RENAME TABLE legacy_entities TO earlier_entities, legacy_entities_metadata TO
      earlier_entities_metadata, ...`, one pair for each `legacy_` table there) or by deleting it. The
      admin page cannot do this (the site is closed), and `php bin/console idno:upgrade --drop-legacy`
      refuses too: it deletes nothing while both copies are there, and, once the `idno_` tables are
      gone, nothing while no finished upgrade is on record;
    * **to keep the upgraded site** (the 1.x tables are an old copy you do not need): remove the 1.x
      tables, or rename them out of the way, then load the page again.

    Until you do, neither the site nor `idno:upgrade --drop-legacy` deletes anything.
* **"The upgrade renamed this site's 1.x tables legacy_<name> and was checking its copy against them,
  but ... exist under the old names again"** An old Idno process created tables with the old names
  after the upgrade had renamed the originals. The `legacy_` tables are your site's original data:
  keep them. Stop every process of the old Idno version, then remove the newly created tables named in
  the message (the ones *without* the prefix), and load the page again. Nothing was changed.
* **"Some 1.x tables are renamed (...) and some are not (...)"**, **"The 1.x tables are renamed
  (...) but the copy had not finished"**, **"The upgrade's progress rows are inconsistent"**:
  something other than the upgrade changed the tables while it ran. Most often an old Idno process
  is still running and has created tables with the old names again. Stop every old process. Tables
  under the old names that appeared after the rename are new (the upgrade had renamed the originals):
  check that they hold nothing you need and remove them, never the `legacy_` ones, which hold your
  1.x site. **But if you, or anyone else, renamed tables by hand**, the tables under the old names
  may be the real 1.x tables: compare the row counts of both sets (a new, empty table holds few or no
  rows), and if you are not sure, restore your backup and start again.
* **"The upgrade began with 1.x tables that are no longer there: ..."** Tables the upgrade was
  reading have been deleted or renamed by something else. Restore them (from your backup if need be)
  under the names given; the upgrade then goes on.
* **"The upgrade began without the 1.x table ..., but ... exists now"**: an old Idno process created
  a table during the upgrade. Stop every old process, check the table named in the message and move
  or remove it; the upgrade then goes on.
* **"The 1.x tables cannot be copied: ... already hold data, but no upgrade is on record."** The
  upgrade was about to start copying, and some of the new tables (`idno_entities`, `idno_reader`,
  `idno_site`, `idno_settings`, `idno_upgrade_rejects`, `idno_upgrade_unresolved`) already hold rows. Nothing was changed, and
  the upgrade does not start while they do: copying beside them would keep their older rows instead of
  your 1.x rows wherever the two share a record. Two usual causes:
    * the rows are left over from an earlier upgrade attempt you do not want (you removed its `idno_`
      tables by hand and missed one): back up the database, then remove ALL the tables whose names
      begin with `idno_`, not only the ones named, and load the page again;
    * the database belongs to a site you use on this version, and the 1.x tables were restored into
      it: they must not be in this database. Move the 1.x tables to a database of their own (and
      upgrade that one), or remove them.
* **"The 1.x tables cannot be renamed: X and legacy_X both exist."** The upgrade found a `legacy_`
  table it did not make, either before it started copying (then nothing at all was copied) or when
  it was about to rename the old tables. The tables without the prefix hold your site and are what
  the upgrade is copying. Examine both before moving anything: find out what made the `legacy_` table
  and what it holds (an earlier attempt, a backup someone loaded, another application). Only once you
  are sure it is not your site's data, move it out of this database or rename it; the upgrade then
  goes on. (When tables reappear after the upgrade has renamed the originals, you see the previous
  message instead.)
* Only from `idno:upgrade`: **"Another process has been upgrading the database for 60 seconds ..."**
  (the upgrade page is open in a browser, or another `idno:upgrade` runs: let it finish, or close the
  page, then run the command again) and **"The upgrade made no progress in 5 steps in a row."** (run
  `--status` and look at the error log).

### Files in a bucket

If your 1.x site keeps its files in an S3-compatible bucket, the upgrade reads them where they are and moves nothing. Your access key and secret were once saved in the database; the upgrade removes them there. Put `aws_key` and `aws_secret` in `config.ini` or the environment (`IDNO_AWS_KEY`, `IDNO_AWS_SECRET`) if they are not there already: the upgrade tells you when it removed them and they are missing. A site set up with the old `IDNO_AWS_S3_*` or `CLOUDCUBE_*` variables keeps working as it is. The key needs the rights listed in [Keeping files in object storage](object_storage.md#what-you-need). If the bucket cannot be reached, the upgrade stops and says why; fix the setting and run it again, or use `--without-files`.

## Undoing the upgrade

**Before the upgrade has finished** (the site has not opened yet), restoring the Idno 1.x files is
enough while your old tables still have their own names. If the page had already shown "Checking the
copy against the old tables", the tables have been renamed: rename them back first (below).

**Renaming the old tables back.** Run this statement with your database tool (phpMyAdmin's SQL tab,
for example), then restore the Idno 1.x files:

```sql
RENAME TABLE
    legacy_entities TO entities,
    legacy_entities_metadata TO entities_metadata,
    legacy_entities_search TO entities_search,
    legacy_reader TO reader,
    legacy_reader_metadata TO reader_metadata,
    legacy_reader_search TO reader_search,
    legacy_site TO site,
    legacy_site_metadata TO site_metadata,
    legacy_site_search TO site_search,
    legacy_config TO config,
    legacy_config_metadata TO config_metadata,
    legacy_config_search TO config_search,
    legacy_versions TO versions,
    legacy_session TO session;
```

The statement renames all of them or none. It fails, changing nothing, if one of the `legacy_` tables
does not exist (leave that line out) or if a table with the old name exists already (an old Idno
process may have created it: check that it holds nothing you need and remove it first). Once the 1.x
tables are back, the new version of Idno no longer opens the site (it shows a message saying both
copies are there) until you either go back to 1.x or remove one of the two sets.

**After you have used the upgraded site**, posts, comments and other changes made since the upgrade
are only in the new tables: going back to the old tables loses them. Restoring your backup loses them
too.

**Upgrading again later.** If you went back to Idno 1.x and want to upgrade again, first delete ALL
the new tables, whose names begin with `idno_` (or restore the backup you made before the first
upgrade). If you miss `idno_entities`, `idno_reader`, `idno_site`, `idno_settings`, `idno_upgrade_rejects` or `idno_upgrade_unresolved` and
it holds rows, the new upgrade does not start: it stops with "The 1.x tables cannot be copied: ... already hold
data" and names the table, and changes nothing. A missed table of any other name is not checked, so the new
version may find both a finished upgrade and your 1.x tables: it then stops with the message "This database holds
a site already upgraded to this version of Idno and, again, the tables of an Idno 1.x site ..." instead of
opening the old copy (see "If the upgrade stops").
If you went back before the upgrade had finished, delete all the `idno_` tables too: otherwise the
upgrade carries on from where it stopped and misses changes made in 1.x to rows it had already copied.

Once the `legacy_` tables are deleted, the upgrade can only be undone from your backup.

## Moving a MongoDB site

`php bin/console idno:import:mongo` copies a MongoDB site (its records and the files it keeps in
GridFS) into a new MySQL, MariaDB or SQLite database and the upload directory. It reads MongoDB with
the PHP extension `mongodb` alone (`pecl install mongodb`); the `mongodb/mongodb` library is not
needed. Your MongoDB database is only read: nothing in it is changed. The MongoDB server must be version 3.6 or later: that is the oldest the `mongodb` extension talks to. To move the data of an older server, dump it (`mongodump`) and restore it (`mongorestore`) into a newer `mongod` first, and run the import against that one.

1. **Stop every process of the site** (the web server's PHP, the queue and cron services of the old version): the import
   must see a database nobody writes to. If it finds the counts changed while it ran, it stops.
2. **Make a new, empty database** (MySQL 8.0 or later, MariaDB 10.6 or later), and a user that can
   create tables in it. For SQLite, choose where the database file will be (not on a network
   filesystem); the file must not exist yet, or be empty. The import refuses a database that holds
   any table at all.
3. **Keep `config.ini` as it is** until the import has finished: the import reads the MongoDB settings from it (`dbstring`,
   `dbname`, `dbuser`, `dbpass`, `dbauthsrc`), and the upload directory (`uploadpath`). Give other
   ones with `--source-uri`, `--source-db` and `--upload-path`.
4. **Run the import**:

        php bin/console idno:import:mongo --target=mysql://user@host/newdatabase

    With a user and no password in the URL, it asks for the password (hidden). You can also put the
    password in the URL (percent-encode `@`, `:`, `/` and `%` in it), or give the whole URL in the
    environment variable `IMPORT_TARGET_URL` instead of `--target`. For SQLite:
    `--target=sqlite:///data/idno.sqlite` (relative to Idno's directory) or
    `--target=sqlite:////var/lib/idno/idno.sqlite` (absolute). The files go into the upload directory,
    under the directory named after your site (its `file_path_host`, or its host less `www.`); give
    another with `--file-host`. The upload directory must be the new site's own: not one that another site is serving from, because the import writes the files and their marks into it. The import never prints the database password.

    For an SQLite target, the file's name must end in `.sqlite`, in lower case (the web server
    configurations refuse to serve that suffix; the import refuses any other name before it connects,
    and so does the site itself). The import runs as you, so the database file, its directory and the files SQLite
    and the upgrade create beside it (`-wal`, `-shm` and `.upgrade.lock`) are yours, and the web server
    cannot write to them: give them to the web server's user (or make them writable for it), for
    example `chown -R www-data data/`, and run `idno:upgrade` and other console commands on the site as
    that user. The import prints the same reminder when it finishes.
5. **Only once the command has finished with "The import is complete." (exit status 0), put the
   printed lines in `config.ini`**, in place of the MongoDB settings: `database`, `dbname`,
   `dbhost`, `dbuser`, `dbpass` (where it prints `<the password you gave>`, write the password),
   `filesystem = "local"`, `uploadpath` and, only when you gave `--file-host`, `file_path_host`
   (without it, the directory of the files is the one your site's configuration already names, which
   stays in `config.ini` or in the imported settings).
6. **Run `php bin/console idno:upgrade`**, then start the site again. Users log in again (sessions are
   not carried over).

What it carries over: the records of `entities`, `reader` and `site`, the site's configuration (the
`config` document your site loaded, as MongoDB itself answers the query the site made; any other
`config` document is not used, and if the one the site loaded cannot be the settings the import stops
and says why), and every GridFS file, with its
metadata, under its own id, so every link to a file keeps working. Each file's size, and its bytes,
are checked once copied. Other collections are listed at the end and not copied: Idno 2 does not read
them (sessions, for example).

Every link between records is turned into a record id, as the upgrade of a 1.x site does it: a post's
owner and audience, a group's members, who a member follows, and which post each file belongs to
(a file keeps its post's address too). A link that names no record is left as it was and listed at
the end of the import (the table `idno_upgrade_unresolved` has the whole list); look at those after the
import, as you would after an upgrade. When your settings name no folder for the files, the import
stores the one it used as `file_path_host`.

Records read as any record the site saves itself does: a record that had no `siteid` reads
`siteid: null`, and an empty `owner` (the MongoDB backend returned `false` for a user's) reads `''`.

**Rejects.** A record that cannot be kept is not copied, and the import goes on: a record without a
`uuid` or `_id`, one holding a value with no place in the new database (binary data, a regular
expression, ...), one too deeply nested for the database, a second record with a `uuid` another record
has (the database compares them ignoring case, and on MySQL and MariaDB accents too: of the two, the
one created first is kept), or an older configuration. Each is a row of the table
`idno_upgrade_rejects` of the new database, with the record exactly as MongoDB held it (Extended
JSON, in `contents`) and why (`reason`); the import prints each one and how many there were.

**If the import stops** (it says why: a database it cannot reach, a target that is not empty, a file
whose bytes do not check, ...; this includes the step that turns links into ids), nothing is lost: MongoDB is unchanged, and the import never asks you
to change it. If a GridFS file is broken (a chunk missing or stored twice), back the MongoDB database
up (`mongodump`) before you remove or repair that file. The new database is then incomplete, and the
import says so: **never point a site at it**. The import holds the last schema step back until
everything is in, so `idno:upgrade --status` shows a migration pending, but that does not keep a site
closed: a site whose `config.ini` named an incomplete database would show its upgrade page, finish
that step itself and open with part of your content, and with its links still addresses and its files unmarked, which means a private photo is served to anyone who has its address. **The import does not clean up after itself:** a
failed import leaves its target as it was when it stopped, and you must drop it by hand (the database
of a MySQL or MariaDB target, the file and its `-wal` and `-shm` files for SQLite), make a new, empty
one, and run the import again. Files already copied into the upload directory are checked and kept,
not copied again; a file that did not copy correctly is not left there.

### Old photos that show no picture

Some sites that ran on MongoDB have older photo posts that show only a small picture, or none. A release in 2017 saved those posts again without
the link to their picture; the pictures themselves are still among your files. Once the import has finished and the site runs on Idno 2.0, you can
put the links back:

    php bin/console idno:photos:repair-attachments --dry-run
    php bin/console idno:photos:repair-attachments

The first line only counts; the second makes the change. Each post gets back the picture that was uploaded just before its first thumbnail, when
exactly that file is still there and nothing else on the site uses it. A post whose picture cannot be told for certain is left as it is and
listed, so nothing is guessed. Back up the database first, and run it as often as you like: a post that has its picture is not touched again.

## Other changes in 2.0

Idno sets PHP's session cache limiter to `nocache` itself, before it starts the session, so every page is sent with `Expires` in the past, `Cache-Control: no-store, no-cache, must-revalidate` and `Pragma: no-cache` whatever your php.ini says. A site that relied on a custom `session.cache_limiter` (`public`, `private` or none) no longer gets it.

A reply is now a status update with an address it replies to. Your stored replies are kept and show up among each member's status updates, on their profile too, and "Replies" is no longer a separate type to choose on the home page settings (a choice of it lists status updates).

Upgrades normally need no cache clearing, because the compiled cache is keyed by the code it was built from (and by the installation's directory). Deleting everything under `var/cache/` is always safe, and is the fix if the site reports a container error after a deploy. It signs nobody out: sessions are not kept there.

!!! warning "Opcache with `opcache.validate_timestamps=0`"
    If your server runs PHP's opcache with `opcache.validate_timestamps=0` (common in production, and set by the bundled Docker image), restart PHP (PHP-FPM, or your web server if it runs PHP) or reset opcache immediately after replacing the files. Until you do, PHP keeps running the old code, and a request in that window can build the new compiled cache from it. If the site reports a container error after a deploy, delete everything under `var/cache/` and restart PHP again. Nobody is signed out by it.

If no `config.ini` exists in your `configuration` directory (or your installation directory) and no environment variable names a database, Idno shows its installer at every address: see [the installation instructions](instructions.md). Because your site's data is there, it asks for the code it has written to `configuration/install-code` on the server before it sets anything up, whatever database you choose (so that only someone who can reach the server's files can set up a site there, or take yours over and set its address); if you point it at the database your site already uses, it also asks you to confirm using it; nothing in the database is replaced, and the upgrade described above then runs. Restoring your `configuration/config.ini`, or `php bin/console idno:install --use-existing`, needs no code.

### Installation and the first account

* **The installer is part of Idno itself.** The `/warmup/` pages and `warmup/CLI/CLIInstaller.php` are gone: the web installer is what an unconfigured site shows at `/`, and the command line installer is `php bin/console idno:install` (see [Command line installation](cliinstaller.md)). `makeconfig`, `generate-manifest` and `check-requirements` have no successor: `idno:install` takes a manifest, and checks the server itself. Scripts that called the old installer must be changed.
* **Registering never makes an administrator.** The first administrator is created by the last step of the installation, which only the browser that installed the site can reach, or by `php bin/console idno:admin:create`. A site with no account at all shows "This site is being set up" and lets nobody register.
* **A site configured by environment variables alone is installed.** If the environment names a database (`IDNO_DATABASE`, `IDNO_DATABASE_URL`), no configuration file is needed and the installer is not offered.
* **The installers write the site's address.** New installations have `url` in `config.ini`; add it to an older one if you use the queue (see above).
* **The onboarding pages are gone**: `/begin/`, `/begin/register`, `/begin/profile`, `/begin/connect` and `/begin/publish`, their images (`gfx/onboarding/`) and style sheet (`css/idno-simple*.css`). After the account is created the administrator lands on `/admin/welcome/`.

!!! warning "MongoDB Users"
    Idno 2.0 does not run on MongoDB: see "Moving a MongoDB site" above. A site whose `config.ini` still says `database = 'mongo'` (or `mongodb`, or the old class name `Idno\Data\Mongo`) is held closed, and the installers refuse it.

!!! warning "var/ must be writable by the web server"
    Idno 2.0 keeps its compiled cache in `var/cache/`, so the web server's user must be able to write to `var/` (or set the `IDNO_CACHE_DIR` environment variable to a directory it can write to). If it cannot, Idno uses a private directory under the system's temporary directory instead, which works but is rebuilt whenever that directory is cleared; if no location is usable, the site shows an error asking you to set `IDNO_CACHE_DIR`. Idno's log messages still go to PHP's error log, as before. The only other thing written under `var/` is `var/sessions/`, where a site whose sessions are PHP files (every SQLite site) keeps them when PHP names no session directory of its own: set `IDNO_SESSION_DIR` (or `session_path` in `config.ini`) to put them elsewhere. A site whose sessions are PHP files and whose PHP names no session directory gets that private directory, so its members are signed out once by the upgrade; set `IDNO_SESSION_DIR` (an absolute path) or `session_path` in `config.ini` to choose the place. If `var/sessions` belongs to another user, the log says so: run `chown -R <web user> var/sessions`.

!!! warning "Block web access to the new and private directories and scripts"
    These must never be served or run over the web: `var/` (the compiled cache), `config/` (the kernel configuration), `bin/` (the command line), `Tests/`, `docs/`, `frontend/` (the Idno 2026 front-end sources), `data/` (where an SQLite database lives), `configuration/` (the site's settings), `Uploads/` (uploaded files: see "Uploaded files must not be served" below), `warmup/CLI/`, the command-line scripts `idno.php` and `known.php`, and any PHP file under `vendor/` (the scripts and style sheets there are still served); and any file ending in `.sqlite`, `.sqlite-wal`, `.sqlite-shm`, `.upgrade.lock`, `.ini`, `.yml`, `.bak`, `.dist` or `.known`, and `composer.json`, `composer.lock`, `package.json` and `Gruntfile.js`, wherever they are. The command-line scripts also refuse to run under a web server, but do not rely on that alone. The bundled `.htaccess` file and the sample configs in `warmup/webserver-configs/` already deny them, case-insensitively.

    * **Your own `.htaccess`**: add `RewriteRule ^(var|config|bin|Tests|docs|data|frontend|configuration|Uploads|warmup/CLI)(/|$) - [F,NC]` `RewriteRule ^(idno|known)\.php(/|$) - [F,NC]` and `RewriteRule ^vendor/.*\.php$ - [F,NC]` before the front-controller rewrite, and `<Files>` blocks that deny access to the file endings and names below (as the bundled `.htaccess` does).
    * **nginx**: before your static-file and `.php` locations, add `location ~* ^/((var|config|bin|tests|docs|data|frontend|configuration|uploads|warmup/cli)(/|$)|(idno|known)\.php(/|$)) { deny all; }` and `location ~* ^/vendor/.*\.php$ { deny all; }` (regex locations are tried in order, so they must come first), `location ~* \.(sqlite|sqlite-wal|sqlite-shm|upgrade\.lock|known)$ { deny all; }`, `location ~* /Gruntfile\.js$ { deny all; }`, `location ~* \.(xml|ini|json|lock|bak|yml|dist)$ { deny all; }` after your static-file location (so a sitemap or feed is still served), plus `location = /idno.php { deny all; }`, `location = /known.php { deny all; }` and `location ^~ /var/ { deny all; }` (and the same `^~` form for `/config/`, `/bin/`, `/Tests/`, `/docs/`, `/data/`, `/configuration/`, `/Uploads/`, `/uploads/`, `/frontend/` and `/warmup/CLI/`). See `warmup/webserver-configs/nginx.conf`.
    * **Caddy**: `@denied path_regexp denied (?i)^/((var|config|bin|tests|docs|data|frontend|warmup/cli|configuration|uploads|\.git|\.github)(/|$)|(idno|known)\.php(/|$)|vendor/.*\.php$)` followed by `respond @denied 403`, and `@denied_files path_regexp denied_files (?i)(\.(sqlite|sqlite-wal|sqlite-shm|upgrade\.lock|ini|yml|bak|dist|known)|/(composer\.(json|lock)|package\.json|Gruntfile\.js))$` followed by `respond @denied_files 403`. See `docker/caddy/Caddyfile`.

!!! danger "Uploaded files must not be served"
    Idno serves every uploaded file through its own file page, which applies the access rules of the post it belongs to, keeps the administrators-only files (the site archive, an import waiting to run) to administrators, and never hands out the `.data` file beside it. If the web server hands out the upload folder directly, anyone who has a file's address reads it without any of that. The installer always puts uploads in `Uploads/` inside Idno's folder, which is inside the web server's document root.

    * **The shipped configurations refuse it** in any letter case: the bundled `.htaccess` and `warmup/webserver-configs/htaccess*.dist` (`Uploads` in the `[F,NC]` rule above), `nginx.conf` (`uploads` in the `~*` location, and `location ^~ /Uploads/ { deny all; }`), the Caddyfile (`uploads` in `@denied`). On Apache the folder also refuses everything itself: `Uploads/.htaccess` holds `Require all denied` (the installers write it if it is missing). An nginx configuration written before this release did not refuse it: add the two rules above.
    * **An upload path of your own inside the document root** (for example `uploadpath = '/var/www/html/files/'`) needs a rule of its own: on Apache a `.htaccess` holding `Require all denied` in that folder (with `AllowOverride` on) or `RewriteRule ^files(/|$) - [F,NC]` before the front-controller rewrite; on nginx `location ^~ /files/ { deny all; }` and the name in the `~*` location; on Caddy the name in `@denied`. Better still, keep uploads outside the document root.
    * **Check it**: ask for `https://your.domain/Uploads/readme.txt` (or a file in your own upload folder). The answer must be `403 Forbidden` (or `404`), never the file. The web installer asks the same question on its first page and will not go on while the file is served.

!!! warning "Upgrading by overwriting files leaves removed files behind"
    Copying the new release over the old one does not delete files that 2.0 removed. Delete these yourself:

    * the directory `Themes/Twenty26` (Idno 2026 is built in now; its sources are in `frontend/`);
    * the retired theme directories `Themes/Black`, `Themes/Cherwell`, `Themes/ElkinsPark`, `Themes/Fauvists`, `Themes/Green`, `Themes/Kandinsky`, `Themes/MarketStreet` and `Themes/Solo`. Idno never loads a retired theme (a site set to one gets Idno 2026), but leftover directories still appear in the admin theme list until you delete them;
    * `Idno/Core/Hub.php` and the `Idno/Pages/Hub/` directory;
    * `Idno/Data/MySQL.php`, `Idno/Data/AbstractSQL.php` and `Idno/Data/Mongo.php`, and `Idno/Files/MongoDBFileSystem.php` and `Idno/Files/MongoDBFile.php` (a database class of your own in `Idno/Data/` still works);
    * `Idno/Core/AsynchronousQueue.php`, `Idno/Core/SynchronousQueue.php`, the directory `Idno/Pages/Service/Queues/` and the directory `ConsolePlugins/EventQueueService/` (a leftover `ConsolePlugins/EventQueueService/` would register a second `service-event-queue` command, which the new one replaces);
    * the directory `warmup/schemas/` (the installers no longer load SQL files: the database is set up by the upgrade page or `idno:upgrade`);
    * `warmup/index.php`, `warmup/WebInstaller.php` and the directories `warmup/templates/` and `warmup/CLI/` (the old installers; the shipped web server rules still refuse `warmup/CLI/`, for a site that has not deleted it), `Idno/Core/Installer.php`, the directory `Idno/Pages/Onboarding/`, `gfx/onboarding/` and `css/idno-simple.css` and `css/idno-simple.min.css`;
    * any `hosts/` directory (it is no longer read).

### Settings that changed

* **`force_ssl` is gone.** It had no effect in 2.0, and `ignore_ssl_gatekeeper` with it. If your site relied on it, set `url` to the site's `https://` address and make the web server or reverse proxy redirect http to https.

* **`trusted_proxies`: set it if the site is behind a reverse proxy.** In `config.ini` (`trusted_proxies[] = '10.0.0.0/8'`) or `IDNO_TRUSTED_PROXIES` (comma-separated); see the [configuration reference](config.md#behind-a-proxy-and-moving). The proxy must overwrite `X-Forwarded-Proto` rather than append to what the client sent. A site that sets nothing behaves as before. An entry that is not an address or range stops the WHOLE site until it is fixed: visitors get a generic error page and every console command exits 1; the message naming the entry is in the error log.

* **Mail is written in the site's language.** A mail used to be written in the language of the browser of whoever caused it. It is now always in the site's language: the one an administrator chooses in the Site Settings, or `language` in `configuration/config.ini` (`language = 'fr_FR'`) or `IDNO_LANGUAGE`, else English. Links in a mail are built from the site's `url` (see "Afterwards"). See "A language set in the configuration now applies to every page", below.

* **MySQL sites:** every `database` setting that worked before still works (`MySQL`, `mysql`, `beanstalk-mysql`, and any other value that is not a database class, which has always meant MySQL), and a `sessions_storage = Idno\Data\MySQL` setting keeps your sessions in the database (now its `idno_sessions` table). Sessions are not carried over: users log in again after the upgrade.
* **MongoDB sites do not start.** MongoDB is no longer a database Idno runs on; move the site with `php bin/console idno:import:mongo` (see "Moving a MongoDB site"). The upload directory then holds the files GridFS kept, and the site's users log in again (sessions are not carried over).

* **A webmention is accepted only for an address on the site's own host.** The webmention endpoint used to look only at the path of the address that was mentioned, so a webmention to `https://old-domain.example/2024/a-post` reached the post at `/2024/a-post` whatever the host name. The rule for what counts as an address of the site (`Idno\Http\Webmention\WebmentionTargets`; the endpoint applies it) is strict: the target must be an `http` or `https` address on exactly the host of the site's `url` setting, on the site's port (or the default port of the scheme), under the site's directory if it is installed in one. A webmention whose target names another host than the site's configured one is refused with `target_not_found`, a `www.` alias (or the bare name of a `www.` site) and a former domain included, and so is an address with no host. There is no setting that lists other hosts: if your site moved to a new domain, mentions of its old addresses are not accepted, and neither are those of an alias; send visitors of the old name to the new one so that new links name the new one. Why: a webmention is a claim about a link to one of your pages, and a page of yours is the address your site gives it; an address on another host is not. A site with no `url` setting (an older hand-written configuration) matches the host it detects for itself, which can follow the request, and logs one warning: set `url`. A mention to an address whose page takes no mentions (a feed, a tag page, an edit page) is also answered `target_not_found`, before the sender's page is fetched.
* **Outbound requests are made by Symfony's HTTP client.** No Idno or bundled plugin code calls curl directly any more. A remote server whose certificate does not verify is no longer talked to, requests have time and size limits, URLs that members type are refused on private networks, and the `cookie_jar` setting does nothing. `proxy_string`, `proxy_type`, `disable_ssl_verify` and `http_allow_private` are read from `config.ini` or the environment only, and the first three still work. **A site on a private network** (an intranet, a single-user install, split-horizon DNS, a development site) loses webmentions to its own posts, feeds, sharing and hub discovery under the refusal of private addresses. List the addresses it may reach in `config.ini` (`http_allow_private[] = "192.168.1.0/24"`) or in `IDNO_HTTP_ALLOW_PRIVATE="192.168.1.0/24,fd00::/8"` (IPv4 or IPv6 ranges; the single entry `*` turns the refusal off). An entry that is not an address or range stops the site until it is fixed. Micropub downloads of a photo, audio or video by URL are cut off after 10 seconds without data or 60 in all, and refused above `webservice_max_download` (10 MB): raise it if your clients send larger files by URL.

* **The session cookie is `SameSite=Lax`.** A browser no longer sends it with a cross-site POST. The `P3P` header is no longer sent, and `Session::validate()` and its `X-IDNO-DEBUG: Tilt!` header are gone (a subclass override of `validate()` is no longer called).
* **`session_hash_function` is ignored.** PHP has ignored `session.hash_function` since 7.1; the setting is read and dropped, and no longer has a default.
* **Micropub `GET` needs a token.** `micropub/endpoint?q=config` and `q=syndicate-to` (the two queries the endpoint has) answer 401 `unauthorized` unless the request carries an access token or an API signature, as a `POST` always has; a logged-in browser's session cookie is not enough. An anonymous `GET` of the endpoint answers 401 `unauthorized` where it answered 403 `forbidden`.

### A language set in the configuration now applies to every page

Idno 2.0 comes with nine translations (Kiswahili, Español, Français, Deutsch, Nederlands, 日本語, 한국어, Bahasa Melayu and 简体中文), and an administrator can choose the site's language in the Site Settings: see [Choosing your site's language](site-language.md). What you may see after the upgrade:

* **`language` in `config.ini` (or `IDNO_LANGUAGE`) now sets the language of everything.** Earlier versions did not use it. Now it is the language of every page, every feed, every JSON answer and what the site sends to other servers, for every visitor, whatever their browser asks for. If your site sets it and you want each visitor's browser to choose again, remove the line (or the variable) and, if the Site Settings page still shows a language, choose "Each visitor's own language" there and save. No save stores a language that `config.ini` or the environment sets, so removing the line takes the language away. If the site keeps its language after you remove it, a language was stored earlier by choosing it in the Site Settings: choose "Each visitor's own language" there and save.
* **`lang` is no longer read.** It only set the `lang` attribute of the page, and nothing set it by default. The attribute is now the language the page is shown in (`en`, `sw-KE`, ...). To set the language, use `language`.
* **Pages may appear in a visitor's language where they were English.** A site with no language set shows each visitor the first language in their browser's list that Idno has translated, or English when there is none or English comes first. To keep the whole site in English, choose English in the Site Settings (or set `language = 'en_US'`).
* **Your own translation of a language Idno ships now loses to Idno's.** If your site added a catalog for one of the nine languages (a `languages/fr_FR/LC_MESSAGES/idno.mo`, say), Idno reads its own `.po` file first and ignores a `.mo` beside it; a catalog for another region of the same language (`fr_CA`) is still read first for visitors who ask for that region. Compare yours with Idno's: if a sentence of yours is better, send it to us so every site gets it, and if you need wording of your own, edit Idno's `.po` file and keep a copy, because an upgrade replaces it.
* **A core catalog called `known.mo` is no longer read.** Earlier versions called the file of Idno's own sentences `known` (`languages/<locale>/LC_MESSAGES/known.mo`); it is `idno` now. If your site has a catalog of its own for a language Idno does not ship (anything but Kiswahili, Español, Français, Deutsch, Nederlands, 日本語, 한국어, Bahasa Melayu and 简体中文), rename the file to `idno.mo` (or `idno.po`), in the same folder, and it is read again. For one of those nine languages Idno reads its own `idno.po` and ignores an `idno.mo` beside it, so a changed sentence has to be changed in that `idno.po` (and again after each upgrade, which replaces the file) or sent to the project so that it ships.
* **Install PHP's `intl` extension to have dates in the site's language.** Without it every date is written in English. Nothing breaks; the Site Settings page says so under the language field. See [System requirements](requirements.md).
* **A content type's address is the same in every language.** `/content/<type>/` is built from the English name, and an address that was made in another language (a link shared from a French page, say) still leads to the type. One thing changes: if an administrator saved the home page settings while the page was shown in French, the saved choice (for the Event plugin, `evenements`) used to apply only to French visitors and now applies to every visitor; saving the home page settings again stores the English address. A WebSub subscription made to a French topic address stops receiving pings for that address, because pings go to the English one.

### What you and your members may notice

* **Plugins that extend a page class that is gone stop the site.** Core's pages are controllers now, and the classes of the pages they replaced are deleted (the feed, search and tag pages, the shortlink, annotation, webmention, file, profile, drafts, login, registration and password pages, everything under `/admin/` and `/account/`, and the edit and delete pages of the bundled content types). A plugin that extends one of them cannot load: disable it before you upgrade, and ask its author for a release made for 2.0. [Upgrading a plugin or theme](../developers/plugins/upgrading.md) lists each class and what replaced it.
* **The Legacy pages plugin is on after the upgrade.** A plugin written for Idno 1.x may have pages that Idno 2.0 no longer serves on its own. So that they keep working, the upgrade switches on the bundled **Legacy pages** plugin, which serves those pages as Idno 1.x did. It does this once, for every site it brings over from 1.x or from MongoDB, whether or not your plugins need it. Once your plugins have releases made for 2.0, or if you use no third-party plugins, switch it off under Admin, Plugins: it stays off, and a later upgrade does not switch it on again. A new 2.0 site, and a site already running a pre-release build of 2.0, has it off; if a plugin's pages answer "page not found", enable it there. A site that lists its plugins in `config.ini` (`plugins[]`) must add `LegacyPages` there, because that list replaces the one stored in the database.
* **A post's address is `/YYYY/slug`.** The "Permalink Structure" setting is gone. If your site had chosen a layout with the month or day, every post's address changes, and the old addresses answer `301` with the new one. What a post is known by elsewhere (its feed `guid`, its ActivityPub `id`) does not change.
* **The feed reader is removed.** `/following/` and `/stream/` answer 404. Following a person is unchanged, and nothing you stored is deleted.
* **A setting that names `HybridTwigTemplate`** (the `template` setting) now gives the ordinary template class; nothing else changes, and you can delete the old `twig/` folder under your upload path.
* **A failed queue event keeps the error it ended with.** `messenger:failed:show -vv` can print the arguments of the failing call unless PHP's `zend.exception_ignore_args` is on (the default in a production php.ini), so treat that output as sensitive.
* **Whoever wrote a comment or like can delete it**, not only the post's editor; a webmention can no longer replace a comment made on your site.
* **Forms open during the upgrade fail once** with "Invalid token." and change nothing: reload the page. A password reset link mailed before the upgrade stops working (the member asks for a new one).
* **Changing the email address or the password asks for the current password,** and changing a password ends the member's other sessions.
* **Five failed logins for one account in five minutes** are refused for the rest of the five minutes, a right password included; a successful login or a password reset clears the count. The counts live in the cache pool.
* **A check-in's protected location names the place nowhere.** For the 24 hours a member protects it, visitors and other servers get no place name and no address that names it, and a position rounded to about a kilometre. A check-in made before the upgrade keeps its address and stored title: to stop a past check-in naming its place, the member edits and saves it, or deletes it and checks in again.
* **WebSub subscriptions you made before the upgrade have no secret.** New ones are signed when the hub is https, and deliveries without a valid signature are ignored: unfollow and follow again to get one.
* **The email settings:** a host stored as `ssl://host` or `tls://host` is refused when the form is next saved (mail keeps working until then). Enter the bare host name, choose Security "TLS (port 465)" and the port, and send a test email.
* **The queue worker stops itself after an hour** (`--time-limit`, 0 for none) or after using much memory, exiting 0: run it under a supervisor (systemd `Restart=always`) or cron with `--once`. A failed event is kept, not retried by itself: `php bin/console messenger:failed:show`, `retry` and `remove`. A worker killed mid-event leaves its message in the queue: `--requeue-abandoned` puts it back, when no other worker is running.
* **Nothing optimizes the database for you.** The daily `/service/db/optimise` page is gone. On a large site refresh the table statistics now and then (`ANALYZE TABLE` on the `idno_` tables on MySQL and MariaDB, `PRAGMA optimize` on SQLite), and avoid `OPTIMIZE TABLE`, which rebuilds the table and holds up writes.
* **The full archive export needs the PHP `zip` extension** (`php-zip`, on the web server's PHP and the worker's). Without it the export page says so; the RSS and WXR downloads and the imports do not need it.
* **A relative SQLite path is relative to Idno's directory:** `dbname = "data/idno.sqlite"` is `<Idno directory>/data/idno.sqlite`, whatever the working directory of the process.

### Removed in 2.0

* Known hub integration removed; the `idno_hub` and `known_hub` settings are ignored.
* The eight bundled themes `Black`, `Cherwell`, `ElkinsPark`, `Fauvists`, `Green`, `Kandinsky`, `MarketStreet` and `Solo` are removed. A site configured to use one switches to Idno 2026, which is built in (the setting is saved as no theme, and the administrator is told once). If the retired theme is set in `config.ini` or an environment variable, change it there: Idno draws Idno 2026 meanwhile but cannot update the file. Idno 2026 itself is no longer a theme: a site with no theme gets it, and its style sheet and script are `css/idno-2026.min.css` and `js/idno-2026.min.js`. A theme or plugin that links the old addresses must change them (see [Upgrading a plugin or theme](../developers/plugins/upgrading.md)).
* Multi-tenant host directories (`hosts/<domain>/`) are no longer read: plugins and themes are loaded only from `IdnoPlugins/` and `Themes/`, and the `multitenant` setting is ignored.
* Per-domain configuration files (`configuration/<domain>.ini`, e.g. `configuration/example.com.ini`) are no longer read. Move their settings into `configuration/config.ini` before upgrading, or the site will ignore them (and, if that file was its only configuration, it will look uninstalled). The command-line installer now writes `configuration/config.ini` only.
* The `IDNO_KERNEL_SECRET` environment variable is replaced by `APP_SECRET` (not used by anything yet).
* **The captured logs page** (`/admin/logs/`) and the `capture_logs` setting are removed. The page read a file that nothing writes; the setting now does nothing, so read the server's PHP error log instead (where `error_log` in `php.ini` points).
* The MongoDB backend (`Idno\Data\Mongo`) and its GridFS file system (`Idno\Files\MongoDBFileSystem`, `MongoDBFile`). A site configured for MongoDB does not start; `php bin/console idno:import:mongo` moves it to MySQL, MariaDB or SQLite (see "Moving a MongoDB site"). The `mongodb/mongodb` library is no longer used; the import needs only the PHP extension `mongodb`.
* The cron service (`service-cron`, `ConsolePlugins/CronService`) and its events `cron/minute`, `cron/hourly` and `cron/daily`. Nothing triggers them any more, and no scheduler replaces them. A site that ran `service-cron` removes that systemd unit or crontab line. A third-party plugin that listened to those events needs its own schedule (for example a crontab line running its own console command).
* **The "Idno" import form** of the admin import page, which offered an Idno RSS file and had no code behind it, is removed. An RSS file exported from another Idno site imports through the WordPress form.
* **Export archives are for administrators only.** The full archive (`/admin/export/` → "Create archive") is stored with metadata that restricts it to administrators: anyone else who has its address is refused (403), and it is sent with `Cache-Control: private, no-store`. Its `config.json` holds the stored settings with every secret removed (never `config.ini` or the environment), its entities' JSON says their `access` and publish status, and attachment addresses in it point at files the archive holds. An archive made before the upgrade has no such metadata, but the one the export page names is restricted all the same, and is marked the next time the page loads (one that is a week old is removed then); an older archive that is no longer named stays readable by anyone with its address: delete it from the file store if you have one. The export page's "Generated" date and the week's expiry count from when the archive was made. Leftovers of an export or import that was killed (its working folders, uploads waiting for an import, archives no longer offered) are removed after a day or a week when the export or import page is loaded; only folders and files Idno recorded itself are looked at, never the whole file store or other files in the temporary directory. A settings save made while an export runs can restore the export's earlier state: the page then shows no archive, and the running flag clears itself after six hours.
* **The Bridgy plugin.** It connected a member to Bridgy for Twitter and Facebook, which Bridgy itself no longer supports. Its page (`/account/bridgy/`) and its entry in the account menu are gone, and the plugin no longer appears on the plugins page. A site that still lists it as enabled starts as before, without it, and the name stays in the stored list, unused. The `bridgy` setting that members' accounts hold stays in the database; nothing reads it, and nothing needs to be done with it. Replies, likes and shares that Bridgy sends for a member who signed up there themselves still arrive as ordinary webmentions, so backfeed keeps working for anyone who set it up on Bridgy's own site; it needs nothing from this site except a post that links to its syndicated copy.
* The `cache` setting is ignored, with one warning in the log: Idno has one cache, a filesystem pool in `cachepath` (else `var/cache/pool`; see the [configuration reference](config.md)). Entries the old cache wrote under `uploadpath` are not read or deleted; remove the directory named by the md5 of your host there if you like.
* The PHP `gettext` extension is no longer required, and Idno no longer calls `setlocale()` for the language.
* The queue's classes `AsynchronousQueue` and `SynchronousQueue`, its worker plugin `ConsolePlugins/EventQueueService`, and the pages `/service/queue/list`, `/service/queue/dispatch/<id>` and `/service/queue/gc` (they answer 404). The worker is `service-event-queue`. Mail is sent by Symfony Mailer in place of SwiftMailer; the mail settings mean what they did.
* The 1.x database tables (`entities`, `entities_metadata`, `entities_search`, `reader`, `site`, `config` and their `_metadata`/`_search` tables, `versions`, `session`) are no longer read or written. The upgrade copies them into the new tables and renames them `legacy_<name>`.
