# Idno for Developers

This section is for people who want to extend, theme, translate or contribute to Idno. It assumes you know PHP and does not assume you know Idno's code. It is a work in progress, and we welcome contributions: see [the open source community](../community/index.md) for how to get involved.

## Where to start

| You want to | Start here |
|---|---|
| Get a site running on your computer | [Set up a development site](setup.md) |
| Find your way around the code | [A tour of the codebase](tour.md) |
| Write your first plugin | [Your first plugin](plugins/first-plugin.md) |
| Change how a site looks | [Themes](themes/index.md), then [Templates](templating/index.md) |
| Translate Idno or a plugin | [Translating Idno](languages/index.md) |
| Bring a 1.x plugin or theme to 2.0 | [Upgrading a plugin or theme](plugins/upgrading.md) |
| Fix a bug or add a feature to Idno itself | [Contributing](#contributing-to-idno) below |

## Plugins

* [Your first plugin](plugins/first-plugin.md): a recipe content type from nothing, step by step
* [How a plugin is laid out](plugins/index.md): folders, `plugin.ini`, where Idno finds a plugin, turning it on
* [The plugin class](plugins/class.md): `Main` and what it registers
* [Pages and routes](plugins/pages.md): controllers, routes, permissions, an administration settings page
* [Forms and tokens](plugins/forms.md)
* [Services](plugins/services.md): what your classes can ask Idno for
* [Events](plugins/events.md): what happens on the site, and how to listen
* [Console commands](plugins/console.md)
* [Storing and finding data](plugins/data.md) and [Indexed fields](plugins/indexed-fields.md)
* [Settings and admin pages](plugins/settings.md)
* [Files and uploads](plugins/files.md)
* [Sending email](plugins/email.md)
* [Permissions and escaping](plugins/security.md)
* [AT Protocol for plugin authors](plugins/atmosphere.md)
* [Your own records on AT Protocol](plugins/atproto.md)
* [ActivityPub for plugin authors](plugins/activitypub.md)
* [Syndication and webmentions](plugins/syndication.md)
* [Outbound HTTP requests](plugins/http.md)
* [The API and Micropub](plugins/api.md)
* [Upgrading a plugin or theme to Idno 2.0](plugins/upgrading.md)

## Templates, themes and translation

* [Templates](templating/index.md) and [extending them](templating/extending.md)
* [Themes](themes/index.md)
* [Translating Idno](languages/index.md) and [reviewing a translation](languages/reviewing.md)

## Contributing to Idno

* [Building JavaScript and CSS](build.md)
* [Running the tests](testing.md), including [testing a plugin](testing.md#testing-a-plugin)
* [Coding standards](standards.md)
* [Commit messages](commit-messages.md)
* [Submitting a pull request](pull-requests.md)
* [The release checklist](release-checklist.md)
