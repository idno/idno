# Using config.ini to Configure Idno

Idno is configured through config.ini, a simple file that is stored in the ```/configuration``` directory. (A config.ini in the root of your installation is still read, but that location is deprecated.)

Usually, config.ini is created automatically during installation. There is no need to create a config.ini file manually.
However, sometimes you may wish to add values here.

Config.ini files use the [INI file format](https://en.wikipedia.org/wiki/INI_file).

## Example config.ini file

    database = 'MySQL'
    dbhost = 'localhost'
    dbname = 'database_name'
    dbpass = 'database_password'
    dbuser = 'idno_db_user'
    uploadpath = '/Users/ben/Sites/idno.dev/data/'

## Common config.ini directives

The following directives are most commonly used to configure Idno.

**database**<br>
The database engine used by Idno. "MySQL" (which also means MariaDB) or "sqlite". "MongoDB" is no longer supported: a site configured for it
does not start, and `php bin/console idno:import:mongo` moves its data to MySQL, MariaDB or SQLite.

**dbhost**<br>
The database host. This is most commonly "localhost".

**dbname**<br>
The database name. This is whatever you have configured your database server to use - for example, "idno". The default is "idno".

On SQLite, `database = 'sqlite'` and `dbname` is the database file: a path relative to the Idno directory
(`data/idno.sqlite`) or an absolute one, or `:memory:`.

**dbpass**<br>
Your database password. Depending on your server configuration, this may not be required.

**dbport**<br>
The database port, if it is not the default one. Used by MySQL.

**dbstring**<br>
The MongoDB connection string of a site that is being moved off MongoDB (`php bin/console idno:import:mongo`
reads it). Nothing else uses it.

**dbuser**<br>
Your database user.

**language**<br>
The language of the whole site: a code such as `sw_KE` or `fr_FR` (or `en_US` for English). It can also be set with the environment variable `IDNO_LANGUAGE`. When it is set here, the Site Settings page shows it and cannot change it. Leave it out to let an administrator choose in the Site Settings, or each visitor's browser. See [Choosing your site's language](site-language.md).

**filesystem**<br>
Deprecated. Leave it blank or set it to "local": files are stored in the `uploadpath`. Other plugins may still
supply a file system class, named here. With `filesystem = local` and no `uploadpath` there is no file storage at all:
uploads fail until an `uploadpath` is set.

**uploadpath**<br>
The full path used by Idno to upload files. This path must be writeable by the web server. A path of the form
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
cannot be written, the system temporary directory. It is never under `uploadpath`. The directory may be emptied at any
time. The old `cache` setting (a cache class name) is gone: it is ignored, with one warning in the log.

**session_path**<br>
Where PHP keeps the session files of a site whose sessions are files (every SQLite site, and a MySQL site with
`sessions_database` off). Optional. Without it, a web request uses the directory PHP's own `session.save_path` names (the
host's, collected by the host), and where PHP names none Idno keeps the files in a private directory of its own: the
environment variable `IDNO_SESSION_DIR` when set (an absolute path, outside the document root; a relative one is refused and said in the log), else `var/sessions/` (when `var/` is writable), else a private directory
under the system's temporary directory. Idno creates it readable by the web server's user only, because a session file's
name is the session's id (a directory that user owns but others can read is made private), and switches PHP's garbage collection on for it. Only a web request makes it: a script run from the command line (the console, the queue worker, a script that loads `Idno/start.php`) never does. A directory that exists but cannot be used (another owner, a link) is said in one log line an hour (remembered in the site's cache; with the cache disabled, on every request), naming `var/sessions` or `IDNO_SESSION_DIR` and the fix, and the next directory is used. An application server that runs PHP workers on the command line SAPI (RoadRunner, Swoole) is treated as the command line: set `session.save_path` or `session_path` for it. Without the PHP `posix` extension Idno cannot tell who owns a directory, so it makes no directory of its own: PHP's default stands, with one warning. It is read
from `config.ini` or `config.json`, never from the stored settings.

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

**disable_ssl_verify**<br>
Idno verifies the TLS certificate of every HTTPS site it contacts (to send and receive webmentions, to federate over
ActivityPub, to read feeds, and so on), and refuses to talk to a site whose certificate is self-signed, expired or
issued for another host name. Set `disable_ssl_verify = true` to turn this check off. Only do so on a development
or test installation: without the check, anyone who can intercept the server's traffic can impersonate other sites.

**alwaysplugins[]**<br>
Use this to force plugins to always be loaded. Plugins that are listed here will never appear in the plugins directory
in Site Configuration, and there will be no visible way to switch them off.

You may use this directive multiple times, for example:

    alwaysplugins[] = 'Webhooks'
    alwaysplugins[] = 'StaticPages'

**antiplugins[]**<br>
Lists plugins that can never be loaded, no matter what. Plugins that are listed here will never appear in the plugins
directory, and will never be loaded.

    antiplugins[] = 'Twitter'
    antiplugins[] = 'Facebook'

**directloadplugins[] (alpha)**<br>
A list of plugins that should be loaded from an external, explicitly specified location. These have a special format,
as follows:

    directloadplugins[MyPlugin] = '/path/to/MyPlugin'
    directloadplugins[AnotherPlugin] = '/path/to/AnotherPlugin'

Note that paths should not have a trailing slash. Plugins must have been designed to be loaded in this way. This setting is read from `config.ini` or the environment only; a value saved in the database is ignored. A name that Idno already has a plugin for (one it ships, or one in `external_plugin_path`) is ignored, and a name must be letters and digits, starting with a letter.

**experimental**<br>
Triggers experimental, hidden functionality to be enabled. This is false by default.

    experimental = true

**multi_syndication**<br>
Triggers whether plugins should allow site users to connect more than one syndication account per service. This is true
by default.

    multi_syndication = false

**prerequisiteplugins[]**<br>
A list of plugins that must be loaded before all other plugins. Like alwaysplugins, these will always be loaded, and
will not show up in the plugin list. Like `alwaysplugins` and `antiplugins`, this is read from `config.ini` or the
environment only; a value in the settings saved in the database is ignored.

    prerequisiteplugins[] = 'FrameworkPlugin'
    prerequisiteplugins[] = 'AnotherLibraryPlugin'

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

A proxy is recognised whether it comes from `proxy_string` or, when that is empty, from the standard proxy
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

**external_plugin_path**<br>
A directory outside the Idno folder that holds an `IdnoPlugins/` folder of more plugins, which the plugins page can then
enable. Like `http_allow_private`, it is read from `config.ini` or the environment (`IDNO_EXTERNAL_PLUGIN_PATH`) only, never
from the settings saved in the database, because it decides which code the site loads.

    external_plugin_path = '/srv/idno-plugins'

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

**webservice_max_download**<br>
The most bytes of a response an outgoing request keeps, 10 MB (10485760) by default. A response that declares a
larger length is refused, and one with no declared length is cut at this size. It is also the largest file the site
downloads when a Micropub client gives it a URL.

    webservice_max_download = 20971520

**sessionname**<br>
The internal identifier used to store the user session. The default is 'idno'.

    sessionname = 'idnosession'

**account_removal_seconds**<br>
How long one run of the removal of a deleted account works before it stops and carries on (after the page has answered, or in the next queued message). Not set by default: 60% of PHP's
`max_execution_time`, or 30 seconds where that has no limit. A value is kept between 0 and that 60% (an hour where there is no limit); 0 removes one record at a time. No form sets it. It can
also be given as `IDNO_ACCOUNT_REMOVAL_SECONDS`.

    account_removal_seconds = 20
