# Set up a development site

This page gets Idno running on your own computer, with a place for your plugin code and a way to run the tests and the console. It needs nothing but PHP and Composer.

## What you need

* PHP 8.4 or later, with the extensions listed in the [system requirements](../install/requirements.md)
* [Composer](https://getcomposer.org/), which installs the PHP libraries Idno uses
* Git
* Docker, only if you want to run the tests against MySQL. Idno works on SQLite, which needs no database server
* Node.js and npm, only if you will change Idno's own JavaScript or CSS (see [Building JavaScript and CSS](build.md))

## The quickest way to a running site

1. Get the code and its libraries:

        git clone https://github.com/idno/idno.git
        cd idno
        composer install

    `composer install` creates the `vendor/` folder. Idno does not start without it.

2. Install a site. This writes `configuration/config.ini`, creates an SQLite database in `data/idno.sqlite` and creates your administrator account. It asks you for each answer:

        composer console -- idno:install

    When it asks for the site's address, answer `http://127.0.0.1:8080/`. A local address needs no certificate: Idno accepts `http://` for `localhost`, `127.0.0.1` and names ending in `.localhost` or `.test`, and asks for HTTPS anywhere else. Every option, and how to run it with no questions, is on [Command line installation](../install/cliinstaller.md).

    Use `composer console --` for every console command, not `php bin/console`. The script runs PHP without deprecation notices, which the libraries in `vendor/` would otherwise print, and which turn into errors once `pedantic_mode` is on (see below).

3. Serve the site with PHP's built-in web server, using the router script that the test rig uses:

        APP_DEBUG=1 PHP_CLI_SERVER_WORKERS=4 php -d error_reporting='E_ALL & ~E_DEPRECATED & ~E_STRICT' -S 127.0.0.1:8080 Tests/rig/router.php

    `Tests/rig/router.php` serves real files as they are and hands every other address to `index.php`, while refusing the folders that must never be served, such as `configuration/` and `data/`. `PHP_CLI_SERVER_WORKERS=4` lets the server answer several requests at once, which matters because a site sometimes sends a request to itself, and with one worker that request waits forever.

    The built-in server is for development only. Do not use it for a real site.

4. Open `http://127.0.0.1:8080/` and sign in. Use the address you gave the installer: it is written to the configuration as the site's address, and links are built from it.

The site is now running from your checkout. A change to a PHP file takes effect on the next request, and Idno rebuilds its compiled container by itself when the code it scans changes. If you ever suspect a stale cache, deleting everything inside `var/cache/` is always safe.

## Turn on the developer settings

Add these lines to `configuration/config.ini`:

    debug = true
    pedantic_mode = true
    loglevel = 4

* `debug` makes error pages show the message and stack trace of an error. Never set it on a public site.
* `pedantic_mode` turns every PHP warning and notice that PHP reports into an exception, so problems show up while you write the code. Deprecation notices are not reported, because the command in step 3 turns them off. If you run PHP without that option, a deprecation from a library becomes an exception.
* `loglevel` is how much Idno logs: 0 nothing, 1 errors, 2 errors and warnings, 3 adds notices and information, 4 adds debugging messages. The default logs everything. Idno writes its log to PHP's error log, which for the built-in server is the terminal it runs in. See [Logs and diagnostics](../install/debugging.md).

The `APP_DEBUG=1` in the server command is a different setting. It puts the Symfony kernel under Idno in debug mode: the routes are checked against their source files on every request, and a page that sets a cache header itself, instead of through `PageContext`, throws an error where you see it instead of logging a warning. `APP_ENV` defaults to `prod`, and you do not need to set it for development. The test rig sets `APP_ENV=test`, which adds test-only routes and stops the site from reaching any server but its own, so do not use it for a site you want to try federation or syndication on.

The [configuration reference](../install/config.md) describes every setting.

## Where your code goes

Put a plugin in its own folder under `IdnoPlugins/`, such as `IdnoPlugins/Recipe/`. Git ignores every folder in `IdnoPlugins/` that Idno does not ship, so your plugin does not appear in `git status` and cannot be committed to Idno by accident. Keep it in its own repository, or somewhere else on disk and use `external_plugin_path` (see [How a plugin is laid out](plugins/index.md#where-idno-finds-plugins)).

A theme goes in `Themes/`. A new plugin is off until an administrator enables it on the plugins page of the administration panel. Start with [Your first plugin](plugins/first-plugin.md).

## Run the tests

The quick tier needs no site and no database. It is for code that uses nothing but PHP:

    composer test:unit

The rest of the suite needs a running copy of the site, because some tests make real requests to it. The test rig provides one, with its own database, on `http://127.0.0.1:8089/`:

    composer test:up
    composer test -- Tests/Kernel
    composer test:down

`composer test:up` starts the rig on SQLite. `composer test -- Tests/Kernel` runs one directory or file; without the path it runs everything, which takes about half an hour. `composer test:down` stops the server and deletes the rig's database and uploads from your system's temporary folder. `composer test:up:mysql` starts the same rig on MySQL 8 in Docker instead, which you need when your change touches SQL, search or the database schema.

The rig is not a development site. It deletes its data, it runs in the test environment, and it writes its own `configuration/config.ini`. Because of that last point it will not start while `configuration/config.ini` is one you made: it refuses rather than replace it. Run the rig in a second checkout (`git worktree add ../idno-tests` and `composer install` there), or move your own file aside while you test. Do not use ports 8089 or, for MySQL, 33306 for anything else.

[Running the tests](testing.md) describes the tiers, the rig and writing a test in full.

## Run console commands

`composer console -- list` shows every command, and `composer console -- idno:upgrade --help` shows one command's options. Idno's own commands start with `idno:`. Symfony's commands are there too, and two are useful when you are learning the code: `debug:router` lists the routes, and `debug:event-dispatcher` lists the listeners of an event. A console command stops after 300 seconds when it is run through Composer, so start a long-running one, such as the queue worker `service-event-queue`, with `php bin/console` instead (see [Running background services](../install/advanced.md)).

## Where next

* [A tour of the codebase](tour.md)
* [Your first plugin](plugins/first-plugin.md)
* [Running the tests](testing.md)
* [Building JavaScript and CSS](build.md)
* [Command line installation](../install/cliinstaller.md)
* [Configuration reference](../install/config.md)
