# System requirements

This page lists what a server needs to run Idno: the web server, PHP and its extensions, and a database. Check it before
you install. The web installer and `php bin/console idno:install` repeat the checks and say how to fix what is missing.

Idno _requires_ the following server components:

+ A web server that supports URL rewriting (Apache with mod_rewrite, nginx, or Caddy).
+ If you use Apache, `.htaccess` files must be switched on (with [the AllowOverride All directive](https://help.ubuntu.com/community/EnablingUseOfApacheHtaccessFiles)).
+ PHP 8.4 or later.
+ A database, one of:
    + MySQL 8.0 or later, or MariaDB 10.6 or later. This is the recommended choice. Idno refuses to start on an
      older server, with a page that says so.
    + SQLite 3.38 or later, through PHP's `pdo_sqlite`. It works for a small site on a single server with a
      local disk: the database is one file in the `data/` directory, the PHP sessions are files, and search
      has no full-text index. It does not work on a network filesystem or with several web servers.
+ [Composer](https://getcomposer.org/), on the server or on your own computer, to fetch the libraries Idno uses
  (see [the installation instructions](instructions.md#getting-the-files)).

The web installer and `php bin/console idno:install` can both set up either database (the web installer always puts
an SQLite database in `data/idno.sqlite`); see [the installation instructions](instructions.md).

MongoDB is no longer supported. A site that was configured for it does not start: it shows a page that says so. Move
its data to MySQL, MariaDB or SQLite with `php bin/console idno:import:mongo` (see
[Upgrading](upgrade.md#moving-a-mongodb-site)).

Idno is installed at the top of a domain or subdomain, such as `notes.example.com`. The web installer checks for this and will not go on from a folder of a domain.

## Apache 2.4

The `.htaccess` file that comes with Idno is written for Apache 2.2 (it uses `Order` and `Deny from all`). On Apache 2.4
you have two choices:

* Install and enable [mod_access_compat](http://httpd.apache.org/docs/2.4/mod/mod_access_compat.html), which makes the
  file work as it is.
* Or replace `.htaccess` with the Apache 2.4 version, which does the same with `Require all denied`:

        cp warmup/webserver-configs/htaccess-2.4.dist .htaccess

Either way, keep the file: besides sending every address to `index.php`, it stops the web server handing out
`configuration/`, `data/`, `Uploads/` and other folders that must stay private.

## PHP extensions

Idno requires these PHP extensions:

+ curl
+ date
+ dom
+ gd
+ json
+ libxml
+ mbstring
+ openssl
+ pdo, and pdo_mysql (for MySQL or MariaDB) or pdo_sqlite (for SQLite)
+ reflection
+ session
+ simplexml

Two more are optional. With `exif`, Idno reads the orientation and metadata of uploaded photos and turns each one the
right way up. With `zip`, the administrator can make the full export archive, which is a zip file (the RSS and
WordPress exports work without it).

!!! note "Note"
    You may need to restart the web server after installing these components. Idno's installer will tell you if a required module isn't available.

## nginx and Caddy

`warmup/webserver-configs/nginx.conf` is a complete sample configuration for nginx with PHP-FPM. Change the `root` to
your installation's folder and the `upstream` to your PHP-FPM address or socket. It listens on port 80 only, so add
your certificate and a `listen 443 ssl` line. It sends addresses to `index.php` and closes `configuration/`, `data/`,
`Uploads/`, `Tests/` and `docs/`, the command-line scripts, PHP files under `vendor/` and the other folders and
file types that must stay private, in any letter case.

`docker/caddy/Caddyfile` is the Caddy configuration of Idno's Docker setup. It closes the same paths, and you can use it
as a starting point for your own (it expects PHP-FPM at `known:9000` and the files in `/app`). If you copied one of
these samples earlier, compare it with the current one when you upgrade.

## Recommendations

Idno works better with these:

+ A Linux or UNIX-based server
+ A secure certificate, so connections to Idno are encrypted. The web installer requires HTTPS, except on your own computer (`localhost`, `127.0.0.1`, or a name ending in `.localhost` or `.test`)
+ A PHP accelerator such as OPcache. If you switch off its timestamp checks (`opcache.validate_timestamps=0`), restart PHP after every upgrade (see [Upgrading](upgrade.md))
+ A way to keep a long-running process going (systemd, for example), or cron, for the [background worker](advanced.md)
+ The PHP `intl` extension. With it, a page in another language shows its dates in that language (month names and order). Without it, dates are written in English on every page
+ PHP's `upload_max_filesize` and `post_max_size` set high enough for the photos and audio your members upload. PHP refuses a larger upload before Idno sees it
