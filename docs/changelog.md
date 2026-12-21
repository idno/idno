# Changes by Version

This is a list of changes in the self-hosted, open source version of Idno, starting with version 0.6.3.
The project was called Known from 2014 until version 1.6.4, so older entries describe releases made under that name.

Every release since 1.2.2 also has notes, with links to each pull request, on the
[GitHub releases page](https://github.com/idno/idno/releases).

1.99
----
December 21, 2026

The final release of the 1.x line: security fixes for IndieAuth, Micropub and ActivityPub, and two fixes to the Ghost export. Idno 2.0 follows it.

* Security: a like or a reply made through the Micropub endpoint is its member's. The request said who the author was and was believed, so it could name another member of the site; such a request is now refused (400 `invalid_request`), and one that names its own member is stored under that member's profile address. An author elsewhere on the web is accepted as before. A mention that arrived from another page is shown with the name and picture stored with it, never with a member's
* The Ghost export (`ghost-export`) takes each post's status and visibility from the post, instead of marking everything published and public. It still exports only public, published posts
* Security: the Micropub endpoint holds an IndieAuth access token to the scope its member approved. The scope was stored and shown to the member, and never checked, so a client approved only to sign in could publish and delete. Creating a post now needs `create` (or `post`, as it was called), deleting needs `delete`, uploading a file needs `media` or `create`, and a `q=` query needs any Micropub scope; a token without the scope is answered 403 `insufficient_scope` and nothing is changed. A token that was stored with no scope, as earlier versions could issue, works as before: revoke it under "IndiePub" in your account settings if you do not want that. A client that was approved for `create` and also deletes posts must be approved again, for `create delete`; an account added by hand on that settings page has `create media`
* Security: ActivityPub deliveries are accepted only from the actor whose key signed them. The actor named in an activity must be the very actor the signing key belongs to (being an account on the same server is no longer enough), and an actor document is only believed at its own address: one whose `id` is neither the address it was fetched from nor the address that request was redirected to is refused. A key that has an address of its own, as GoToSocial's do, is accepted when the actor it names publishes that key. A delivery whose actor is not an address is refused instead of ending in an error, and a delivery no longer makes the site load every member to find out whom it is for. A follower is stored, and an answer sent, only for the actor whose signature was checked: if that actor's address answers as another actor when it is asked again, the follow is refused
* The Ghost export (`ghost-export`) writes the posts left over after the last full file of 500. They were never written, so a site with fewer than 500 posts got no file at all
* Security: approving an IndieAuth sign-in always signs in the member who approved, at their own address. The approval took the address to vouch for from the form, checking only that it was on this site, and sent the code to any address when no client was named. A request that names another member is now refused, and so is one without a client and a return address that are web addresses on the same host. On a site with several members, a client given the site's address is now told the member's profile address instead of the site's
* Security: an IndieAuth sign-in code is only sent to a return address with the same scheme, host and port as the client (a missing port is the scheme's own), and neither address may have a user or password part, a fragment, a backslash, a space or a control character: programs can disagree about which host such an address names. The sign-in page also checks the requested address the way the approval does (the member's own address or the site's), and no longer puts that address on its refusal page unescaped

1.9
---
November 28, 2026

The last release of the 1.x line, and the first in nine months. It brings a new theme and new plugins, a long list
of security fixes, and much more reliable federation. **Read the [upgrade notes](install/upgrade.md) before you
upgrade**: PHP 8.3 is now required, sample web server configurations have new rules to copy in, and a setting
turned off in an environment variable with a word such as `false` is now really off, which changes what a site
does if it was running with the setting on without knowing it. Authors of plugins and themes should read [the changes for plugin and
theme authors](developers/plugins/changes.md).

### Requirements

* PHP 8.3 or later is now required
* The MongoDB driver was upgraded to version 2 and is now an optional dependency

### New

* New Twenty26 theme, built with Tailwind CSS instead of Bootstrap, with a Tiptap editor
* New Atmosphere plugin (first called StandardSiteSync), which saves a member's posts to their own AT Protocol PDS: articles as standard.site documents, status updates, videos and audio as records of their own (`co.idno.feed.*`), and as Bluesky posts only if the member asks. A site that enabled it under the old name keeps it enabled; members who had connected an account must connect again
* New Portfolios plugin: members collect their own posts into named, ordered lists (draft or published) at `/profile/<handle>/portfolios`, add and remove posts from the "More" menu of a post, and show published portfolios from their profile
* New Video plugin: post a video on YouTube, Vimeo, Dailymotion or TikTok, on a PeerTube or Loops site, or in a Bluesky post, by its address. Administrators can turn the open services off or block hosts at `/admin/video`
* New Moderation plugin: members report posts, comments and people from the "More" menu, and administrators work through the reports in a queue, where they can dismiss a report, take content down or ban a member
* Email: a settings page for sending through a mail service (SMTP with STARTTLS or TLS, with the values for common services and a test mail), and every mail the site sends has one design, built for mail clients and their dark modes
* Invitations: administrators invite people from the Users page as members or administrators, see the invitations that are pending and send them again, also on a private site
* The installer was rebuilt: it takes a database port, checks the upload folder that was typed, and writes a configuration that reads back exactly as entered; the first account made is the site's administrator
* The Twenty26 side navigation marks the current page
* Every post has a "More" menu with "Copy link"; plugins add items to it through `content/menu/items`
* IndieAuth supports PKCE (`S256`), and no longer issues an access token when a client asked only to authenticate (no scope)
* The language tools (formerly the separate known-language-tools package) are part of core
* Documentation: a new guide to administering a site, a complete configuration reference, and a rebuilt developer guide with a plugin tutorial, a tour of the codebase and reference pages for entities, events, templates and themes

### Changed

* Deleting an account (Administration, Users) now removes what the member posted, and is safe to interrupt: the account is closed first, so nobody can sign in to it by any way and its profile and posts are hidden from everybody but administrators; its content is then removed piece by piece, by the queue worker where there is one, and the Users page shows an account that is being deleted and offers "Continue deleting". Pages, access groups and invitations the account made for the site are kept. With ActivityPub, followers' servers are sent one `Delete` of the actor instead of one for each post. The username of a deleted account is kept back until an administrator releases it on the Users page
* A private site ("walled garden") no longer federates: its ActivityPub addresses answer "not found", it sends no deliveries, webmentions or WebSub pings, and the Atmosphere plugin writes nothing to members' PDSes and names nobody's AT Protocol identity. Followers are kept. [Private sites](admin/private-sites.md) lists exactly what stops while a site is private and what a member can still send
* Every kind of post (articles, photos, audio and video, bookmarks, events, RSVPs and check-ins, as status updates already did) sends its webmentions through the event queue, so saving a post with many links no longer waits for each linked site. Deleting a draft no longer sends a webmention to the pages it linked to, and one linked page that fails no longer stops the webmentions to the others
* The webmention endpoint checks the target before it fetches anything: it must be a page or post of this site that a visitor may read, so a mention of an address that names nothing costs no request to the sender's site. A refusal is sent as JSON, and a mention is handled as a visitor's even when the request carries a member's cookie
* ActivityPub: a site without the asynchronous event queue no longer logs, on every request, that federation is disabled. It was not: such a site accepts follows and delivers posts, inside the request of the member who published. The log now says so once for each post delivered that way, and the ActivityPub administration page explains what that costs and how to deliver in the background instead
* The row of post kinds above a member's posts on their profile (All, Status updates, Photos...) is one consistent control in the built-in theme, lines up with the cards and wraps on a phone. On a profile, "Status updates" lists a member's replies as well as their notes
* A site at a `www.` address now also finds the per-domain configuration file named for its host without `www.` (`configuration/example.com.ini`). A file named with `www.` is still read, and is the only one read when both exist
* Link previews are fetched by the server instead of the browser
* Core's translations are in the gettext domain `idno`, like their template `idno.pot`. A catalogue compiled as `known.mo` is still read, so a translated site needs nothing done
* The protocol that tells a hub about new posts is called WebSub throughout, as the W3C names it. Nothing changes for a site, its hub or its subscriptions
* TinyMCE upgraded to version 8
* Tests run in GitHub Actions against MySQL and MongoDB

### Security

* Cross-site scripting: the tags of a post, the page description in the Open Graph tags, and values from other sites (h-cards, link previews, annotations, RSVPs, bookmarks) are escaped where they are printed, in posts already stored as well
* Requests to addresses that members or other sites supply (the follow bookmarklet, the share page, a bookmark's title, the page a reply is to, a followed person's feed and hub, webmentions and ActivityPub) refuse the site's own machine and private networks, at every redirect. Outbound requests verify TLS certificates. The hub the site itself is configured to ping is unchanged
* The command-line scripts answer a web request with "not found" before they load anything, and every shipped web server configuration refuses `configuration/`, `Uploads/`, `Tests/`, `docs/`, those scripts and the PHP files under `vendor/`. On nginx, an uploaded picture could be downloaded straight from `Uploads/`, skipping the access rules of its post. A site that copied a sample configuration needs to add the new rules
* The folders plugins are loaded from (`external_plugin_path` and `directloadplugins`) are read from `config.ini`, the per-domain file or the environment only, never from the database
* Credentials stay out of the log and the error mail: signatures, access tokens, form tokens, the site secret and session ids are no longer logged, and token-like parameters of an address are replaced with `[redacted]`. API signatures are compared in constant time, and a member with no API key can't be signed in as. The session cookie has `SameSite=Lax`
* API keys and access tokens reach less: a signed API request is refused on the account pages under `/account/`, a Micropub access token works at the Micropub endpoint only, an API request leaves no session behind, and neither ever counts as an administrator. Micropub can no longer delete an account
* IndieAuth codes and access tokens are made from the system's random source, codes expire after ten minutes and work once. Tokens already issued keep working
* ActivityPub deliveries are refused unless their signature covers the request target, host, date and body digest, and actor spoofing is prevented
* Drafts and private posts: a draft is no longer readable by its address when its access is public, and on a private site a file that belongs to a post or a member is refused to a visitor who is not signed in
* Changing the password or email address of an account needs its current password, and the user search is for administrators only
* Administrators can't remove their own rights or account on the Users page, nor those of the last administrator
* A check-in whose location is protected no longer names the place anywhere a visitor or another server can read it
* A webmention can no longer replace or imitate a comment made on the site
* Invitations: one invitation makes exactly one account, a new role gives it a new link, an administrator's invitation lapses when its sender stops being an administrator, and the registration page no longer gives the invitation's code in its JSON form
* A form field or JSON value sent as an array can no longer change or drop the condition of a database lookup
* An action link (`Actions::createLink()`) made with the `method` option `PUT` or `DELETE` was sent by the browser as a GET, with its form token in the address. Its form is now always sent as a POST
* An account that is being deleted, or a banned member, is no longer used to act for the site: to sign its requests to other ActivityPub servers, to be mailed moderation reports, or to name the site's AT Protocol publication
* A PUT or DELETE request with no valid form token is refused with the 403 page instead of the error page and a mail to the administrators
* Error pages and JSON error responses show file names, stack traces and technical messages only when `debug` is set. The Diagnostics report and a site export's `config.json` hide passwords, secrets and the credentials in addresses, whatever characters they hold, and the export archive is served to administrators only. If you shared a Diagnostics report from a site configured through environment variables, change the secrets that were in it
* Fixes for an open redirect and for a CSRF bypass, and the site no longer fetches messages from the project's server to show its administrator

### Fixed

* A setting turned off in an environment variable being read as on: an `IDNO_` or `KNOWN_` variable set to `false`, `off`, `no`, `none` or `null`, in any letter case, counted as on, because any value but an empty one or `0` did. These words now mean what they mean in `config.ini`, and a password, key or token is always read as the text that was set. A site that set a switch this way, such as `IDNO_WALLED_GARDEN=false`, has been running with it on, and behaves differently once upgraded: see the upgrade notes
* A status update posted from the compose form of the built-in theme being stored as a reply, because the form always sends its "Reply to a site" field. Posts already stored that way are left as they are
* "Make admin", "Block" and "Delete" on the administrators' Users page doing nothing in the built-in theme
* The administrators' Users page answering with an error page when an action named something that is not a member
* Posts with emoji and other multi-byte text failing to save or to be found in search on MySQL
* Addresses of posts whose title has accented letters not working on some servers
* Tags losing characters when a post was saved (`<3`, emoji joined from several), and a post's tags not being found by search on MySQL
* A like, a reply or a webmention on a post sending an `Update` to every follower and writing the post to the member's PDS again
* An edited post being reported as unchanged (`304 Not Modified`) to a reader holding an older copy
* Following people through a WebSub hub: a second follow failed and unfollowing was never confirmed. An https hub is given a secret for each subscription, and its deliveries must be signed
* Following a person with the bookmarklet ending with the error page after the follow had been saved
* Deleting a post that is already gone showing the error page and mailing the administrators; Micropub `delete` answering with a server error and refusing a post's own owner
* Photo posts being saved without their photo when the upload was too large; the form now says what the limits are
* The language of a request being English for a browser that asks for a single language
* Account email addresses appearing in the data drawn for profiles and posts
* Mail linking to an `http` address of an `https` site when the request that sent it came over plain http or from the queue
* ActivityPub: a post as other servers fetch it is the post its followers were sent, and a quote of a post shows for everybody on other servers, not only the person who quoted it
* Posting forms: cancel buttons, saving drafts and reply-to links; webmention parsing of h-feeds; the asynchronous queue losing its MySQL connection; the WebSub challenge response and range requests for files

### Removed

* The feed reader (`/following/`, `/stream/`), which could not follow a feed on PHP 8. Following a person is unchanged, and no data is deleted
* The Bridgy plugin, which only knew Twitter and Facebook. A site that had it enabled loads without it
* The `wayback_machine` setting, which nothing read, and the `CLOUDCUBE_*` and `IDNO_AWS_S3_*` variables, which pointed uploads at a file system Idno does not have

1.6.4
-----
February 28, 2026

* The project is now called Idno again. The command line tool is `idno.php`, and environment variables, constants and HTTP headers start with `IDNO_` or `X-IDNO-`. The Known names (`known.php`, `KNOWN_*`, `X-KNOWN-*`) still work
* ActivityPub: fixed follow acceptance, including with Ghost and other Fedify-based servers
* ActivityPub: support for quote posts (FEP-044f), so that Mastodon users can quote posts
* ActivityPub: fixed Webfinger responses, the outbox, and follower counts
* ActivityPub now requires the asynchronous event queue
* Removed the notifications system
* Export: fixed memory problems and error handling, and added WordPress WXR export
* Fixed several webmention parsing bugs, including self-mention detection and photo alt text
* Fixed asynchronous queue failures, including an infinite loop
* Security: fixed a CSRF bypass that allowed unauthenticated requests through the URL unfurl endpoint
* Security: stricter validation of imported images and templates

1.6.3
-----
February 13, 2026

* New ActivityPub plugin: follow an Idno site from Mastodon and other Fediverse software
* Security: fixed vulnerabilities in password reset
* Docker setup for local development, with optional Tailscale support
* Fixed PHP deprecation warnings
* Removed the remaining PostgreSQL documentation
* Library upgrades, including TinyMCE 7, Twig and Symfony 7 components

1.6.2
-----
January 2, 2024

* Stability improvements for PHP 8.2 and later
* The bundled plugins and themes are back in the main repository
* Set the URL of an image to use as the default social sharing preview
* Removed Web Monetization and Coil support
* Removed the image proxy
* Security: fixed a cross-site scripting issue with uploaded GIFs
* Library upgrades

1.5
---
June 2, 2023

The first release in three years.

* PHP 8.1 or later is now required
* PostgreSQL support was removed from core
* TinyMCE upgraded to version 6
* New Black theme
* Uploaded images are always served with an image content type, and malicious files are filtered more strictly
* Alt text on icons and user pictures in the default theme
* Shorter, tidier profile links
* Fixed webmentions to URLs with fragments
* Added SECURITY.md, with instructions for reporting vulnerabilities
* Modernized the JavaScript and CSS build
* Release zip files include all libraries, so Composer is not needed to run them

1.2.2
-----
June 11, 2020

* PHP 7.2 or later is now required, along with the GD extension
* Search text and entity metadata are stored in their own database tables
* New date and time picker
* Embeds for archive.org and BitChute, and lazy loading of embedded images
* Tag pages are marked up as h-feeds
* Email notifications have a preview line (preheader)
* An OAuth client and JSON Web Token support for API authentication
* More of the interface can be translated
* Docker container for development

1.0.0
-----
October 27, 2019

* PHP 7.1 or later is now required
* Libraries are installed with Composer
* Translations use gettext
* Templates can be written in Twig as well as PHP
* Command line installer and console tools
* JSON Feed output
* JSON-LD structured data in pages
* OAuth2 server
* Asynchronous event queue
* Pluggable statistics on the admin dashboard
* Removed SQLite support
* Removed AMP support and fragmentions

0.9.9
-----
May 15, 2017

* A simpler user registration experience
* Fixed image preview rotation
* Removed Convoy
* Improved indieweb support
* Improved migration support
* Advanced access control internal API
* Design and layout fixes
* Better error pages
* Support for PHP 7
* Deprecated support for MongoDB
* Countless fixes and speed improvements in the background

0.9.2
-----
April 23, 2016

* Any theme can be single or multi-user
* Improved UI when replying to tweets
* Improved support for non-Latin URLs
* Better audio UI
* Support "delete" webmentions
* Improved support for receiving indieweb RSVPs
* Database speed and efficiency enhancements
* Better support for embedding YouTube videos
* Numerous back-end fixes and improvements

0.9.1
-----
February 20, 2016

* Notifications
* Improved webmention support
* Improved RSS feed import
* WebSub now pings the homepage
* Improved MongoDB compatibility
* Fixed a bug with some hashtag links
* Fixed an issue with APC caching detection
* Logging interface is now PSR-3 compatible

0.9.0.4
-------
February 6, 2016

* Improved user registration page and onboarding flow
* Cleaned up some text pages
* Fixed an issue where you couldn't change back to the default theme
* Fixed a compatibility issue with Photos on PHP 5.4
* Removed an EXIF error message
* Retroactive POSSE
* MongoDB fix for newer MongoDB versions
* Updated diagnostics
* Ability to shush notifications from certain domains
* Minor default theme style changes

0.9
---
February 2, 2016

* Significantly faster performance
* Twitter card support
* Support for non-Latin characters in post URLs and hashtags
* Character count in status updates is now safe for Twitter URLs
* Choose between a number of permalink URL styles
* Export RSS for import into WordPress
* Import WordPress comments
* Improved search
* Improved autosave
* Improved bookmarks and bookmarklet
* Improved indiepub and webmention functionality
* Improved notifications
* Navigation style fixes
* Reliability improvements when posting long pieces
* Fixed an issue where pressing "cancel" could close the window
* Syndicated photos no longer list "untitled" in syndicated version when title is not set

0.8.5
-----
October 13, 2015

* Experimental AMP support! See http://ampproject.org for more details
* Better support for embedded content
* A slew of indieweb improvements, including upgraded micropub support for actions like likes and reshares
* A command line tool (with extensible plugin interface) to automatically create a config.ini file, among other things
* Themes now take template precedence over plugins - so a theme can create a new style for a plugin-provided feature
* Idno now works better under FastCGI on some shared hosts
* Lots of API fixes and consistency changes under the hood

0.8.4
-----
September 28, 2015

* See who you've invited to Idno, and resend or rescind invitations
* Hashtag linking improvements
* Added support for SIP, Bitcoin and Spotify profile fields
* SVG upload support
* Numerous interface improvements
* Fixed aggressive caching of Idno posts
* Assorted API fixes and improvements
* Introduced HTML purifier component
* Webmentions no longer strip HTML

0.8.3.1
-------
August 19, 2015

* Fixing a bug with account settings

0.8.3
-----
August 18, 2015

* Block users by email address
* Fixes a bug with per-item access permissions in location check-ins
* Improved Convoy display for syndicated content
* Most content types now have a rich text editor
* Improved brid.gy interactions
* Improved audio player display
* Improved RSS feed display
* Fixed an issue with saving configuration
* Experimental Postgres support
* Such dogeon support so removed wow

0.8.2
-----
July 22, 2015

* Fixes a bug with pagination in subdirectory installations
* Experimental support for SQLite as a database engine

0.8.1
-----
July 21, 2015

* Corrected an issue with subdirectory installations

0.8
---
July 21, 2015

It's been a while! Additions and fixes include:

* Per-site access permissions. Want to keep just this one post private? Now you can.
* Much better accessibility for screen readers and mobility-impaired users.
* The bookmark tool handles page titles more intelligently.
* Support for non-Latin characters in hashtags.
* You can reply to multiple Twitter accounts more easily.
* The public comment form is more robot-proof.
* An upgraded, all-new interface framework using Bootstrap 3 and the latest Font Awesome fonts.
* You can now install Idno in a subdirectory.
* The installer now does more checking to make sure you have the right server configuration.
* A handy diagnostics tool to give you more information if something's gone wrong with your installation.
* Developers have access to more tests.

0.7.8.5.1
---------
May 16, 2015

* Correcting an issue with accented characters in page slugs

0.7.8.5
-------
May 16, 2015

* Better tag support, including for short tags
* Fixed an issue with hashtags containing numbers
* Native MongoDB notifications
* Improved brid.gy integration
* Fixed issue with login forwarding on walled garden sites

0.7.8
-----
May 4, 2015

* Hashtags now handle unicode character sets
* Improved WebSub handling
* Installation now detects rewrite rule support more reliably
* Sessions do not persist between http and https
* Site URL in public comments is now optional
* Better mobile Twitter URL support
* Internal web client is more configurable
* Object annotations are included in JSON
* Bookmarks syndicate to Twitter
* Included tweets auto-embed in status updates
* Includes Vagrant and Ansible configuration files

0.7.7.1
-------
April 10, 2015

* Corrected brid.gy connection flow

0.7.7
-----
April 9, 2015

* More consistent publishing flow
* Introducing Convoy for easier social media connections
* Faster database access for some tasks
* Introducing getStaticURL for static resources (eg for use with CDNs)

0.7.6
-----
March 31, 2015

* Better bookmark page title handling (again!)
* Improved session handling
* Thumbnails are higher quality
* Further improvement to Open Graph tag handling
* Improvement to WebSub HTTP headers
* A number of fixes across plugins
* Experimental release of WordPress importer

0.7.5
-----
March 2, 2015

* Better bookmark page title handling
* Improved username matching
* Improved email handling
* Exports better SQL
* Import from external blogging platforms like Blogger
* Source code highlighting
* Simpler link to brid.gy
* More efficient user session handling
* Better syndication workflow
* Improved open graph tag handling

0.7.1
-----
February 8, 2015

* Improved support for root-level domains
* Fixed bug with HTML pasted from other sources

0.7
---
January 31, 2015

* Infinite accounts per syndication service
* Static pages
* Webhooks
* Improved interface when AdBlock Plus is used
* Changed rich text editor to TinyMCE
* Introducing the Uploads folder, for easier installation / configuration
* Introducing prerequisite plugins, which are always loaded first
* Webmention client now uses internal web services API
* Improved export format
* Improved session user storage
* Numerous internal API and interface improvements

0.6.5
-----
November 24, 2014

* API improvements
* Cleaner hashtag and username parsing
* WebSub implemented by default
* KML output template
* Delete users from the user admin panel
* Better button behavior when saving content
* Authentication can be overridden and extended by plugins
* Framework for syndicating to multiple accounts on the same service
* Installer is more compatible with shared hosts like Arvixe (and easier overall)
* More compatible with sites that switch to using HTTPS
* Better compatibility with brid.gy
* Better compatibility with Amazon Elastic Beanstalk
* .htaccess is more compatible with a wider range of hosts

0.6.4
-----
October 27, 2014

* Export your data
* Improved session handling, particularly for MongoDB installations
* .htaccess is now more compatible with shared hosts like Dreamhost and GoDaddy
* Fewer system requirements for installation
* No need for 'http://' in profile URLs
* Improved Micropub support
* More efficient file interface
* Some style improvements, particularly with input fields
* Bookmarklet now opens in a new page
* Removed humans.txt
* More traditional array and other internal syntax
* Additional stability and speed improvements

0.6.3
-----
September 23, 2014
