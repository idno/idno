# Configuration reference

This page lists the settings Idno reads from its configuration, where each one can be set, and what it does, so you can
tune a site beyond what the administration pages offer.

Most sites need only the handful of settings the installer writes. Everything else has a sensible default.

## Where settings come from

A setting can come from any of these places.

### The configuration file

The main file is `configuration/config.ini`, inside the folder where Idno is installed. The installer creates it for
you. You only need to edit it to change a server setting, or to set something the administration pages don't offer.
(A `config.ini` in the top folder of the installation is still read, but that location is deprecated: move its
settings into `configuration/config.ini`.)

The file uses the [INI format](https://en.wikipedia.org/wiki/INI_file): one `name = value` line per setting. Put quotes
around any value that has anything but letters and digits in it. Lines that start with `;` or `#` are comments.

    database = 'MySQL'
    dbhost = 'localhost'
    dbname = 'idno'
    dbuser = 'idno'
    dbpass = 'a long password'
    uploadpath = '/var/idno-uploads/'
    url = 'https://example.com/'

A setting that holds a list is written once for each item, with `[]` after its name:

    alwaysplugins[] = 'Webhooks'
    alwaysplugins[] = 'StaticPages'

The web server must never hand these files to visitors. The `.htaccess` file that comes with Idno refuses requests for
`configuration/`, and so do the sample nginx and Caddy configurations. See
[Where uploaded files go](instructions.md#where-uploaded-files-go) for the same rule for uploads.

### config.json

You can also put settings in `configuration/config.json`, as a JSON object of names and values. Its values win over
`config.ini`'s.

Idno does not read a file named after the site's host (such as `configuration/example.com.ini`) any more. A site that
used one moves its settings into `configuration/config.ini`; see [Upgrading](upgrade.md).

### Environment variables

Any setting can also come from an environment variable named `IDNO_` followed by the setting's name in capitals. For
example, `IDNO_DBPASS` sets `dbpass`. The older prefix `KNOWN_` still works, but only for a setting that nothing else
has set: a `KNOWN_` variable never overrides a file or an `IDNO_` variable.

`IDNO_` variables win over every file. They are a good way to keep passwords out of files, for example in a container.
How you set them depends on the server:

- Apache: `SetEnv IDNO_DBPASS "a long password"` in the site's configuration.
- PHP-FPM: `env[IDNO_DBPASS] = "a long password"` in the pool's configuration.
- nginx with PHP-FPM: `fastcgi_param IDNO_DBPASS "a long password";`.
- The command line and services: set the variable in the shell, or with `Environment=` in a systemd unit.

For the on-or-off settings (`debug`, `walled_garden`, `open_registration`, `single_user` and the like), a variable
whose whole value is `true`, `on` or `yes` turns the setting on, and `false`, `off`, `no`, `none` or `null` turns it off, in
any letter case, as the same words do in `config.ini`. So `IDNO_DEBUG=false` turns debugging off. Any other value is
text, exactly as you set it, and so is the value of every setting that is not on or off, so a password of `off` stays
`off`.

A variable holds one text value, so settings that are lists of plugin names (`alwaysplugins`, `antiplugins`,
`prerequisiteplugins`) must go in a file. `trusted_proxies`, `previous_addresses` and `http_allow_private` take a
comma-separated list.

Two more variables are read in a different way:

- `IDNO_DATABASE_URL` sets the database type, name, user, password, host and port at once, from an address such as
  `mysql://idno:secret@db.example.com:3306/idno` or `sqlite:///data/idno.sqlite`.
- `IDNO_UPLOAD_PATH` sets `uploadpath`.

These are read from PHP's `$_ENV`, which PHP only fills when its `variables_order` setting includes `E`. Many PHP
installations leave it out. If yours does, set `IDNO_DBNAME`, `IDNO_DBUSER` and the others one by one, and use
`IDNO_UPLOADPATH` instead of `IDNO_UPLOAD_PATH`. The settings for files in object storage have variables of their own;
see [Keeping files in object storage](object_storage.md).

### Variables that are not settings

A few environment variables do something other than set a setting:

- `IDNO_CACHE_DIR`: a directory the web server's user can write to, for the compiled cache (otherwise `var/cache/`).
  See [Upgrading](upgrade.md).
- `IDNO_SESSION_DIR`: where PHP session files go, as `session_path` below describes.
- `IDNO_TARGET_AWS_*`: the storage settings of the target of `idno:files:move`. See
  [Keeping files in object storage](object_storage.md#moving-the-files-you-already-have).
- `IMPORT_TARGET_URL`: the database `idno:import:mongo` writes to. See [Upgrading](upgrade.md#moving-a-mongodb-site).

### The administration pages

Many settings can be changed by an administrator at `/admin/` and the pages linked from it. Idno stores those in the
database.

## Which one wins

From weakest to strongest:

1. Idno's built-in defaults.
2. What is stored in the database from the administration pages.
3. `configuration/config.ini`, then the `config.ini` in the top folder, then `config.json`.
4. Environment variables.

So a setting in the file or the environment always wins over what an administrator saves. When it does, a change made
on the administration pages seems to be saved but has no effect. The email page names the mail settings that the file
or the environment fixes, and the site settings page does the same for the site's language.

Some settings describe the server rather than the site, and are never read from the database, whatever is stored
there: `dbname`, `dbpass`, `dbhost`, `dbstring`, `url`, `uploadpath` (and the object storage settings), `alwaysplugins`,
`antiplugins`, `prerequisiteplugins`, `session_path`, `sessions_database`, `sessions_storage`,
`proxy_string`, `proxy_type`, `disable_ssl_verify`, `http_allow_private`, `trusted_proxies`, `previous_addresses`,
`bypass_fulltext_search`, `external_plugin_path` and `directloadplugins`. Set these in the file or the environment.

A setting the file or the environment holds is not copied into the database when an administrator saves something
else. Take the line out of the file, and the value an administrator saved comes back.

## Keeping secrets safe

Passwords, keys and the like belong in the configuration file or in environment variables, not in anything you share.

When Idno shows or exports its configuration (the detailed report on the Diagnostics page, and the `config.json` inside
a full archive, which holds only the settings saved from the administration pages), it replaces the value of every
setting whose name looks like a secret (it contains `pass`, `secret`, `token`, `key`, `salt`, `credential`, `private`,
`signature`, a user name and some other words), and of `dbstring` and `proxy_string`, with `** REDACTED **`. It also hides the user
name and password inside any address such as `mysql://user:password@host`. A number under a name that ends in `expiry`, `lifetime`, `timeout` or the like
is the exception: it says how long something lasts, and is shown. If you add a secret of your own to the file, give it a
name that contains one of those words.

The Diagnostics report also includes PHP's server variables, which include every environment variable, and the session
of the administrator who made it. The same rule is applied to both. It goes by names, so a secret under a name it does
not recognize is shown. Read a report before you share it.

## Settings

Each setting is listed with its default where it has one. "Site settings" is the page at `/admin/` (see
[Site settings](../admin/site-settings.md)); "file only" means no administration page sets it.

### Database

**database**<br>
The database engine used by Idno. "MySQL" (which also means MariaDB) or "sqlite". "MongoDB" is no longer supported: a site configured for it
does not start, and `php bin/console idno:import:mongo` moves its data to MySQL, MariaDB or SQLite.

**dbhost**<br>
The database host. This is most commonly "localhost".

**dbport**<br>
The database port, if it is not the default one. Used by MySQL.

**dbname**<br>
The database name. This is whatever you have configured your database server to use - for example, "idno". The default is "idno".

On SQLite, `database = 'sqlite'` and `dbname` is the database file: a path relative to the Idno directory
(`data/idno.sqlite`) or an absolute one, or `:memory:`. A file's name must end in a lower-case `.sqlite`
(letters, digits, dots, underscores and dashes before it), so that web servers never serve or run it; Idno refuses to
start with any other name.

**dbuser**<br>
Your database user.

**dbpass**<br>
Your database password. Depending on your server configuration, this may not be required.

**dbstring**<br>
The MongoDB connection string of a site that is being moved off MongoDB (`php bin/console idno:import:mongo`
reads it). Nothing else uses it.

**boolean_search**<br>
Default `true`. MySQL and MariaDB only. A search for more than five characters uses the database's full-text search in
boolean mode. Set it to `false` for natural language mode. (SQLite has no full-text index.)

**bypass_fulltext_search**<br>
Default `false`. MySQL and MariaDB only. Set it to `true` to make every search a plain "contains this text" match
instead of a full-text search. Slower on a large site, but finds parts of words. File or environment only.

**forward_on_empty**<br>
An address to send visitors to when Idno cannot connect to the database, instead of showing an error page: for example,
a status page on another server.

### Files and storage

**filesystem**<br>
Deprecated. Leave it blank or set it to "local": files are stored in the `uploadpath`. Other plugins may still
supply a file system class, named here. With `filesystem = local` and no `uploadpath` there is no file storage at all:
uploads fail until an `uploadpath` is set.

**uploadpath**<br>
The full path used by Idno to upload files. This path must be writable by the web server. A path of the form
`s3://<bucket>/<prefix>/` stores files in Amazon S3 or an S3-compatible service (see below and
[Keeping files in object storage](object_storage.md)); no plugin is needed. The web server must never serve this folder itself: keep it outside
the document root, or refuse it in the server's configuration (see
[Where uploaded files go](instructions.md#where-uploaded-files-go)).

**aws_region**, **aws_key**, **aws_secret**<br>
For an `s3://` `uploadpath`: the bucket's region, and the access key and secret. Set the key and the secret together, or
neither (on AWS itself the server's own role is then used). They can only be set in `config.ini` or the environment
(`IDNO_AWS_REGION`, `IDNO_AWS_KEY`, `IDNO_AWS_SECRET`), never in the Site Settings.

**aws_endpoint**, **aws_path_style**<br>
For a service other than AWS: its address (`https://host` or `https://host:port`; plain `http://` only for a service on
the same machine or network), and `aws_path_style = true` if the bucket must go in the path instead of the host name.
A service at another address needs `aws_key` and `aws_secret`. Environment: `IDNO_AWS_ENDPOINT`, `IDNO_AWS_PATH_STYLE`.

**aws_acl**<br>
Leave it out: Idno then sends no access-control header with a file it stores. `private` sends one, for a service that insists. Environment: `IDNO_AWS_ACL`.

**file_path_host**<br>
The name of the folder, inside `uploadpath`, that holds this site's files. A site set up with the installer has it written in `config.ini`: the host of the address it was installed at (`www.` left out), so the files stay found when the address changes. It can also be set with `IDNO_FILE_PATH_HOST`, or be a site setting. A site that has none works it out the first time it needs its files, and then keeps the answer as a site setting, so it never changes by itself. It uses a folder only when it can tell the folder is its own: the folder named after the host of its `url` or, after a move, the folder of an address in `previous_addresses` that holds files (the `url` host's first, and if files are in more than one, the log says which is used), or the folder in which a file one of its posts attaches, or a member's picture, is found, whatever the folder's name (a web server that named it differently; Idno looks through the newest 2,000 records for such files, so a site whose files are all older than that should set this itself). It never takes another site's folder from an upload folder the two share. A site that has no files yet keeps the folder named after its address, at its first upload. If its files are in several folders and none is named after the site, Idno does not guess: it says so in the log once, refuses uploads until you set this to the folder that is yours, and meanwhile shows the files of the folder named after the `url`. If the upload folder cannot be read, a site that has not moved carries on in the folder named after its `url`, and a site that has moved refuses uploads until it can (otherwise its files would be split); both say so in the log. Until the folder has been kept, a request that needs it may look into the upload folder (on S3, a request each); once kept, nothing is looked up. Set this yourself to put the files in a folder of your choice: rename the folder, and give its new name. It is the folder's name only, never a path.

    file_path_host = 'example.com'

**cachepath**<br>
Where Idno keeps its cache (today, what it remembers of the HTTPS-only hosts it has talked to). Optional: without it
the cache is the `pool` directory beside the compiled cache (`var/cache/pool`, or under `IDNO_CACHE_DIR`), and, where that
cannot be written, the system temporary directory. It is never under `uploadpath`. File or environment only. The directory may be emptied at any
time. The old `cache` setting (a cache class name) is gone: it is ignored, with one warning in the log.

**static_url**<br>
An address to load static files (styles, scripts, images that come with Idno) from, such as a content delivery network
that mirrors the site. Include the slash at the end.

**attachment_base_host**<br>
A host name to put in the addresses of attached files instead of the site's own, for example `files.example.com`, when
those files are served from somewhere else.

### The site's address and pages

**url**<br>
The site's full address, with a slash at the end, for example `https://example.com/`. The installers write it. Set it
when the site is behind a proxy or load balancer or the web server knows the site by another name, and always for the
background worker, which refuses to start without it. Addresses in the mail Idno sends are built from it. It can only
be set in the file or the environment, never in the administration pages. A site that has moved lists its earlier
addresses in `previous_addresses` (below).

**title**, **description**, **homepagetitle**, **items_per_page**, **single_user**, **user_avatar_favicons**, **share_backup_url**<br>
The site's name (default `New Idno site`), its summary, a title for the home page when it should differ from the name,
how many posts a page of a list shows (default 10, at most 100), whether the site belongs to one person (default on),
whether a member's picture is the icon of their pages (default on) and the image used instead when it is off. All are
on the Site settings page.

**timezone**<br>
Default `UTC`. The site's time zone, as a [PHP time zone name](https://www.php.net/manual/en/timezones.php) such as
`Europe/London`. File or environment only. Members can also choose their own time zone in their settings.

**theme**<br>
The theme in use. Chosen on the Themes page. Idno's own look needs none.

**filter_shell**<br>
Text to replace in the outer frame of every page, as a list of `search = replacement` pairs, for example
`filter_shell[oldtext] = 'new text'`. File only.

**language**<br>
The language of the whole site: a code such as `sw_KE` or `fr_FR` (or `en_US` for English). It can also be set with the environment variable `IDNO_LANGUAGE`. When it is set here, the Site Settings page shows it and cannot change it. Leave it out to let an administrator choose in the Site Settings, or each visitor's browser. See [Choosing your site's language](site-language.md).

### Sessions and sign-in

**sessionname**<br>
The internal identifier used to store the user session. The default is 'idno'.

    sessionname = 'idnosession'

**session_path**<br>
Where PHP keeps the session files of a site whose sessions are files (every SQLite site, and a MySQL site with
`sessions_database` off). Optional. Without it, a web request uses the directory PHP's own `session.save_path` names (the
host's, collected by the host), and where PHP names none Idno keeps the files in a private directory of its own: the
environment variable `IDNO_SESSION_DIR` when set (an absolute path, outside the document root; a relative one is refused and said in the log), else `var/sessions/` (when `var/` is writable), else a private directory
under the system's temporary directory. Idno creates it readable by the web server's user only, because a session file's
name is the session's id (a directory that user owns but others can read is made private), and switches PHP's garbage collection on for it. Only a web request makes it: a script run from the command line (the console, the queue worker, a script that loads `Idno/start.php`) never does. A directory that exists but cannot be used (another owner, a link) is said in one log line an hour (remembered in the site's cache; with the cache disabled, on every request), naming `var/sessions` or `IDNO_SESSION_DIR` and the fix, and the next directory is used. An application server that runs PHP workers on the command line SAPI (RoadRunner, Swoole) is treated as the command line: set `session.save_path` or `session_path` for it. Without the PHP `posix` extension Idno cannot tell who owns a directory, so it makes no directory of its own: PHP's default stands, with one warning. It is read
from `config.ini`, `config.json` or the environment, never from the stored settings.

**sessions_database**<br>
Default `true`. Keeps sessions in the database. A SQLite site keeps them in files whatever this says. File or
environment only.

**sessions_storage**<br>
The class name of a session store provided by a plugin, used when sessions aren't kept in the database. File only.

**site_secret**<br>
A random value used to sign forms, background service calls and other things. Idno makes one the first time it runs
and stores it. Don't change or share it: changing it makes every open form invalid.

**disable_cleartext_warning**<br>
Default `false`. Idno warns when an API request arrives over plain HTTP. Set it to `true` to stop the warning. Better:
serve the site over HTTPS.

### Email

These are usually set on the email page, `/admin/email/`. See [Email](../admin/email.md) for what to put in them.

**smtp_host, smtp_port, smtp_username, smtp_password, smtp_secure, from_email**<br>
Configuration for the SMTP server.  Without these set (here or in the UI)
it will be impossible to send password recovery emails: `from_email` is the address mail is sent from.
* `smtp_host` is a host name or an IP address; empty means the mail server on the same machine (`localhost`).
  It may be written `ssl://host` or `tls://host`; both mean the connection is encrypted from the start, as they
  always have (PHP's `tls://` is not STARTTLS: use `smtp_secure` `tls` for that). Any other scheme is refused.
  With `smtp_secure` set to `ssl` or `tls` as well, `smtp_secure` decides.
* `smtp_port` is a port number. When it is empty (or 0) the port is 25, **whatever `smtp_secure` is**. With `ssl`
  set the port (usually 465): an empty port means port 25, encrypted from the start, as it always has.
  The port and `smtp_secure` apply to `localhost` too.
* `smtp_username` and `smtp_password` are used to log in, with a host set (they are ignored when `smtp_host` is
  empty); the password is used only when there is a username, and a username with no password logs in with an
  empty password.
* `smtp_secure` is one of:
    * `ssl` - the connection is encrypted from the start (SMTPS, usually port 465);
    * `tls` - the connection is upgraded with STARTTLS (usually port 587), and mail is not sent if the server will not.
      This is recommended whenever your server supports it;
    * empty (or anything else) - the mail is sent without encryption, as it always has been, and the server's
      certificate is never involved. Your SMTP password is then sent without protection: use `tls` or `ssl`
    unless the server is on the same machine or a trusted network.

The next mail a web request sends uses the settings as you last saved them; the queue worker (which sends the export and import result mails) reads them when it starts, so restart it after changing them. The admin page that sends a test mail says when it
could not, and names a setting that cannot be used (never its value). Idno writes a line to the log when mail
cannot be sent; it names the kind of error only, never the server or the password.

**from_name**, **reply_to_email**<br>
The name mail is sent from (default: the site's name) and the address replies should go to when it isn't the sender's.

**oops_notify**<br>
One address, or a list (`oops_notify[] = 'you@example.com'`), that is mailed whenever a page fails with an error. File
only.

### Plugins and themes

See [Plugins and themes](../admin/plugins-and-themes.md) for switching them on and off.

**alwaysplugins[]**<br>
Use this to force plugins to always be loaded. A plugin listed here shows "Always on" on the Plugins page, with no
way to switch it off.

You may use this directive multiple times, for example:

    alwaysplugins[] = 'Webhooks'
    alwaysplugins[] = 'StaticPages'

**antiplugins[]**<br>
Lists plugins that can never be loaded, no matter what. A plugin listed here is left off the Plugins page and is
never loaded.

    antiplugins[] = 'Webhooks'

**hiddenplugins[]**<br>
Plugins left off the Plugins page. Whether they are loaded doesn't change.

**hiddenthemes[]**<br>
Themes left off the Themes page.

**prerequisiteplugins[]**<br>
A list of plugins that must be loaded before all other plugins. Like alwaysplugins, these will always be loaded, and
will not show up in the plugin list. Like `alwaysplugins` and `antiplugins`, this is read from `config.ini` or the
environment only; a value in the settings saved in the database is ignored.

    prerequisiteplugins[] = 'FrameworkPlugin'
    prerequisiteplugins[] = 'AnotherLibraryPlugin'

**directloadplugins[] (alpha)**<br>
A list of plugins that should be loaded from an external, explicitly specified location. These have a special format,
as follows:

    directloadplugins[MyPlugin] = '/path/to/MyPlugin'
    directloadplugins[AnotherPlugin] = '/path/to/AnotherPlugin'

Note that paths should not have a trailing slash. Plugins must have been designed to be loaded in this way. This setting is read from `config.ini` or the environment only; a value saved in the database is ignored. A name that Idno already has a plugin for (one it ships, or one in `external_plugin_path`) is ignored, and a name must be letters and digits, starting with a letter.

**external_plugin_path**<br>
A directory outside the Idno folder that holds an `IdnoPlugins/` folder of more plugins, which the plugins page can then
enable. Like `http_allow_private`, it is read from `config.ini` or the environment (`IDNO_EXTERNAL_PLUGIN_PATH`) only, never
from the settings saved in the database, because it decides which code the site loads.

    external_plugin_path = '/srv/idno-plugins'

**initial_plugins[]**<br>
Default `Status`, `Text`, `Photo`, `IndiePub`, `ActivityPub` and `Portfolios`: the plugins switched on for a new site,
before an administrator has changed anything. A list in the file is laid over the built-in one item by item, so to add
plugins, list all of them.

### Registration and privacy

These are set on the Site settings page. See [Private sites](../admin/private-sites.md) and
[Members](../admin/users.md).

**open_registration**<br>
Default `true`. Anyone may make an account. On a new site, Idno turns this off when the first account is made; an
administrator can turn it on again. It has no effect on a private site (`walled_garden`), which takes invitations only.

**walled_garden**<br>
Default `false`. Makes the site private: only members can see anything, and nothing is sent to other servers.

**show_privacy**<br>
Default `true`. Lets members choose who can see each post.

**invitation_lifetime_days**<br>
Default `14`. How many days an invitation link works for.

**blocked_emails**<br>
Email addresses that may not register. Set from the Users page.

**account_removal_seconds**<br>
How long one run of the removal of a deleted account works before it stops and carries on (after the page has answered, or in the next queued message). Not set by default: 60% of PHP's
`max_execution_time`, or 30 seconds where that has no limit. A value is kept between 0 and that 60% (an hour where there is no limit); 0 removes one record at a time. No form sets it. It can
also be given as `IDNO_ACCOUNT_REMOVAL_SECONDS`.

    account_removal_seconds = 20

### Plugin settings

These belong to plugins and are set on their own pages.

**atmosphere_enabled**<br>
Default off. Whether members can save what they publish to their own Atmosphere (AT Protocol) accounts. Set at
`/admin/atmosphere/`. When the file or the environment sets it, that page shows the value and cannot change it. A site
that turned it on when the plugin was still called StandardSiteSync has it stored as `standardsitesync_enabled`, which
counts until the setting is saved under the new name. See [Atmosphere](../plugins/atmosphere.md).

**moderation_contact_email**, **moderation_notify_admins**<br>
Moderation plugin: the address members can write to about a decision (default: `from_email`), and whether
administrators are mailed about each new report (default on). Set at `/admin/moderation/settings`. See
[Moderation](../admin/moderation.md).

**video_open_services**, **video_blocked_hosts[]**<br>
Video plugin: whether videos from PeerTube and Loops sites are allowed (default on), and the hosts (and the domains
under them) whose videos aren't shown. Set at `/admin/video/`. See [Plugin settings](../admin/plugin-settings.md#video).

### Background work

**event_queue**<br>
Default `SynchronousQueue`. Set it to `AsynchronousQueue` to do slow work, such as sending webmentions and ActivityPub
deliveries, in a background worker instead of during the request. See [Background services](advanced.md). ActivityPub
works best with it.

### Outbound requests and proxy

Idno fetches other sites to send and receive webmentions, federate, show link previews and more.

**proxy_string**, **proxy_type**, **disable_ssl_verify**<br>
How the site's outgoing requests (webmentions, feeds, ActivityPub delivery and so on) are made. They are read from
`config.ini` or the environment only, never from the settings saved in the database. `proxy_string` is a proxy
(`host:port`, or a full URL such as `socks5://host:1080`); when it has no scheme, `proxy_type` (`http`, `socks4`,
`socks5` or `socks5-hostname`) gives it one. Certificates are always verified unless `disable_ssl_verify` is set to
a non-empty value: do that only when you must. A request fails when it receives nothing for 10 seconds, or lasts 60
seconds, and at most five redirects are followed. See [Making outbound HTTP requests](../developers/plugins/http.md).

    proxy_string = 'proxy.example.com:3128'
    proxy_type = 'http'

**http_allow_private**<br>
Addresses that URLs supplied by remote parties and by members may reach although they are private. Idno refuses to
fetch a URL that a remote party or a logged-in member supplied (a webmention's source, an ActivityPub actor, a feed, a
shared page, a hub a feed advertises) when its host resolves to a loopback, private, link-local or reserved address, on
the first request and on every redirect. Intranet, single-user, split-horizon-DNS and development installs, which lose
webmentions to their own posts, feeds, sharing and hub discovery that way, list the addresses that are theirs: IP
addresses or CIDR ranges, IPv4 or IPv6, as a list in `config.ini`, or comma-separated in the environment variable
`IDNO_HTTP_ALLOW_PRIVATE`. The single entry `*` turns the refusal off altogether: use it only when every member of the
site is trusted, because it lets a remote party or a member steer the server at its own network. An entry that is not an
address, a range (with a prefix length of 1 or more) or `*` stops Idno from starting, with a message naming the setting and the entry. Like `proxy_string`, it is read from
`config.ini` or the environment only, never from the settings saved in the database.

    http_allow_private[] = '192.168.1.0/24'
    http_allow_private[] = 'fd00::/8'

A proxy is recognized whether it comes from `proxy_string` or, when that is empty, from the standard proxy
environment variables (`http_proxy`, `https_proxy`, `all_proxy`, and `HTTP_PROXY` on the command line only, which
is how containers are usually configured): in either case its own address is not refused as the address Idno
connected to, so a site behind a proxy needs no entry (a request aimed at the proxy's own address is still refused).
The address a request is aimed at is checked before it is sent, wherever the server can resolve the host. How far
that protects depends on who resolves the name. Behind an HTTP proxy or a `socks5h` proxy, the proxy resolves the
target's name for the real connection, so the server's own lookup is only a pre-check: the protection against a name
that resolves differently for the proxy (DNS rebinding) does not apply, and anything the proxy can reach, including
services on the proxy host's own loopback, can be reached through a hostname. Enforce egress rules at the proxy. With
a `socks5` proxy (names resolved by the server) or no proxy, the address checked is the address connected to.
A prefix length of 0 (`0.0.0.0/0`, `::/0`) is refused as an invalid entry: `*` is the way to switch the check off.
Set `http_allow_private = *` if the server cannot resolve external names at all.

**webservice_max_download**<br>
The most bytes of a response an outgoing request keeps, 10 MB (10485760) by default. A response that declares a
larger length is refused, and one with no declared length is cut at this size. It is also the largest file the site
downloads when a Micropub client gives it a URL.

    webservice_max_download = 20971520

**allowedIframes[]**<br>
Extra addresses that embedded frames in posts may come from, as a host and the start of a path, for example
`allowedIframes[] = 'www.example.com/embed/'`. A built-in list covers the common video, audio and map services.

### Behind a proxy, and moving

**trusted_proxies**<br>
The reverse proxies (a load balancer, nginx, Caddy, a CDN) whose `X-Forwarded-Proto` and `X-Forwarded-Port` headers Idno
believes. IP addresses or CIDR ranges (IPv4 or IPv6; a prefix length of 0 is refused), or the words `REMOTE_ADDR` (the
address that made the request: use it only when every request comes through a proxy) and `PRIVATE_SUBNETS` (the private
address ranges), as a list in `config.ini`, or comma-separated in the environment variable `IDNO_TRUSTED_PROXIES`. Like
`http_allow_private`, it is read from `config.ini` or the environment only, never from the settings saved in the
database. An entry that is none of these stops the whole site until it is fixed: visitors get a generic error page, and every
command-line command exits 1; the message that names the setting and the entry is in the error log and on the console.

    trusted_proxies[] = '10.0.0.0/8'
    trusted_proxies[] = '192.0.2.10'

With it set, a request is https when the web server says so or when `X-Forwarded-Proto: https` comes from one of the
listed proxies; the header from anyone else is ignored. Without it, which is how every site behaved before and how a
site that sets nothing still behaves, `X-Forwarded-Proto: https` is believed from anyone, so a site behind a proxy keeps
its secure session cookie, but a visitor can also claim https for their own request. Sites behind a proxy should set it.
`X-Forwarded-Host` and `X-Forwarded-Prefix` are never believed: the `url` setting decides the site's address.

The proxy must OVERWRITE `X-Forwarded-Proto`, `X-Forwarded-For` and `X-Forwarded-Port`, not append to what the client sent:
Idno believes the leftmost value, so a proxy that appends lets a client choose it (in nginx, `proxy_set_header
X-Forwarded-Proto $scheme;` overwrites; `$proxy_add_x_forwarded_for` appends, which is right only for `X-Forwarded-For`
when the proxy is itself behind another trusted proxy). With the setting on, a connection on port 443 alone no longer
means https (the web server's `HTTPS` variable, with any value but `off`, `0` or empty, or the proxy's header does). The word `*` is
refused here, unlike in `http_allow_private`: name the proxies. An entry `REMOTE_ADDR` trusts whichever address made the
request, which is everybody, so use it only when the server can be reached through the proxy alone.

**previous_addresses**<br>
The addresses this site was served at before, if it has moved: a comma-separated list (`IDNO_PREVIOUS_ADDRESSES=https://old.example/,https://example.net/blog/`, or a list in `config.ini`). A link to a post, a profile or a file on one of these still finds it here, whichever of `http` or `https` it uses, so older links, replies, mentions and Micropub requests that name a post by its old address keep working, and the files of the old address are found. See [Moving your site](data_migration.md). It does not make the web server answer for those names: point them at the site as well, or redirect them. List only addresses you controlled and still control: a link on a domain that has since passed to someone else would be taken for this site's own. Each entry is a full web address with `http` or `https`. An entry that is not one stops the site from starting, and says which setting to fix. Set it in `config.ini` or the environment only, never in the site's settings page.

### Logging and debugging

See [Logs and diagnostics](debugging.md).

**loglevel**<br>
Log levels to show. Anything above 4 shows everything, and the default is 5:
* 0 - off
* 1 - errors
* 2 - errors & warnings
* 3 - errors, warnings, & useful information
* 4 - errors, warnings, useful information, & debugging output

**debug**<br>
Enable debugging output. When this is set, error pages show the message and stack trace of the error to every visitor, so only use it on a development or test installation.

## Other config.ini directives

**pedantic_mode**<br>
Default `false`. Turns every PHP warning and notice into an error that stops the page. For finding problems in code.

**forward_trace**<br>
Default `false`. Logs where in the code each redirect came from, and adds it to API responses.

**lang_debug**<br>
Default `false`. Triggers the event `language/translation/missing-string` for every piece of text that has no
translation, for a plugin to collect.

### Feeds and the IndieWeb

**hub**<br>
Default empty: no hub. The [WebSub](https://www.w3.org/TR/websub/) hub that Idno tells about new public posts, so that
feed readers hear about them at once. When it is set, the site advertises it in its pages, headers and feeds. Choose one
on the Site settings page; with none set, no hub is advertised and none is pinged.

**indieweb_citation**<br>
Default `false`. Shows a short citation for a post on its own page. File only: the Site settings page has no switch for
it, and saving that page turns it off unless the file sets it.

**itunes_category**, **itunes_explicit**<br>
The podcast category and "explicit" flag put in the RSS feed, for podcast directories (the flag is `No` when not set).

**unique_urls**<br>
Default `false`. Adds a random `rnd` value to the addresses of posts where they are shown, so that a service that
caches by address treats each as new.

### Places and maps

**geocoder_url**<br>
The place lookup of the check-in form. When a member asks for their location (the "Find my location" button, or by
moving the marker on the map), Idno sends the position to this address and fills in the name and address of the place
that comes back. The "Find this place" button sends the address or place the member typed to the same server's `search`
address (made from this one by changing its last part, `reverse`, to `search`) and fills in the position that comes back. By default it is the public server of [OpenStreetMap's Nominatim](https://nominatim.openstreetmap.org/),
which you may use under its [usage policy](https://operations.osmfoundation.org/policies/nominatim/): Idno asks only
when a member asks (never as they type), at most once a second, keeps each answer for thirty days (a failed lookup for
ten minutes), sends nothing but the position (rounded to about eleven metres) or the typed words (at most 200 characters),
allows one member at most ten lookups a minute, and names itself as Idno in the request. Every Idno site names itself the same
way, so OpenStreetMap can only treat all Idno sites together: a busy site should run its own Nominatim.
It needs your cache to be working (see `cachepath`), because that is where the answers and the once-a-second count are
kept; without a cache no lookup is made. The form works without the lookup: members can always type the place, the
address and the position.

If many members use it, run your own Nominatim and point the setting at its `reverse` address, or set the value to
nothing to switch the lookup off, and no request is ever made:

    geocoder_url = 'https://nominatim.example.org/reverse'
    ; or, to switch the place lookup off
    geocoder_url = ''

It can be set in `config.ini`, in the environment (`IDNO_GEOCODER_URL`) or in the saved settings, and must be an
`http` or `https` address.

**geocoder_search_url**<br>
The address the "Find this place" button asks. Leave it unset when `geocoder_url` ends in `/reverse`: the search address is
then made from it. Set it when your lookup server lays its addresses out differently. An empty `geocoder_url` switches the
search off whatever this holds. Same sources and rules as `geocoder_url`.

**map_tile_url**<br>
The maps of check-ins (on a check-in's page, in streams and on the check-in form). Idno loads the map library from your own
site, only on a page that draws a map. The map pictures (tiles) are asked for by the visitor's own browser from this address,
a tile URL template with `{z}`, `{x}` and `{y}`, so the tile server sees the visitor's address and which part of the world the
map shows. A protected check-in shows visitors only a position rounded to about a kilometre, so that is all a tile server can
learn from it. By default it is OpenStreetMap's public tile server, `https://tile.openstreetmap.org/{z}/{x}/{y}.png`, which
you may use under its [tile usage policy](https://operations.osmfoundation.org/policies/tiles/) (it is meant for light use;
every map shows "© OpenStreetMap contributors", linked to its copyright page). A busy site should use a tile provider or its
own tile server:

    map_tile_url = 'https://tiles.example.org/{z}/{x}/{y}.png?apikey=abc'
    ; or, to draw no maps at all (the place, address and position are shown as text)
    map_tile_url = ''

It can be set in `config.ini`, in the environment (`IDNO_MAP_TILE_URL`) or in the saved settings, and must be an `http` or
`https` address with no spaces or quotation marks. A key in the address, under any parameter name (`apikey`, `key`,
`access_token`), is sent as it is to every visitor's browser, which is how tile providers work: use a key that is meant
to be public, restricted to your site's address if the provider allows it.

**map_attribution**<br>
The credit a map shows when `map_tile_url` is not OpenStreetMap's (most tile providers ask for one). Plain text, such as
`© Example Tiles`. Empty, or not set, shows no credit.

### Swapping parts of Idno

**statistics_collector**<br>
The name of a class that receives counts and timings, for a plugin that replaces this part of Idno. None that records
anything ships.

## Settings that do nothing today

The code still reads or stores these, but setting them changes nothing you can see:

- **`indieweb_reference`**: saved by "Include permalinks when syndicating" on the Site settings page. Nothing uses it.
- **`multi_syndication`** and **`experimental`**: nothing reads them.

## Set by Idno itself

Some values in the stored configuration are kept there by Idno, not set by you: the version a site was last upgraded
to, the state of a full export, the last hub ping, the list of plugins switched on, and the settings of individual
plugins and themes. Change them through the administration pages. The Webhooks plugin keeps the site's webhooks in
`webhook_syndication`, set at `/admin/webhooks/`.

## Where next

- [Installing Idno](instructions.md)
- [Running background services](advanced.md)
- [Logs and diagnostics](debugging.md)
- [Administering a site](../admin/index.md)
