# Idno

![The Idno logo: the word idno in white on a dark red square](gfx/logos/logo_idno_200.png)

Idno is a social publishing platform that you run yourself. Members publish notes, articles, photos, audio, events,
bookmarks and check-ins on their own domain, and Idno shares them with the rest of the web: it marks every page up for
the IndieWeb (Microformats2, Webmention, Micropub), federates with Mastodon and other Fediverse servers through
ActivityPub, and can send posts to the Atmosphere (Bluesky and the apps built on the AT Protocol). It suits a personal
site or a community of members, and it is written in PHP.

The full documentation is at <https://docs.idno.co/>.

## Get a site running

You need a server with PHP 8.4 or later, MySQL 8.0 or later, MariaDB 10.6 or later, or SQLite, and a web server that can
rewrite addresses (Apache with `.htaccess` files, or nginx or Caddy with the sample configurations in
`warmup/webserver-configs/` and `docker/caddy/`). The
[system requirements](https://docs.idno.co/en/latest/install/requirements/) list the PHP extensions.

1. Get the code and its dependencies. You need [Composer](https://getcomposer.org/):

        git clone https://github.com/idno/idno.git
        cd idno
        composer install

2. Point your web server at the `idno` folder. Idno has to be at the top of a domain or subdomain, such as
   `notes.example.com`, and served over HTTPS.
3. Open your site's address in a browser and follow the four steps of the installer, or, from the `idno` folder, run
   `php bin/console idno:install` to do the same in a terminal.

The installer writes `configuration/config.ini`, creates the database tables, and makes the first account, which is the
site's administrator. Install the site as soon as you have put it online: until it has an administrator, whoever opens it
first can set it up.

[Installation instructions](https://docs.idno.co/en/latest/install/instructions/) covers each step, including shared
hosting and containers, and [the command line installer](https://docs.idno.co/en/latest/install/cliinstaller/) can run
without anyone at the keyboard.

## Keep it running

If your site federates with the Fediverse, run the background worker. It sends webmentions and delivers posts to followers
without making the person who published wait. Add `event_queue = 'AsynchronousQueue'` and your site's address
(`url = 'https://example.com/'`) to `configuration/config.ini`, then keep this command running under systemd or cron:

    php bin/console service-event-queue

[The event queue and periodic execution](https://docs.idno.co/en/latest/install/advanced/) has the systemd unit, the cron
line, and what to do with events that fail.

More for people who run a site:

* [Configuration reference](https://docs.idno.co/en/latest/install/config/): every setting you can put in `config.ini` or the environment
* [Upgrading](https://docs.idno.co/en/latest/install/upgrade/)
* [Logs and diagnostics](https://docs.idno.co/en/latest/install/debugging/)
* [Administering an Idno site](https://docs.idno.co/en/latest/admin/)
* [Writing plugins and themes](https://docs.idno.co/en/latest/developers/)

## Support us

* [Star us on GitHub](https://github.com/idno/idno)
* [Contribute](CONTRIBUTING.md)

## Get support

* Try the open source mailing list: <https://groups.google.com/forum/#!forum/known-dev>

## Community links

* Learn more and sign up to get updates: <https://idno.co>
* Full project documentation: <https://docs.idno.co/>

For details on contributing to the Idno project, please read [CONTRIBUTING.md](CONTRIBUTING.md).

## Contributors

This project exists thanks to all the people who contribute. [[Contribute](CONTRIBUTING.md)].

See [contributors on GitHub](https://github.com/idno/idno/graphs/contributors).

## Copyright and License

Except for included third-party projects, Idno is (c) The Open Community Company LLC.

Unless otherwise stated, Idno is licensed under the Apache Software License 2.0. See [LICENSE](LICENSE) for more information.

Idno logos are (c) Idno, Inc. Permission from Idno, Inc is required to use the Idno name or logo as part of any
project, product, service, domain or company name, except as included in official themes distributed by Idno.

Logos of external services are (c) their respective owners. All rights reserved.

Third party libraries are licensed separately.

### Idno also contains

* Bootstrap, which is distributed under the Apache 2.0 license. Source: https://github.com/twitter/bootstrap
* jQuery, which is distributed under the MIT License. Source: https://github.com/jquery/jquery
* Portions of Symfony, which is distributed under the MIT license.
  * EventDispatcher. Source: https://github.com/symfony/EventDispatcher
  * HttpFoundation. Source: https://github.com/symfony/HttpFoundation
  * Console. Source: https://github.com/symfony/console
* ToroPHP, which is distributed under the MIT License. Source: https://github.com/anandkunal/ToroPHP/
* Fork Awesome, which is distributed under the Open Font License, version 1.1: https://github.com/ForkAwesome/Fork-Awesome
* Steve Clay's AutoP, which is distributed under the MIT License. Source: https://code.google.com/p/mrclay/
* Aaron Parecki's Webmention Client, which is distributed under the Apache 2.0 license. Source: https://github.com/aaronpk/mention-client
* Barnaby Walters's Microformats 2 Parser, which is distributed under the MIT License. Source: https://github.com/indieweb/php-mf2
* Leaflet.js, which is distributed under the BSD 2-Clause License. Source: http://leafletjs.com/ 
* Symfony Mailer, which is distributed under the MIT License. Source: https://github.com/symfony/mailer
* Antwort, an email template which is distributed under the MIT License. Source: https://github.com/internations/antwort
* Mention.js, a Bootstrap user at-mention library, which is distributed under the MIT License. Source: https://github.com/jakiestfu/Mention.js
* Bootstrap Toggle, which is distributed under the MIT License. Source: http://www.bootstraptoggle.com/
* The Paypal Bootstrap Accessibility Plugin, which is distributed under the BSD 3-Clause License. Source: https://github.com/paypal/bootstrap-accessibility-plugin
* HTMLPurifier, which is distributed under the LGPL License. Source: http://htmlpurifier.org
* PHP-OGP, distributed under the GPL2 License. Source: https://github.com/mapkyca/php-ogp

## Thank you

[<img src="https://user-images.githubusercontent.com/624104/52508260-d0daa180-2ba8-11e9-970c-3ef9596f6b4e.png" alt="BrowserStack Logo" width="120">](https://www.browserstack.com/)

Thanks to [BrowserStack](https://www.browserstack.com/) for providing the infrastructure that allows us to test in real browsers.
