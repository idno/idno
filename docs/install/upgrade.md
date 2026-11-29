# Upgrading Idno

Upgrading Idno is designed to be very simple.

1. Take a backup of your Idno directory and database.
2. Overwrite your Idno files _except_ your upload directory and your `configuration` directory (which holds your config.ini file).
3. Access your Idno site homepage. If the database schema has changed, Idno applies the upgrade automatically the first time it connects. The database user needs permission to alter tables, and on a large site that first request can take several minutes: upgrading from 1.6.4 or earlier converts the search tables.

That's it!

!!! note "GitHub users"
    If you're using a direct checkout from GitHub (rather than using one of the prepared packages), you need to update any dependencies by running ```composer install```

If you are upgrading from a significantly older version of Idno, or if a config.ini file no longer exists in your
`configuration` directory (or your installation directory), Idno will send you to the web installer at `/warmup/`. You may need to perform the following additional steps:

4. Click "Let's get started" and continue past the requirements check
5. Enter in your site name, database name, user name, host name and password
6. Update the path for the "Uploads" folder. (It may automatically default to the proper path name, but double check it.)
7. Submit the form and you'll be taken to your site.

Thanks to [Chris Aldich](http://stream.boffosocko.com/2015/upgrading-withknown-on-ones-own-server) for this point.

!!! warning "MongoDB Users"
    * Previous releases of Idno (<0.9.5) used a now deprecated mongo driver. If you are running your site on Mongo, you will first need to make sure that you have installed the new [PHP MongoDB driver](https://secure.php.net/manual/en/set.mongodb.php).

## Web server configuration copied from a sample

If your site runs on a copy of one of the sample web server configurations (`.htaccess`, `warmup/webserver-configs/nginx.conf` or `docker/caddy/Caddyfile`), copy the new rules in from the current sample: they refuse `configuration/`, `Uploads/`, `Tests/`, `docs/`, the command-line scripts and the PHP files under `vendor/` in any letter case. Without them, on nginx, an uploaded picture can be downloaded directly from `Uploads/`, skipping the access rules of the post it belongs to.

## Upgrading to 1.9 from 1.6.4 or earlier

Check these before you replace the files:

* **PHP 8.3 or later is required.** See the [requirements](requirements.md).
* **MongoDB:** the `mongodb/mongodb` Composer package is no longer installed with Idno. After replacing the files,
  run `composer require mongodb/mongodb` in your Idno directory. The PHP `mongodb` extension is needed, as before.
* **Plugin folders are read from the configuration file only.** If you set `external_plugin_path` or
  `directloadplugins` through the database, put them in `configuration/config.ini` (`external_plugin_path = "/path"`,
  `directloadplugins[PluginName] = "/path/to/PluginName"`) or set `IDNO_EXTERNAL_PLUGIN_PATH`. A value stored in the
  database is ignored, so a plugin loaded only that way is missing until you do. A value already in `config.ini` keeps
  working.
* **The S3 and Cloudcube variables are no longer read.** If your site's environment sets `CLOUDCUBE_URL` (with
  `CLOUDCUBE_ACCESS_KEY_ID` and `CLOUDCUBE_SECRET_ACCESS_KEY`), or `IDNO_AWS_S3_BUCKET` or `KNOWN_AWS_S3_BUCKET` (with
  the matching `..._ACCESS_KEY_ID`, `..._SECRET_ACCESS_KEY`, `..._REGION` and `..._PATH_PREFIX`), Idno used to set
  `uploadpath` to an `s3://` address, which it has no file system for, so uploads were not stored. These variables now
  do nothing. Before you upgrade, make sure `uploadpath` in `config.ini` (or `IDNO_UPLOAD_PATH` in the environment)
  names a folder on the server that the web server can write to, with `filesystem = 'local'`, and remove the
  variables. If something else on your server makes PHP understand `s3://` addresses and your uploads were being
  stored, set `uploadpath` to that address yourself instead.
* **Third-party plugins and themes that used the feed reader:** one that extends or names a class of the feed reader,
  calls `Idno::site()->reader()`, or draws one of its templates will fail when that code runs. Disable it before you
  upgrade, and enable it again once it no longer does. No bundled plugin or theme used any of it; the classes and
  templates are listed in [changes for plugin and theme authors](../developers/plugins/changes.md).
* **Settings in environment variables: check them before you upgrade.** Until now, an `IDNO_` (or `KNOWN_`)
  variable set to `false`, `off`, `no`, `none` or `null` turned its setting **on**: any value counted as on unless
  it was empty or `0`. From this version those words turn the setting off, as they do in `config.ini`. So a site that
  has such a variable behaves differently from the moment the new files are in place:
    * `IDNO_WALLED_GARDEN=false` (or one of the other words): your site has been **private**, whatever you meant.
      After the upgrade it is **public**: visitors can read every public post and feed, and the site starts to
      federate and to send webmentions. If the site must stay private, set the variable to `true`, or remove it and
      turn on "Make site private" on the site settings page, before you upgrade.
    * `IDNO_OPEN_REGISTRATION=false`: anyone has been able to register. After the upgrade registration is closed,
      and new members need an invitation.
    * `IDNO_DEBUG=false`: debugging has been on, and error pages have shown details of your server. After the upgrade
      it is off.
    * `IDNO_DISABLE_SSL_VERIFY=false`: certificates have not been checked. After the upgrade they are.

    Look through the environment of your web server or container for every `IDNO_` and `KNOWN_` variable whose whole
    value is one of those five words, in any letter case, and decide what each setting should be. A variable set to
    `true`, `on`, `yes`, `1`, `0` or nothing means what it did before. A password, key or token, and the names
    `title`, `description`, `dbname`, `dbuser`, `sessionname`, `from_name` and `smtp_username`, are always read as
    the text you set, whatever the word. Any other setting that must hold one of these words as text has to move to
    `config.ini`, in quotes.
* **A site at a `www.` address with a per-domain configuration file:** such a site reads
  `configuration/www.example.com.ini`, as before. If there is no such file, it now reads
  `configuration/example.com.ini`, which it used to ignore. If you have a file by that name that you did not mean
  the `www.` site to use, rename or remove it.

What you and your members will find changed, with nothing to do unless it says so:

* **The feed reader is gone.** The pages at `/following/` and `/stream/`, where a member followed a feed and read its
  items, now answer "not found". Following a person at `/account/settings/following/` works as before. No data is
  deleted: the `reader` collection (the `reader`, `reader_search` and `reader_metadata` tables on MySQL) and every
  record the feed reader stored are kept, and are no longer shown anywhere.
* **Deleting an account deletes what it posted.** Deleting a member on the Users page now permanently removes
  their posts, drafts and uploaded files as well as the account; it used to leave most of them behind. Take a backup
  or an export first if you may want any of it. The username is kept back afterwards, so that nobody new is taken
  for the old member, until an administrator releases it on the Users page.
* **The Bridgy plugin is gone.** A site that had it enabled loads without it, and its settings page is no longer
  there. Replies and likes that Bridgy sends for a member who signed up there themselves still arrive as webmentions.
* **StandardSiteSync is now called Atmosphere.** A site that had the plugin enabled keeps it enabled. Members who
  had connected an account must connect it again at `/account/settings/atmosphere`; their settings page tells them.
* **A private site no longer federates.** While "walled garden" is on, the ActivityPub addresses answer "not found",
  nothing is delivered to followers, and no webmentions or WebSub pings are sent. Followers are kept, and deliveries
  start again when the site is made public.
* **Addresses on your own network can't be fetched for members.** The follow bookmarklet, the share page, a
  bookmark's title, a reply's target, a followed person's feed and its hub, webmentions and ActivityPub refuse
  addresses on the server itself or a private network (`10.x`, `192.168.x`, `localhost` and the like), at every
  redirect. A site that follows or links to people on the same private network will find those fetches refused.
  The hub your site is configured to ping is not affected.
* **Webmentions go through the event queue.** With the asynchronous queue (`event_queue = 'AsynchronousQueue'`),
  the webmentions of every kind of post are sent by the queue worker, so keep `./idno.php service-event-queue`
  running. Without it they are sent while the post is saved, as before.
* **API keys and access tokens reach less.** A request signed with an API key is refused on the pages under
  `/account/`, and a Micropub access token is accepted at the Micropub endpoint only. A script that used either
  elsewhere needs a browser session, or the API key, instead.
