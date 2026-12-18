# Idno documentation

[Idno](https://idno.co) is a social publishing platform that you run yourself. People publish notes, articles, photos,
audio, events and more on a site they own, and Idno shares those posts with the rest of the web, including Mastodon and
other Fediverse servers. A site can belong to one person or to a whole community.

This is the documentation for the project. Start with the part that matches what you are doing.

## If you are installing Idno

[Installing and upgrading Idno](install/index.md) takes you from an empty server to a running site, and then keeps it
running. These are the pages most people need first:

* [System requirements](install/requirements.md): what the server needs
* [Installation instructions](install/instructions.md): the installer in your browser, on shared hosting or by hand
* [Command line installation](install/cliinstaller.md): the same installation in one command, which can run unattended
* [Upgrading Idno](install/upgrade.md): what to do, and what you will see, when a new version arrives

## If you are running a site

Once the site is up, [Administering an Idno site](admin/index.md) shows you the administration pages: the site's
settings, members and invitations, email, private sites, plugins and themes, and moderation.

Behind those pages are the settings only the server's owner can change. The
[configuration reference](install/config.md) lists all of them, the
[event queue page](install/advanced.md) shows how to run background work, and
[logs and diagnostics](install/debugging.md) is where to look when something goes wrong. [Plugins](plugins/index.md)
describes what the bundled and community plugins add to a site.

## If you are writing a plugin or a theme

[Idno for developers](developers/index.md) explains how a plugin is laid out, how it adds pages, forms, services and
console commands, how templates and themes work, and how to translate Idno. It also covers building the front end,
running the tests and sending a pull request.

## About the project

* [About the Idno open source community](community/index.md): how to take part, and our anti-harassment policy
* [What's new in Idno?](changelog.md): the changes in each release
