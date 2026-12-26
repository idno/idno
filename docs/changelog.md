# Changes by Version

This is a list of changes in the self-hosted, open source version of Idno, starting with version 0.6.3.
The project was called Known from 2014 until version 1.6.4, so older entries describe releases made under that name.

Every release since 1.2.2 also has notes, with links to each pull request, on the
[GitHub releases page](https://github.com/idno/idno/releases).

2.0.0-rc1
---------
December 21, 2026

The first release candidate of Idno 2.0. Read [Upgrading Idno](install/upgrade.md) before you move a 1.x site to it.

* The links on a member's profile are a row of rounded buttons, each with the website's own icon (fetched once by the site and kept, so visitors' browsers never contact the other website), and links in a profile's description are coloured as links.
* A site that came from MongoDB can give its older photo posts their pictures back: `php bin/console idno:photos:repair-attachments` (try `--dry-run` first). A release in 2017 saved those posts without the link to their picture, so they showed a thumbnail or nothing; the command finds each picture among the stored files and leaves any post it cannot be sure of. See [Upgrading Idno](install/upgrade.md).
* A new password needs at least 10 characters wherever one is chosen: registration, a password reset and the account settings now ask for what the installer always did (they accepted 7). Passwords people already have keep working. For plugin authors: the number is `Idno\Security\Passwords::MIN_LENGTH`, and a listener of `user/password/checkstrength` can still change the answer.
* AT Protocol: the first article written to a member's account also writes the publication record it belongs to, and the record is written again when the site's name, description or address changes. Before, only **Sync all my posts** wrote it.
* An uploaded picture is stored with its width and height (they were measured and then dropped), and a thumbnail that could not be stored is no thumbnail instead of a broken address.
* A fatal PHP error on PHP 8.5 shows the site's error page (the page came back empty).
* Text with a long word in it no longer carries a stray `</wbr>` in its HTML (some systems' XML library wrote one).
* A photo is stored under a random name instead of the name it had on your device, so that name is no longer part of the picture's public address, and two photos of one post with the same name each keep their own thumbnail. Photos already on the site keep their addresses.
* The `.htaccess` that comes with Idno is written for Apache 2.4 (`Require all denied`), so a new site on Apache 2.4 works without `mod_access_compat` or copying a file. Apache 2.2 is no longer supported; `warmup/webserver-configs/htaccess-2.4.dist` is gone, and `htaccess.dist` is the one sample.
* `IDNO_DATABASE_URL`, `IDNO_UPLOAD_PATH` and the `IDNO_AWS_S3_*` variables work where PHP leaves `$_ENV` empty (its production settings, the Docker image): they are read from the server's environment too.
* ActivityPub: a post written as a draft and published later reaches followers as a new post (it was sent as an edit of a post their servers had never received, which they ignore). A post that is made private, or taken back to a draft, is deleted from the servers it was sent to.
* For plugin authors: the `updated` event carries `was_public`, whether the post was published and readable by everybody before the save.
* Security: a PHP file inside `vendor/` is refused when it is asked for by its address. **Copy the new rule into your web server configuration if you keep your own** (`RewriteRule ^vendor/.*\.php$ - [F,NC]` on Apache; the samples in `warmup/webserver-configs/` have the nginx and Caddy forms).
* The Micropub endpoint no longer writes what a request carried to the debug log.
* A video embedded in the text of a post is as wide as the post and keeps its shape on a small screen.
* A Micropub delete that is refused is a Micropub error. `action=delete` of a post that is not there, or one that the token's member did not write (an account's address included), answered with a server error (a 500 page); it is now `400 not_found` or `403 forbidden` as a Micropub client expects.
* The delete page of a post that is not there is sent away. Opening `/status/delete/<id>` (and the like, photo, media, event, RSVP and static page delete pages) for an id that names nothing, or a post the member may not read, was a server error and a mail to the administrators; it is sent back as the other delete pages send a missing post away.
* Switching a plugin on or off tells a running queue worker to start again, so the first post after enabling a plugin such as Atmosphere is syndicated instead of being skipped until the worker's next restart.
* An RSVP reaches your AT Protocol account even when it is sent there before its event: the event is written first.
* A check-in whose location you protected is updated on your AT Protocol account with the exact place when the 24 hours end (on a site that runs the queue worker).
* "Are you sure?" questions (deleting a post, revoking a key, disconnecting an account) are asked in the site's own box instead of the browser's.
* A comment that names a member with an @ links to their profile.
* The site's RSS feeds no longer carry a stray `##KNOWNFEEDITEMS##` comment; only the export file has it.
* The choices above a form opened from the share bookmarklet (Share, Reply, Bookmark, RSVP) are a row of buttons, and each opens the right form. The Following page matches the other account pages.
* An RSVP post shows its answer as a label ("Going", "Maybe", "Can't go") before the note. A bookmark, a like and a repost show their icon again, a check-in shows its address under the title, and the "not found" and "gone" pages match the rest of the site, with a button back to the home page. The menu says "Sign in", as the sign-in page does.
* What other servers receive for each kind of post is now complete: an audio or video post goes out with its title and its file attached, a photo with its description and its pictures, a check-in with its "Checked into" line, an event with its start and end time and place, an RSVP with its answer, and a bookmark with its description and a link named by the page's title. Static pages and records that are not posts are no longer sent to other servers or listed in a member's outbox, and scripts and event-handler attributes stored in a post's text never go out.
* A photo is now written to a member's AT Protocol account as a photo record (`co.idno.feed.photo`) with its pictures and their alt text, and, for a member who chose Bluesky posts, as a Bluesky post with up to four of its pictures. The pictures are read from your site's own files and sent to the member's account, so nothing is fetched from your site's address; a picture over Bluesky's 2 MB limit goes as its largest thumbnail that fits. The standard.site document an earlier version wrote for a photo is removed the next time the photo is saved or synced. Run **Sync all my posts** to bring earlier photos across.
* What is written to a member's AT Protocol account is now decided by each kind of post, and bookmarks, check-ins, events, RSVPs and static pages are no longer written there as standard.site documents. Records of these that an earlier version wrote are removed from the member's account the next time the post is saved. Statuses, videos, audio and articles are written as before.
* The administrator's full archive now holds every file in the site's file store: members' profile pictures, photo thumbnails and uploads that no post holds (such as Micropub media) were left out before. Earlier archives are never included in a new one. The archive's root file is now `idno.json` (it was `known.json`).
* A new site has no WebSub hub. It used to advertise, and tell about every new post, a hub run by a third party that its owner never chose. Set one on the Site settings page if you want one; a site that has saved a hub keeps it. Pages and feeds with no hub no longer lose the webmention `Link` headers, which were only sent when a hub was set. An upgraded 1.x site that still had that hub stored (it was filled in for every site) has it cleared by the upgrade; a hub you chose yourself is kept.
* Pages no longer name a third party as the OpenID server of the site: the two OpenID 2 delegation links that IndiePub put in every page are gone. The IndieAuth, token and Micropub links, which point at the site itself, stay.
* The head of every page links to the JSON feed (`content/all?_t=json`) as its JSON alternate; it pointed at the RSS feed.
* An empty required text box in a post's form now says that it is required, beside the box, instead of only moving the cursor into it.
* A banned member who signs in with the right password is told the sign-in did not work (the message a wrong password gets), instead of being shown the form again with no word. The page does not say the account is banned.
* The administrator's user search finds a member by a part of their email address or username, as well as of their name, and says when nobody matches.
* The web installer asks for the site's name; it no longer accepts an empty one.
* The administrator's RSS export (and a member's own) is sent as `application/rss+xml`, like the site's feeds, not `text/rss`.
* Saving the Site settings or the Webhooks says that they were saved.
* A moderation case whose content was deleted permanently now shows "Deleted permanently", not "Content removed", in the lists and on the member's record.
* Connecting an Atmosphere account with something that is not a handle says so in plain words, instead of "Failed to start authentication".
* ActivityPub and Atmosphere are listed as made by Idno on the Plugins page. The statistics page no longer lists the class of stored replies when the site holds none.
* Each picture of a photo post has its own alt text: a field under the picture in the photo form, for the pictures you add and the ones the post already has. It is the picture's `alt` on the site, its description on the fediverse and its alt text on Bluesky and in the photo record. A picture with none is sent with none; the post's description is no longer used in its place.
* The photo form shows a post's pictures as a strip of tiles: choose several at once, add more, take one out before you publish, and select a tile to see it large and describe it. It replaces the ten separate "add photo" fields.
* A photo post with several pictures shows them as a carousel, on its own page and in a stream: one picture at a time in a square frame, shown whole, with previous and next buttons, swiping, the arrow keys, and a row of dots that shows which picture you are on and takes you to the picture whose dot you choose (a screen reader is told "Picture 2 of 5"). It used to stack the pictures down the page, and a stream showed the first five. A post with one picture looks as it did.
* The event form puts the description below the details, starts a new event in the time zone of the browser it is written in, and marks the end time as optional.
* The security policy (`SECURITY.md`) is rewritten: private reports through GitHub, which versions get fixes, and what to expect after a report.
* With the Atmosphere plugin, an audio post whose file is replaced by a video is written as a video (it stopped being kept in step), and is no longer an episode of the podcast series.
* With the Atmosphere plugin, events, RSVPs and bookmarks are saved to a member's AT Protocol account in the shared community lexicons (`community.lexicon.calendar.event`, `.rsvp` and `community.lexicon.bookmarks.bookmark`), so calendar and bookmark apps on the network can read them, and a check-in is saved as `co.idno.feed.checkin`. A protected check-in is saved without its place.
* A plugin can save its own kind of record to the AT Protocol, in its own lexicon or a shared one: its content type names the collection and the fields, and Atmosphere writes, replaces and removes the record. See "Your own records on AT Protocol" in Idno for Developers.
* A reply shows the post it answers, quoted above it with its author. A post on the same site is shown only to readers who may read it; a page on another site is read once, in the background, and kept with the reply.
* A reply, like, share or RSVP to a post on the same site appears under that post as soon as it is saved, and goes when it is deleted. The site no longer sends itself a webmention for it, so this also works on a private site and on a site other servers cannot reach. A plugin's content type says what it is to the pages it links to with `Entity::responseProperties()`.
* An event is laid out as an event: its date on a calendar tile, when and where as rows, the time also in the reader's own time zone, and an **Add to calendar** menu (Google Calendar, Apple Calendar, Outlook.com, Microsoft 365, Yahoo Calendar, or a calendar file). A signed-in member who is not the organizer answers with **Going**, **Maybe** or **Can't go** under the event, which makes or changes their RSVP post. The answers to an event are shown as one group for each answer, with a count that opens the list of names.
* The likes of a post are shown together, above its comments, instead of one row for each like among them. One or two people are named ("Ada and Grace liked this post"); three or more are one name and a count ("Ada and 3 more people liked this post"). Choose the line to open the list of everyone, with each person's picture, name, date and site, and **Delete** for those who may remove a like. It opens with the keyboard and without scripts, every like is still in the page's Microformats (`p-like h-cite`, with the author's `h-card`) whether the list is open or not, and the count beside the star agrees with it. The page of a post's responses (`/annotations/`) groups them the same way.
* A picture in a Bluesky post says its width and height, so apps keep room of the right shape for it while it loads.

* The default site icon is the Idno logo. A site that shows no member's picture and has no icon of its own had the old Known mark as its browser icon, its home-screen icons, the icons of its web app manifest and the picture a shared link falls back to. The files keep their names in `gfx/logos/`.
* Security: a static page's body is cleaned like a post's. Scripts, event-handler attributes and `javascript:` addresses in it are no longer served to visitors; headings, links, images and formatting stay.
* Security: a private site takes invitations only. With "Make site private" on, the sign-up page and the sign-up itself need a valid invitation even if "Allow registration" is also on, and the Site settings page says so.
* The page a visitor of a private site is refused with has the site's name as its title, and no longer advertises feeds, a webmention endpoint, Micropub or IndieAuth to someone who cannot use them.
* The administration's About page shows the Idno logo.
* Upgrading a 1.x site on MySQL 8.4 or later works. Those servers refused to rename the old tables (error 6125, "Failed to add the foreign key constraint") because two of them (`site` and `config`) have foreign keys from their `_metadata` and `_search` tables to a column that is not unique. The upgrade now drops those internal foreign keys of the old tables, only on a server that refuses them, just before it renames them to `legacy_`; no row is changed, and MySQL 8.0 and MariaDB keep the old tables as they were.
* Security: a like or a reply made through the Micropub endpoint is its member's. The request said who the author was and was believed, so it could name another member of the site; such a request is now refused (400 `invalid_request`), and one that names its own member is stored under that member's profile address. An author elsewhere on the web is accepted as before. A mention that arrived from another page is shown with the name and picture stored with it, never with a member's
* The Ghost export (`ghost-export`) takes each post's status and visibility from the post, instead of marking everything published and public. It still exports only public, published posts
* The Ghost export (`ghost-export`) writes the posts left over after the last full file of 500. They were never written, so a site with fewer than 500 posts got no file at all
* Files in object storage (Amazon S3 or any S3-compatible service) are a supported way to keep a site's uploads: set `uploadpath` to `s3://<bucket>/<prefix>/`, with `aws_region`, `aws_key` and `aws_secret`, and for another service than AWS `aws_endpoint` and `aws_path_style`. See [Keeping files in object storage](install/object_storage.md).
  * The bucket stays private: every file is still served by the site after its access check. By default no ACL is sent with a write (`aws_acl = private` sends one), so buckets with ACLs turned off work. A file is at most 5 GB. When the store cannot be reached the site answers with a 503 page, not "not found", and removes nothing.
  * The Diagnostics page, the installer and the upgrade check the store: they write, read and delete one small object and say in a sentence why it could not (never a key or the bucket's address). The installer checks before it writes anything. The upgrade reads a 1.x site's bucket where it is, says why when the bucket cannot be used, and removes the access key and secret that 1.x saved in the database.
  * `idno:files:move --to=<directory or s3://bucket/prefix/>` copies a site's uploaded files to another store (a directory to object storage, back, or between buckets), reads every object back to check it, and can be run again to carry on or to catch up. `--dry-run` writes nothing, and `--delete-source --yes` removes each file from the old store only after it is verified on the new one (and refuses when the new store turns out to be the old one under another name). It never changes a setting: it prints the `config.ini` lines to set at the end. Reading from object storage needs temporary disk space as large as the largest file. Moving a live site needs the site stopped for the last copy; the guide and the command's own steps say how.
  * A store that cannot be reached gives a visitor an error page within a few seconds (the connection is given three seconds and is not tried again for a read). An export made while the store fails says in its email how many files it could not read and left out of the archive.
  * A setting that comes from `config.ini` or the environment (the storage key and secret above all) is no longer copied into the settings saved in the database when you save something else.

* Records refer to each other by id, never by address, and a site can move to another address. Every record keeps the public id it has published, for good, for feeds, ActivityPub and other servers; the site's own links are worked out when they are drawn.
  * **Who and what a record names.** A post's `owner` and `access`, an access group's members, a member's follows, an invitation's sender, a like's target, an ActivityPub follower's member, an issued token's member, the accounts that were closed and the post a file belongs to are record ids. A value that is not an id names nobody: a post whose owner is still a public id can be edited only by an administrator. A signed-in member is named by the record's id too: in the session (`user_id`), in Symfony Security (`SessionUser::getUserIdentifier()`), in the access context, in the queue's run-as value, in the login throttle's key, in the administrators' forms and in what IndiePub stores for a grant. Members who are signed in sign in again once, and login-attempt counts held before the change lapse, so an account that was being throttled is counted afresh. `Session::currentUserUUID()` is deprecated: it returns the member's id (and logs one line a process); use `currentUserId()`, and `currentUser()->publicId()` for the public id.
  * **Access from a request.** A post's access, as the content forms, the API and Micropub send it, is one of the member's own choices: public, members only, only themselves, or a group they may publish to. Anything else is saved as private to the member. The forms send record ids for "only me" and for groups, and the like and comment forms send the post's `_id` as `object`; a public address sent there acts on nothing. Saving a post stores it with ids (an administrator who edits a post does not become its owner).
  * **The upgrade and the MongoDB import convert what an older site stored.** The upgrade from a 1.x site turns every link between records into a record id. A file keeps its old `attached_entity` and gains `attached_entity_id`. A link that names no record is left as it was and listed on the "Legacy tables" page and in `idno:upgrade` (a post whose owner could not be found names no one). It can be stopped and run again, and a second run changes nothing. A waiting event of the old queue and the IndiePub tokens it finds are given ids when the worker moves them; an event or token that names a member only by public id finds no one. The MongoDB import ends in the same shape: every link is a record id, each file names its post (`attached_entity_id`, and `attached_entity` when it had none), `closed_accounts` are known by id, and links that name no record are left as they were and listed (the console prints the first twenty; `idno_upgrade_unresolved` has them all). An import that stops in that step is started again on a new, empty database. The import works the same on SQLite as on MySQL and MariaDB, and stores the files' folder as `file_path_host` when the settings name none. A 1.x site that has no uploaded files (lost, or kept elsewhere) can still be upgraded: the upgrade stops on an upload folder that holds none of the files the posts attach before it converts anything, and `idno:upgrade --without-files` goes on without them, records how many files it left, and `idno:upgrade --convert-files` converts them once they are in the upload folder.
  * **Closed accounts stay closed, and signed subscriptions stay signed, through the upgrade.** An account that was closed on 1.9, including one whose deletion was still running when the site was upgraded, keeps its posts hidden from visitors and other members: the upgrade and the MongoDB import read the closed-account records, the members' own closing time and the stored list, and the marks are left as they were. A WebSub subscription made with a secret keeps it (the secret is found under the followed member's id), and a delivery to a subscription at an https hub whose secret cannot be found is ignored rather than taken unsigned; following the person again makes the subscription afresh. The administrator who banned a member is stored by id, and a member banned on 1.x stays unable to sign in, by password, session, API key or token.
  * **A site's own address is not stored in its records.** A comment made on the site is stored under a short key and with the member's id as its author, and its address, the author's name, link and picture are made when it is drawn; a stored file attached to a post stores no address (a photo's thumbnails neither); and IndieAuth codes and tokens store no `me`. What visitors and other servers are shown on a site that has not moved is the same as before. The upgrade and the import find the member who wrote each older comment from the profile address it records (under the site's address or a previous one) and store their id; a comment whose author is not exactly one open member is left as it was and listed. Whether a member may edit, delete or like a comment is decided by that id: a remote comment that names a local profile address is not theirs. A like, reply or mention whose author has no address (a member who is gone, or a mention that gave none) shows the name as plain text, not as a link to nowhere, and a reply with no picture has no empty picture link.
  * **A link to a post, a profile or a file of this site is recognised in one place**, by the address it has now or one it had before: the setting `previous_addresses` (in `config.ini`, or `IDNO_PREVIOUS_ADDRESSES`) lists addresses the site used to have, in either `http` or `https`. An address of another site that merely contains this site's address is no longer taken for ours. A Micropub client can delete a post by the address `create` answered with.
  * **Moving a site.** A site moves to another address by changing its `url` and listing the old one in `previous_addresses`: its files, its posts' published ids and its one site record stay as they are, and links, webmentions and Micropub requests that name a post by its old address still reach it. The folder of a site's files is decided once and kept as the setting `file_path_host`: at install, or, for a site that has none, the first time its files are used (the folder named after its address, or after an old address, that holds files; else the one folder in which a file that its own posts attach (or a member's picture) is found, whatever its name; a folder that cannot be shown to be the site's, such as another site's on a shared upload folder, is never taken; several are never guessed between, and the log says to set `file_path_host`). A folder for the new host that appears later changes nothing. The site's host is the host of its `url` and is never taken from the request, so a request with another `Host` header makes no new site record and no new files folder. The guide to moving a site is rewritten (no search and replace) and says what followers and other sites see: fediverse followers follow the new address again, and posts sent through Standard.site Sync keep their place. A database with several site records uses the one named after the host, else the oldest. `file_path_host` is documented in the configuration guide.
  * **For plugin authors.** Use `getOwner()`, `getOwnerID()` and `refersTo()` instead of comparing `owner` or `access` with `getUUID()`; `setOwner()` and `setAccess()` still accept a public id (once-per-process deprecation line), and a form must send ids (see "Upgrading a plugin"). Read an attachment through `getAttachments()` and a photo's thumbnail through `Photo::thumbnailUrl()`; `Grant` has no `me`. `Entity::getByURL()` no longer guesses a post from the last part of an address it cannot place (look the post up by its id or link); `Entity::isLocalUUID()` is deprecated for `Entity::isLocalAddress()`. `idno:identifiers:convert-field <class> <field>` converts the references your plugin's own records store, with a dry run first (see "Upgrading a plugin").
* Video is a bundled plugin again, rebuilt for this version (switch it on from the Plugins page). A member posts a video from YouTube, Vimeo, Dailymotion, TikTok, Bluesky, PeerTube or Loops by pasting its address; Idno shows the service's player, built only from an id and a host it has checked, and loads the plugin's files only on a page that shows a video. Administrators can turn off PeerTube and Loops (servers anybody can run) and block hosts. Videos posted on 1.9 keep working, and the plugin stays on in an upgraded site that had it on. See [Video](plugins/video.md).
* StandardSiteSync is now **Atmosphere**: it saves each member's posts to their own account on the AT Protocol network, as standard.site records, from the member's account settings. Its addresses and name changed, so members who had connected an account connect again after the upgrade (see "Afterwards" in [Upgrading Idno](install/upgrade.md)); a site that had the plugin on keeps it on. When saving a post to a member's account fails, their Atmosphere page now says so, and says when the connection has expired and must be made again. Connecting is refused while the site-wide switch is off, and a setting fixed in the server's configuration is shown as fixed. Plugin authors: the namespace is `IdnoPlugins\Atmosphere`, its queue events are `atmosphere/sync`, `atmosphere/delete` and `atmosphere/backfill`, and `Idno\Config\RenamedPlugins` maps a renamed bundled plugin's old name to its new one in every list of plugin names the settings or the server's configuration hold (the enabled list, `alwaysplugins`, `antiplugins`, `prerequisiteplugins`), so the old name stays reserved.
  * Atmosphere also saves status updates, videos (while the Video plugin is on) and audio to the member's account, as records of Idno's own kinds, and audio as podcast episodes. A member can choose to post them to Bluesky as well, with links, mentions and tags made clickable, replies to and quotes of Bluesky posts, and a picture or video card. Editing a post changes its record, and deleting it, making it private, or a takedown or ban deletes it. See [Atmosphere](plugins/atmosphere.md). Plugin authors: the queue has a new event, `atmosphere/unsync`; `ATProtoClient` gained `putRecord()` (with a swap), `deleteRecord()`, `getRecord()`, `uploadBlob()` and `getDid()`; a failed call raises `XrpcException`, which carries the HTTP status and the error name and never the server's own words.
  * A record that could not be removed from a member's account (the server was down) is kept in a short list and removed at the next sync and in a few later tries; disconnecting tries the list first and says how many records stay. It is retried for a banned member too, and a post that is public again is not taken off. A sync that finishes late never writes an older sign-in over a newer one.
* Portfolios is a bundled plugin again, rebuilt for this version and on for new sites. A member collects their own posts into named, ordered portfolios (from "Add to portfolio" in a post's More menu) and publishes them from their profile; each viewer sees, and is counted, only the posts they may read. A site upgraded from 1.9 keeps its portfolios, and the plugin stays on there if it was on. A banned member's portfolios are hidden with the rest of what the ban hides. See [Portfolios](plugins/portfolios.md).
* Moderation is a bundled plugin again, rebuilt for this version. Members report posts, comments and members from the "More" menu; administrators work a queue (unresolved and resolved reports, banned members, an activity log), dismiss, remove or restore content, ban and lift bans, keep private notes, and mail the people involved. See [Moderation](admin/moderation.md).
  * The "More" menu of a post, a comment and a profile is an extension point for plugins: Moderation adds "Report" and "Take down" items, and Portfolios "Add to portfolio". A plugin adds its items by extending `content/menu/items`, `entity/annotations/menu/items` or `entity/User/menu/items`.
  * The reports, cases and log lines are stored as records only administrators can read: no member and no visitor finds them by an address, a search, a feed or JSON, and a member who is reported never learns who reported them. Every administrator action needs the form token, and an action on a case another moderator has since handled is refused.
  * Asking for a ban with "hide everything" on a member who is already banned finishes an interrupted hiding, without a second email. A decision on a case is refused when another administrator decided it while the action ran, and keeps notes added meanwhile. A ban and a takedown cannot be undone by a page that was open before them: saving a member or a post that was loaded earlier keeps the ban, the administrator right taken away and the takedown. A ban that hides everything also hides the member's portfolios and the comments and likes they left on other people's posts (nothing is deleted, and lifting the ban brings it back); no deletion is sent to other servers for each post, so copies there may stay. Taking a post down also sends the webmentions a deletion sends. The administration's pages count and page through cases and banned members in the database, and the archive an administrator downloads leaves out the cases about that administrator.
  * A 1.x site's moderation records are converted by `idno:upgrade` and the plugin works on them as on its own: reopen, restore and ban still work on a case made before the upgrade. The plugin stays on if it was on in 1.9; otherwise turn it on from the Plugins page.
* What the site sends to other servers changed where that is an improvement and stays compatible with ActivityPub, AT Protocol and the IndieWeb:
  * An ActivityPub `Create` is published when its post was, and an `Update` says when the post was last changed, so the same activity is the same each time it is built or listed in the outbox. The object's `updated` is sent only when it is later than `published`.
  * A post's address, asked for as ActivityPub, answers with the post (the object delivered to followers, with its interaction policy and quote terms) when it is public and published; a draft, a members-only post or a page that is not a post answers 406, and a post the visitor may not read, a deleted one and a missing one answer 410.
  * A quote stamp's address is `/activitypub/quote-stamp/<quoted>/<quoting>/<signature>`, which Mastodon can verify; the earlier address is still served. A quote request is accepted only for a public, published post of this site.
  * While a check-in's location is protected (24 hours), visitors and other servers get no place name and no address that names it, and a position rounded to about a kilometre that is the same each time; the check-in page's `Last-Modified` moves to the end of the protection.
  * Maps of check-ins come from OpenStreetMap's tile server; set `map_tile_url` to use another provider or none.
* ActivityPub: a site without the asynchronous event queue no longer logs, on every request, that federation is disabled. It was not: such a site accepts follows and delivers posts, with each delivery made inside the request of the member who published. The log now says so once for each post that is delivered that way, with the number of follower servers, and the ActivityPub administration page explains what that costs and how to deliver in the background instead
* An action link (`Actions::createLink()`) made with the `method` option `PUT` or `DELETE` was sent by the browser as a GET, with its form token and data in the address, and did nothing. Its form is now always sent as a POST, and a link asked for as `GET` is a plain link with no token
* A post listed on a member's profile is drawn as a list item. Each one drew its comment block, comment form and reply markers as if it were on its own page, and the profile's JSON held the last post's annotation
* The side navigation of the default look marks the page you are on (`aria-current="page"`)
* The JSON Feed of a page that has a title and a description is named with its title
* Wording in the bundled plugins' text is plainer and in sentence case ("New post", "Edit check-in", "Choose a location before saving your check-in.")
* A member can be banned and a post taken down, in the model every moderation tool uses: a banned member is refused every sign-in, API key, access token and password reset on the next request, is gone from WebFinger and the ActivityPub actor (410), and a post taken down is seen only by its author and the administrators (the administrators' site archive still holds it), cannot be edited or deleted by its author, and is deleted on other servers and announced again when it is put back.
* A banned member no longer signs the site's own requests to other servers and is never named as the owner of the site's AT Protocol publication
* A stored file with no readable metadata is no longer served (it was served as a public file): an upload that stopped between its two writes, or a `.data` file that is empty or cut off, now gives "not found", and the log names the file when its metadata cannot be read. Files are written bytes first and metadata last, and a failed write removes what it wrote.
* `ghost-export` leaves out a post whose audience is empty: only a post that is public is written for anyone to read.

* Idno comes in nine more languages: Kiswahili, Español, Français, Deutsch, Nederlands, 日本語, 한국어, Bahasa Melayu and 简体中文, for the whole site and for each bundled plugin. Each is marked machine-translated until a native speaker has read it, and the site settings say so. Anyone who reads one of them can correct it with a spreadsheet (`idno:translations:sheet-export` and `idno:translations:sheet-import`); see [Choosing your site's language](install/site-language.md) and [Reviewing a translation](developers/languages/reviewing.md).
* An administrator chooses the site's language in the Site Settings: one of the nine, English, or "Each visitor's own language", which is what every site did until now (the first language in the browser's list that Idno has, else English). A chosen language is the language of every page, feed, JSON answer, mail and what the site sends to other servers, and of the page's `lang` attribute and a feed's `<language>`. `language` in `config.ini` (or `IDNO_LANGUAGE`) sets it and the form shows it fixed. The `lang` setting is no longer read.
* A reader of Traditional Chinese is shown English, not Simplified Chinese.
* Sentences are whole strings. A sentence with a name, a date or a link is one string a translator can reorder (`%s liked this post`, `%1$s published this on %2$s`), a label's colon is part of its string, and a list of names is joined as the language joins it (the installer's list of missing things included). Counts have plural forms, and dates a person reads follow the language (see the entries below).
* Changes in English text that come with it: the Event start-day placeholder has no question mark ("Type in the start day and time"); an RSVP answer reads "Yes:", "No:" and "Maybe:" (it was "YES:", "NO:" and "MAYBE:"); the authorization line of the Micropub accounts page is "Authorized on <date> with the scope <scope>." with a full stop; the classic look's reply line reads "Replied to example.org" (it said "a post on example.org") and its "published this on" line has the same words as the built-in look's; the registration page says "username" as the rest of the site does; and the export email's sentence about entries that could not be rendered ("1 entry could not be rendered and is included as data only.") is a counted string.
* The classic look's email-settings placeholder and users page (Resend, Remove and their confirmations) can be translated.
* A reader whose second language is one Idno has is shown it: a browser that asks for `ar, fr;q=0.8` gets French, where it used to get English because the first language is not shipped. `en` before a shipped language still means English.
* The installer's instruction for file ownership says to run the command and replace `www-data` with the user the web server runs as, where it said "with the user your web server runs as in place of www-data".

* Dates a person reads (a post's date, a comment's, a draft's, an event's time, the invitations list, the invitation email) are written in the language of the page, with its month names and its order, when the server has PHP's `intl` extension. Without `intl`, and in English, they are written as before; `datetime` attributes, feeds and other machine-readable dates are the same in every language. A template prints such a date with the `local_date` filter.
* A content type's address (`/content/<type>/`, the `idno-<type>` class of its entries, its feed addresses and the values of the home page settings) is the same in every language: it is built from the English name, and only the name that is shown is translated. A home page choice saved from a page in another language (a French site's, say) applies to every reader (the next save of the home page settings stores the English slug), and an old translated address still works.
* `build-lang` also keeps the translation catalogues of the core and of the bundled plugins in step with their templates: new strings arrive empty, strings the code no longer has are dropped, and translations, translator comments and the review mark stay. It extracts counted strings (`plural()`, `t_plural()`) and `translators:` comments, writes a string on one line for each line break, and leaves a template alone when its strings did not change. `idno:translations:check` finds mistakes in the shipped catalogues (placeholders, markup, plural forms, header) and `idno:translations:mark-reviewed` records that a language has been read by a native speaker (`X-Idno-Review` in the catalogue's header). `idno:translations:sheet-export` writes a language as a spreadsheet (CSV) that reviewers who are not developers can open, correct and send back, and `idno:translations:sheet-import` reads the corrections in, taking only those that pass the same checks and reporting the rest (`docs/developers/languages/reviewing.md`). A `.po` file written by `msgcat --escape` (octal and hex escapes) is read correctly.
* Translations can have plural forms: `Language::plural()`, `TemplateTranslation::plural()` and `t_plural()` in a template choose the form for a count by the rule of the language (one form for Japanese, Korean, Chinese and Malay, 0 and 1 together for French, the English rule for the rest). `.po` files are read by Idno itself, and an entry that is fuzzy, has a context or has an empty form is not used; a plural row in a `.mo` file is left out. A translation that does not fit the values given to it shows the English text and logs one warning. The Status plugin's English catalogue and the Event plugin's compiled French `.mo` file are removed (the `.po` is read).
* Every count that can be one is a counted string, so a translation can give it the right form: stars and comments, "%d more..." on a photo post, minutes to read, the blocked and unblocked addresses of the Users page, the legacy tables page, an invitation's days and the import emails. English reads as before, with these corrections: a zone one hour behind is "1 hour behind" (it read "1 hours behind") and a difference of whole hours has no double space, and the import email's sentence about posts and skipped items is two sentences, each with its own count ("1 post was imported." for one).
* Every word of the built-in look and of the mail templates can be translated: the rich-text editor's toolbar, its prompts and placeholder (now carried by the page as `data-link-prompt`, `data-image-prompt` and `data-placeholder`), the image descriptions of the 404 and 410 pages, the Webmention endpoint page, "on" and "via" in annotations, the navigation and dismiss labels, and the page titles of the account and admin pages. The editor's heading select and its hidden field no longer use inline styles. ActivityPub's administration page now has a translation catalogue of its own. A test fails for a new template that shows untranslated text. The IndieAuth approval page draws for a `scope` sent as a list, as a sign-in with no scope, instead of failing.
* The web installer, and the "create your account" step after it, are shown in the visitor's language when Idno has a translation for it: the language named by `language` in `config.ini` (or `IDNO_LANGUAGE`), else the one the browser asks for. The page's `lang` says which, and a new site does not inherit the installer's language.
* The plugin guide is written for 2.0: controllers and routes, services, events, console commands and how to move a 1.x plugin, in `docs/developers/plugins/`. `\Idno\Common\Page`, `addRoute()` for a page class and `hijackRoute()` are marked deprecated.
* Idno no longer serves pages written as `\Idno\Common\Page` classes: every page of Idno and of the bundled plugins is a controller, and a plugin's page class that nothing else serves answers with the site's 404 page. The new bundled plugin **Legacy pages** serves the page classes of plugins written for 1.x as they were, so a site can keep such a plugin until its author updates it. It is off on a new site; the upgrade of a 1.x or MongoDB site switches it on, once, and an administrator who switches it off keeps it off. Even with it on, a class that extends the permalink or profile page is not a page, a legacy page has no Markdown form and takes no webmentions, and `PageHandler::hook()`, `serve()` and `reserveForController()` are gone (a controller needs no reservation). `Idno\Pages\Homepage` is deleted; the home page keeps its name for its body class and events. A request with a malformed `Host` header is refused with a 400. A POST, PUT or DELETE of the home page is the site's 404 page, as for every other page that does not take the method.
* ActivityPub's NodeInfo document carries the `services` (`inbound` and `outbound`, both empty) and `metadata` (an empty object) members the NodeInfo 2.0 schema requires. The `page` of the outbox and the followers collection is bounded: a negative, non-numeric, array or very large value answers the first page instead of a server error.
* ActivityPub's two inboxes (`/actor/<handle>/inbox` and `/inbox`) are served by a controller in the plugin's `Http/` folder. A delivery's signature is checked against the request exactly as it arrived: the method, the address with any subdirectory the site is in and its query, the headers and the body. A PUT or DELETE answers the site's 404 page (it was a refusal of the missing form token), and the answers carry `X-Content-Type-Options: nosniff` and `Vary: Accept`. The log no longer holds any part of a delivery's body.
* An ActivityPub delivery is taken only from the account that signed it: the owner of the signing key, confirmed by the owner's own actor document, must be the activity's actor exactly. Keys with an address of their own (GoToSocial, BookWyrm) are supported this way. An activity relayed or forwarded by another server is refused. A sender's actor document is used only if it is the document at its own address (its `id` is the address it was fetched from, or the address a redirect led to). A new follower is stored as the actor whose signature was checked, from the document read while checking it. A delivery whose actor or object is not an address is refused instead of answering a server error.
* ActivityPub's actor, outbox, followers, following, quote stamp and NodeInfo addresses, and its administration page, are served by controllers in the plugin's `Http/` folder. A private site answers each of them 404 to any method, as before, and now decides that on every request. A method other than GET or HEAD answers the site's 404 page (it was a 405 or a refusal of the missing form token), HEAD is answered as GET, and answers carry `X-Content-Type-Options: nosniff` and `Vary: Accept`. The NodeInfo document names the software `idno` (it said `known`). The administration page answers GET and HEAD only.
* The Micropub endpoint (`/micropub/endpoint/`) is served by a controller in the IndiePub plugin's `Http/` folder, and accepts the same credentials as before (a member's IndieAuth token, the first administrator's API key, a signed API request). PUT and DELETE now answer the site's 404, HEAD is answered as GET, and answers carry `X-Content-Type-Options: nosniff` and `Vary: Accept`. A JSON document is recognised whatever parameter follows its media type (`application/json; charset=utf-8`), and `{"action": "delete", "url": ...}` deletes the post (any other JSON action is refused with `invalid_request` and makes nothing). A single photo, video or audio address works, as text, a list of one or a photo object with a `value`, and at most ten addresses of files may be given in one request. The temporary files made for them are removed after the response, and a failed video or audio address is a JSON error, as a failed photo is. A member deletes their own posts by Micropub; an administrator cannot delete another member's post that way. A refusal to a signed request no longer carries the warning about an unsecured connection in its description. `mp-syndicate-to` no longer fails in a site that turns PHP deprecations into errors. The `indiepub/post/*` listeners are given the same page object as before; `IndiePub\Main::authenticate()` and the `Pages\MicroPub\Endpoint` class are gone.
* Security: approving an IndieAuth sign-in always signs in the member who approved, at their own address. The approval took the address to vouch for from the form, checking only that it was on this site, and sent the code to any address when no client was named. A request that names another member is now refused, and so is one without a client and a return address that are web addresses on the same host. On a site with several members, a client given the site's address is now told the member's profile address instead of the site's.
* Security: an IndieAuth sign-in code is only sent to a return address with the same scheme, host and port as the client (a missing port is the scheme's own), and neither address may have a user or password part, a fragment, a backslash, a space or a control character: programs can disagree about which host such an address names. The sign-in page also checks the requested address the way the approval does (the member's own address or the site's), and no longer puts that address on its refusal page unescaped.
* The Webhooks plugin calls only the webhooks an administrator saved on its settings page. A `webhook_syndication` list that a member's own record may carry from an earlier version is no longer read; it stays in the database unused. Uploading a video no longer queues a `video/transcode` event, which nothing handled.
* A plugin list (`alwaysplugins`, `antiplugins`, `prerequisiteplugins`) set in an environment variable, which can only be text, no longer stops the site from loading: it is read as an empty list.
* IndieAuth and Micropub discovery `Link` headers are sent as each page begins, and not while the plugin registers, so the command line and the queue worker no longer send them. A plugin's `Main` is expected to send no header and read no request, session or member while it registers.
* A plugin can ship console commands as `#[AsCommand]` classes in its `Console/` folder: they are listed and run only while the plugin is enabled. A plugin's old-style console class (`ConsoleMain.php`) is loaded only while the plugin is enabled, and no class that is not an old-style console plugin is built. The bundled `example`, `export`, `ghost-export` and `build-lang` commands are ordinary commands, and `export`, `ghost-export` and `build-lang` refuse to run while the database needs creating or upgrading. `export` and `ghost-export` read posts of every access level, with their authors' email addresses. `ghost-export` now writes its last (short) file, which a site with under 500 posts never got, into `var/export/` unless a directory is named, and will not overwrite an earlier export without `--force`.
* A plugin's services can listen to Idno's events with `#[AsEventListener]`, alongside the listeners `Main::registerEventHooks()` adds, in one order by priority; such a listener runs only while its plugin is enabled. An event's `forward()` is removed: a listener can no longer send a redirect and end the request from inside an event.
* A plugin folder named in `directloadplugins` no longer replaces a plugin of the same name that Idno ships or that is in `external_plugin_path`: plugins are found in the checkout first, then in `external_plugin_path`, then in the `directloadplugins` folders, and a `directloadplugins` name must be letters and digits, starting with a letter. A plugin in `external_plugin_path` or `directloadplugins` is listed on the plugins page and can be enabled there, like one in the `IdnoPlugins/` folder. A plugin whose code does not load or whose services cannot be set up (including one that stops PHP while it loads, after the request that stopped), and any plugin that needs it, is left out while the rest of the site keeps working. So is a plugin whose services would change the site even while it is switched off: one that decorates a service of the site, or registers anything but controllers, listeners, commands, webmention receivers and Twig extensions (a value resolver, a security voter, a Messenger handler and the like).
* The static pages administration is served by a controller in the plugin's `Http/` folder, with its styles in `IdnoPlugins/StaticPages/css/staticpages.css`. The unused `/admin/staticpages/categories/` address is gone; a category name that is blank or has a line break in it is refused, and so is renaming a category to a name that is already taken.
* A static page's form, delete and own address are served by a controller in the plugin's `Http/` folder. A form that cannot be saved (a category the list does not have) is shown again with what you typed, instead of sending you away with the text lost. A page's delete address answers only POST and its own address answers GET, HEAD and POST (any other method, a DELETE to a page's address included, gets the site's 404 page; the Delete link on a page posts, as before). A page that forwards its visitors does so only to an `http` or `https` address. A POST to the form address of a page that is not there no longer makes a new page. A static page that you may not read (private, or for members only) is now the site's 410 page, as a missing one is (it was a 403 page). The address `/pages/<id>` no longer saves, or receives webmentions for, an entity that is not a static page. A static page's own address no longer accepts DELETE (a post's address does); a signed client deletes a page with a POST to `/staticpage[s]/delete/{id}/` or `/delete/{id}`.
* The IndiePub plugin's app authorisation pages (`/account/indiepub/` and its add and revoke addresses) and the IndieAuth approval are served by controllers in the plugin's `Http/` folder. Adding an app by hand now follows the rules of a sign-in approval: both addresses must be plain web addresses and the return address must be on the client's own scheme, host and port, or no token is issued and the page says so. A return address with a custom scheme (`myapp://callback`) can no longer be added by hand there. A method an address does not take (a GET of the approval, or of the add and revoke addresses) gets the site's 404 page, and an approval from someone who is not signed in gets the site's 403 page. The approval is closed to signed API requests, as the account pages are: only a member in a browser can approve an app's sign-in.
* The IndieAuth sign-in page and token endpoint (`/indieauth/auth/`, `/indieauth/token/`) are served by controllers in the IndiePub plugin's `Http/` folder. A code names the member it was issued to, and an access token is found through an index of hashed tokens instead of by reading every member, so both stay fast on a site with many members; a token taken off a member's list stops working at once. Two requests that redeem the same code at the same moment can no longer both get a token. A `HEAD` of the token endpoint is answered as a `GET` without the body, and a `PUT` or `DELETE` of either address is the 404 page. The site's archive no longer holds an empty file for each invitation.
* Reordering static pages and categories takes the session's form token, like every other page that changes something. The bookmark title lookup (`/like/callback/`) and the home page settings (`/admin/homepage/`) are served by controllers in their plugins' `Http/` folders; the title lookup answers only GET and HEAD (any other method gets the site's 404 page), refuses a visitor with JSON, and fetches the page through the remote client. Saving the home page settings with nothing chosen stores an empty list.
* The webhook settings (`/admin/webhooks/`), the custom CSS editor (`/admin/styles/`) and the stylesheet itself (`/styles/site/`) are served by controllers in their plugins' `Http/` folders. A webhook address must be an `http` or `https` address. The stylesheet is now kept by browsers for five minutes and answered with a 304 when it has not changed; the link in every page's head carries a version of the CSS (written when the CSS is next saved), so a change shows at once on a freshly loaded page. A method these pages do not list gets the site's 404 page.
* Deleting a post through its address, through `/delete/<id>` and removing a file from a post (`/attachment/<post>/<file>`) are refused to a member the site does not let write, as a content type's own delete address is, before anything about the post is looked up. `/delete/<id>` answers an id that names no post exactly as it answers a post the member may not read: they are sent home, with no message.
* Replacing the file of an audio or video post keeps the old file until the post has been saved; a save that fails leaves the post and its file as they were, and a file of the wrong kind refuses the whole save.
* The share bookmarklet's page (`/share/`) is served by the site's content pages: it works out what kind of post fits (as before, from the shared page's microformats, fetched only through the remote client) and sends the member to that post form's own address with what it found in the address, where it used to draw the form inside itself. A POST, PUT or DELETE to `/share/` is the 404 page.
* A member's like, unlike and reply on a post (`/annotation/post`) are served by the site's annotation pages. A script's like is answered with the number of likes and its words only, and PUT and DELETE to the address are the 404 page.
* The pages that edit, delete and remove a file from any post by its id (`/edit/<id>`, `/delete/<id>`, `/attachment/<post>/<file>`) are served by the site's content pages: a delete and the removal of a file are POST-only (a GET is the 404 page), an edit address for a post you may not read behaves as if the post were not there, the post is saved only when a file was actually removed (the legacy page saved it whatever the id), and a failed delete tells the member so.
* The profile's edit form is served by the site's profile page controller: only the account's own member gets the form (anyone else gets a 403), and a `POST`, `PUT` or `DELETE` to its address is the 404 page (the form posts to the profile's own address).
* The check-in form shows its place, address and position fields at once and works without a script; a "Find my location" button (and moving the marker on the map) fills in the place, which Idno looks up on OpenStreetMap's public Nominatim server within its usage policy: only when a member asks, at most once a second, answers kept for thirty days, nothing sent but the position. Set `geocoder_url` to use your own Nominatim, or to nothing to switch the lookup off (see the configuration notes). A "Find this place" button finds the position of the address or place a member typed, once each time it is pressed (never as they type). Set `geocoder_search_url` if your lookup server's search address does not end where its reverse address ends in `reverse`.
* Maps of check-ins load Leaflet only on a page that draws a map (not on every page of the site), from tiles at the address of the new `map_tile_url` setting (OpenStreetMap's public tile server unless you set another; empty draws no maps and shows the place as text), with an "© OpenStreetMap contributors" credit on every map. The old Stamen tile layer, whose host has stopped serving but was still told each position, is gone.
* The Bridgy plugin is removed. It only knew Twitter and Facebook, which Bridgy itself no longer supports, and its callback pages changed a member's settings on a plain GET. A site that still lists it as enabled loads without it, and replies and likes that Bridgy sends for a member who signed up there themselves still arrive as ordinary webmentions.
* A content form that is refused comes back with any field that was sent as a list (`access[]=x`) as an empty field, where it printed "Array" or failed with a server error.
* A check-in's latitude and longitude must be decimal numbers in range (what was typed is shown again with a message when they are not), and a check-in may now have a place and no position at all: it is drawn without a map. Latitude and longitude of 0 are positions.
* The forms and deletes of status updates, articles, photos, audio or video posts, bookmarks, check-ins, events and RSVPs are a page of the site that any content type can use. A photo or audio form that is refused (a file too large, none chosen) comes back with the title and words that were typed. The form of a new post is titled as new; another member's post can no longer be opened in the edit form; an edit address with an id that names no post is a missing page instead of publishing a new post; a form that cannot be saved comes back with what was typed; after a delete the message names the post
* The Event and article forms no longer offer back what the server once stored as a draft while a member typed (the Idno 2026 look never saved one, and the event form raised a script error); the address-only endpoints for withdrawing a post, uploading a file, the image picker, minting an upload and a script's log line are removed, because nothing used them.
* Photo, Media, profile pictures, the custom CSS import and Micropub read uploaded files through the page being served instead of PHP's `$_FILES`; plugin authors should do the same (`currentPage()->uploads('name')`, see the plugin upgrade notes). A file type a browser or client sends is handled as before, except that a declared type with a parameter or a line break is cleaned. A photo post made with a `photo[]` field and no file chosen now says no file was sent instead of publishing an empty post.
* Micropub fetches a photo, video or audio address through the client for addresses other sites supply. Those requests no longer fire `webservice:headers` and are no longer rewritten to HTTPS from the site's stored HSTS list.
* A post can be deleted from its edit page, which is the only way to delete a draft. After a delete the member goes back to where they were, unless that was the deleted post: then to their drafts (for a draft) or the home page. Followers are no longer sent a Delete for a draft, which was never sent to them
* A photo post is never saved without its photo or with only some of its photos, and a photo, audio or video file or profile picture over the server's size limit is reported instead of being dropped. The forms say how large a file may be (the smaller of `upload_max_filesize` and `post_max_size`) and check it in the browser before anything is sent
* A Micropub multipart request whose `photo` field holds no file no longer counts as a photo, and one that carries both a `video` and an `audio` file stores the file of the post's type (the audio).
* The home page lists every content type. Choosing which types it lists (the page at Admin, Homepage) is now the bundled `HomepageTypes` plugin, which is off unless you switch it on; a site that had made a choice has it switched on once, automatically (see the upgrade notes). A plugin can narrow the list with the new event `homepage/types`
* A reply is a status update with an address it replies to: there is no separate "Replies" type to choose any more. Replies stored by an earlier version are listed, shown, edited and federated as status updates, and now appear among a member's status updates on their profile; `/content/replies`, `/profile/<name>/replies` and a home page choice of replies list status updates. A note that starts with `@` and replies to nothing is an ordinary status update
* PHP 8.4 or later is now required
* The member search behind the Users page (`/search/users/`) now sorts by name or by date, ascending or descending, as it is asked to (it checked the sort and ignored it)
* The command line (`idno.php`, `known.php`, `bin/console`) works again where `php` is the CGI binary: run it as `php-cgi -q idno.php <command>`. A web server that runs one of them still gets a 404
* A member who is signed in and opens the password reset pages is sent to the home page with a message that says to sign out first, instead of being shown a page that says the account lacks permission
* A form posted with more than the server accepts at once (`post_max_size`) is now answered with a message that says so and names the limit, instead of "Invalid token."; nothing is saved
* The administrator's About, Welcome, Statistics and Diagnostics pages are served by a controller. The addresses and what the pages show are unchanged. The detailed diagnostics report is now sent as plain text, a statistics report that does not exist is the site's 404 page (it was an error that was mailed to the administrator), and these pages answer a method they do not take (a `POST`, say) with the site's 404 page
* The site settings are served by a controller. The address, the form and where a save returns to are unchanged. A request can no longer set the site's address for the plugins that listen to `admin/home/save`, a private site is no longer made public by a save when a plugin says it may not be made private, and these pages answer a method they do not take (a `PUT`, say) with the site's 404 page
* The site settings page stores the WebSub hub only when it is a plain `http://` or `https://` address (it is written into a `Link` header on every page), and items per page only from 1 to 100; anything else is refused with a message. A stored hub that is not a plain address (or has a user name and password in it) is no longer advertised in a header, page or feed, and the settings page says so, and a stored number above 100 is read as 100
* The email settings and the test mail are served by a controller. The addresses, the form and the messages are unchanged; the test mail now answers only to a `POST`.
* The admin menu links Diagnostics and About. The Dependencies page is gone: the PHP version and the required PHP extensions it listed are now a section of the Diagnostics page and of its detailed report, and `/admin/dependencies/` is the site's 404 page.
* The page of what an upgrade from Idno 1.x left behind (Admin, Legacy tables) is served by a controller. The address, the page and the deletion are unchanged; an `offset` that is not a whole number shows the first page.
* The administrator's Users page (Admin, Users) and the member search its script uses are served by controllers. The addresses, the page and every action are unchanged. The search answers as JSON, shows at most 100 members at once, and a sort or order it does not have is a 400 with a JSON error. The Newer and Older links of the usernames kept back for deleted accounts show only when there is more than one page of them.
* The export pages (a member's, and the administrator's with the full archive) and their four downloads are served by controllers. The addresses, the forms and the files are unchanged. A download is sent with `X-Content-Type-Options: nosniff`, and the address the full archive is started from answers a GET with the 403 page unless you are an administrator (it redirected anyone to the export page).
* The import page is served by a controller. The address, the form and the messages are unchanged; a file over the 32 MB an import reads is now told so, where the page failed with a server error.
* The account settings page is served by a controller. The address, the form and the messages are unchanged; changing your email address or password still asks for your current password.
* The tools page (your API key) and the following page are served by controllers. The addresses, the pages and the messages are unchanged. Your API key is shown only to the page's own script, when it sends your session's form token; a request without a valid token now gets the 403 page (it got an empty page), and the key is sent as JSON that browsers are told not to cache.
* The follow bookmarklet is served by a controller. The address, the cards and the messages are unchanged, except that an address that cannot be used (none, a page that cannot be fetched or read, one that is not http or https) is now a message with status 400 instead of an error page.
* The follow bookmarklet tells you when a follow could not be saved, reads a card another site nests markup in as plain text, and treats an address on this site in other letters (or with a trailing dot) as this site's, so it is never made into a person of another site.
* The Users page no longer has the hidden "add a user" action. No page offered it, and it skipped the password rule and the blocked-address list. Invite people instead.
* The Make admin, Block and Delete links in the Users page's search results work again: they called jQuery, which the look does not load, so clicking them did nothing.
* A plain note is stored as a status update again. The compose form always sends an empty reply address, which made every note a reply, so a site that listed only status updates on its home page hid them. Notes already stored as replies are not changed.
* The administrator's Users page fits a phone: each member's row stacks, and on a wide screen the columns line up whether or not a row has actions. The last button of an admin page is no longer half hidden behind the bottom bar on a phone, and the detailed diagnostics report scrolls inside its box instead of making the page scroll sideways.
* On the Users page, when the browser will not let a page use the clipboard, Copy link selects the invitation link in its field so you can copy it by hand.
* Typing your own email address in other letters on the account settings page no longer asks for your current password or says the address is taken.
* The plugins and themes pages are served by controllers. The addresses and what the pages show are unchanged.
* The plugins page's script is always answered with JSON. A request that changed nothing is no longer redirected to the home page.
* A plugin or theme must be named exactly as its directory is. `status` no longer enables `Status` on a file system that ignores case.
* A plugin or theme that the server's configuration fixes can no longer be switched or chosen from these pages, and the page says so. That covers a plugin that is always on, a prerequisite, one on the `plugins` list in `config.ini` or in `antiplugins`, and any `theme` set in `config.ini` or the environment. Before, the page said it was done and the configuration won at the next request.
* Any plugin name stored in the settings can be taken off the list, even if its directory is gone.
* `prerequisiteplugins` is read from `config.ini` or the environment only. A value in the stored settings is ignored.
* These pages answer a method they do not take (a `PUT`, say) with the site's 404 page.
* The check for a newer version of Idno is asked at most once in twelve hours (an offline site tries again after an hour), by a small script after the About page and the admin home have drawn, so a slow or blocked connection no longer holds a page up. The admin home shows a notice when a newer version exists, the About page says whether one does, and the Diagnostics page no longer asks (it states the installed version)
* The check for a newer version, on the About page and in the console's `version` command, now works: it asked a branch of the project that does not exist.
* `external_plugin_path` (an extra directory plugins are loaded from) is read from `config.ini` or the environment only; a value stored in the database is ignored and never saved
* A plugin folder named in the stored settings (`directloadplugins`) is never loaded; set it in `config.ini`. A plugin enabled from the plugins page that lives under `external_plugin_path` is found again from the plugin list on every request
* The diagnostics report and the error mail also hide the values of `code`, `token`, `key`, `sig` and `signature` parameters in addresses (the request's query string, address and referrer), a `KEY=value` entry in a list by its key, and any secret a plugin repeats in the text it adds to the report
* Removed the feedback pages, the captured logs page (and the `capture_logs` setting) and the `/service/db/optimise` address, which nothing used; nothing refreshes the database statistics for you any more
* A private site no longer federates and announces nothing by itself: its members' followers on other servers are sent nothing, the actor, inbox, outbox and NodeInfo addresses and WebFinger answer 404, no Follow is accepted, the hub is not pinged, no webmention is sent (a forward to the page a reply answers included) and nothing is written to a PDS. A visitor of a private site is also given no stored file (`/file/<id>` answers the 404 page), so a photo or a member's picture can no longer be fetched from its address without signing in. What a member or administrator chooses to send (syndication, webhooks, following a remote member) still goes out. The ActivityPub admin page says why. Followers are kept, and are sent new posts again if the site is made public
* Removed the `wayback_machine` setting, which nothing read: no page was ever sent to the Internet Archive. A value stored for it by an existing site is ignored
* Security: the tags of a post are text. A tag sent with markup (by a form post, a signed API request or the categories of a Micropub request) is stored as plain text, and the feeds, JSON, ActivityPub and KML print every tag escaped, so a tag can no longer put markup in front of a feed reader or another server. A list of tags that held something that was not text no longer stops a page with an error
* A database or proxy password that holds an `@`, a `/`, a `?` or a `#` is now removed whole from the diagnostics report and from the export archive's `config.json`; only the part before the first `@` was removed, so the rest of the password was shown. A password parameter of a connection string (`password=`, `pwd=`) is removed whole too, and so is a password that holds a space. A setting whose name ends in `PWD` (`MYSQL_PWD`) is a secret too
* Security: an on-or-off setting turned off in an environment variable is off. `IDNO_DEBUG=false` (or `off`, `no`, `none`) was read as text that is not empty, so the setting counted as on and a site whose operator had turned debugging off that way showed visitors error messages and stack traces. For the settings the code tests as on or off, a variable whose whole value is `true`, `on`, `yes`, `false`, `off`, `no` or `none`, in any letter case, now means what that word means in `config.ini`; text and list settings are never read this way. See the upgrade notes: `IDNO_WALLED_GARDEN=false` made a site private until now
* The protocol that tells a hub about new posts is called WebSub throughout, as the W3C names it: in the settings, the documentation and the code, including in older entries of this list. Nothing changes for a site, its hub or its subscriptions; plugins that use the earlier component or event names keep working, and [the notes for plugin authors](developers/plugins/upgrading.md#websub-formerly-pubsubhubbub) list the new names
* New built-in look, Idno 2026, built with Tailwind CSS instead of Bootstrap, with a Tiptap editor. It is what a site with no theme draws; the `Twenty26` theme directory is gone
* New plugin (it is called Atmosphere now) that syncs posts to standard.site records on an AT Protocol PDS
* Every post can also be fetched as Markdown with YAML front matter: add `.md` to its address, add `?format=markdown`, or send `Accept: text/markdown`. Proposed and first built by John Evdemon ([#3407](https://github.com/idno/idno/issues/3407))
* Every other page can be fetched as Markdown too, with `?_t=markdown` or `?_t=md`: the home page, profiles, tags and searches list their posts in full
* Link previews are now fetched by the server instead of the browser
* The language tools (formerly the separate known-language-tools package) are part of core
* Every mail the site sends (password reset, invitation, test, import, export, error alert) has one shell and one set of parts in Idno 2026's look, with a preview line, a dark-mode variant and a footer saying why the reader got it; subjects now name the site (for example "Reset your password for <site>")
* Links in a mail are built from the `url` setting as written, so a reset asked for over plain http still mails an https link; a site with no `url` keeps using the address detected from the request, so set `url` in `config.ini`
* A mail is written in the site's language (the `language` setting in `config.ini` or `IDNO_LANGUAGE`, else English), not in the language of whoever caused it
* A registration sent with a malformed Host header no longer creates an account
* The two passwords on the registration form must match exactly (a loose comparison once accepted `1e3` and `1000` as the same)
* The login page, the logout, `/currentUser`, the registration page and the two password-reset pages are served by controllers; their addresses and what they do are unchanged, except that a GET of `/session/logout`, a PUT or DELETE of any of them is the site's 404 page (a request with a malformed Host is refused with a 400), a script's POST (`X-Requested-With`) with a missing or wrong form token is the site's 403 page, and a form field sent as an array is an empty field, not a server error
* A redirect taken from a request (the sign-in form's `fwd`, the `Referer` of a sign-out) refuses an address with user information before the host, and an `http://` address of the site's own host is made `https://` when the site is https
* New setting `trusted_proxies` (`config.ini` or `IDNO_TRUSTED_PROXIES`): the reverse proxies whose `X-Forwarded-Proto` and `-Port` are believed. A site that sets nothing behaves as before; a site behind a proxy should set it
* A site whose sessions are PHP files (every SQLite site) and whose PHP names no session directory keeps them in `var/sessions/` (or `IDNO_SESSION_DIR`), a private directory of its own, with garbage collection on; members of such a site are signed out once by the upgrade
* A lookup finds nothing for a value that is not text (a request's `email[]=x`), and a search whose value for a field is an array that is not a map of `$not`, `$in`, `$lt` and `$gt` finds nothing, where such a value was dropped and the rest of the query ran
* An invitation is for one address, carries a role (member or administrator) and expires after 14 days (`invitation_lifetime_days`); its code is a credential only administrators can read, it is used once even by two registrations sent together, and the registration page says why it refuses a code. Invitations made before this change read as expired until an administrator sends them again
* The `force_ssl` setting is removed; it did nothing. Set `url` to the https address and redirect http to https in the web server
* Inviting an address again with another role gives it a new code, so a link already sent for the other role stops working; a registration made while the database is busy asks to try again (503) and never spends the invitation; no page deletes or demotes the last administrator, or lets an administrator delete their own account (the Users page, `/delete/<id>` and a DELETE of the account's address all ask)
* Deleting an account now deletes what it owns (posts of every type, drafts, files and the avatar) and cannot be undone, so take an export first if the content matters; it runs in two steps: the account is closed at once (its posts leave every listing and feed) and its content removed after, by a worker or, without one, after the response; static pages, groups and invitations stay; followers' servers are sent one `Delete` of the actor and nothing per post; the username is kept back until an administrator gives it back on the Users page; a stuck deletion says on the Users page what remains and has a "Continue deleting" button (with the asynchronous queue the worker, `service-event-queue`, does the removal); likes and replies the member left on other people's posts stay
* A comment or like stored on a post, dated before the account of the member whose profile address it names was created (an imported comment, say), is no longer that member's own to delete; the post's editor can still delete it
* The email settings page has From name and Reply-To fields, checks what is typed (a bad host or port is not saved and the field says so), fills in the usual port of the security chosen when the port is left empty, names the mail settings that `config.ini` pins, and never shows the saved SMTP password (leave the field empty to keep it); a site that stored a host with no port keeps sending to port 25 until the form is saved
* The test email says why it failed (login refused, server not found, certificate, ...) with the mail server's own reply and without the user name or password
* A visitor refused by a private site is told it is private, how an invited person gets in, and is offered the sign-in page; a member refused for lack of permission is no longer offered a sign-in link; the navigation offers a visitor of a private site only the sign-in page
* A password reset ends at the sign-in page, with a message that says to sign in with the new password (a private site's home page would refuse the visitor); a reset refused for its passwords shows the form again with the address and code carried on, instead of redirecting to an address that holds the code
* The password reset sends no link to an address on the blocked list or to an account being deleted (the page answers as for any address), warns every visitor when the site has no mail service, takes an array sent as a field for an empty one (not a server error), and answers a wrong, used or expired code alike
* The password recovery code is stored only as a hash
* MongoDB is no longer supported as a database. `php bin/console idno:import:mongo` moves a MongoDB site to MySQL, MariaDB or SQLite
* TinyMCE upgraded to version 8
* Security: fixes for cross-site scripting, server-side request forgery, an open redirect, access control on uploaded files, and ActivityPub actor spoofing
* Security: outbound requests verify TLS certificates, and requests to URLs supplied by other sites are checked at every redirect
* Security: error pages and JSON error responses no longer show file names, line numbers or stack traces unless `debug` is set
* Security: error pages and JSON error responses show technical error messages (those of PHP, the database driver and libraries, for example) only when `debug` is set. Plugins can throw `\Idno\Exceptions\TechnicalException` for a message that visitors shouldn't see
* Security: the archive made by the site export is served to logged-in administrators only and is never cached, including archives made by earlier versions. Its `config.json` holds only the settings saved in the database, with secrets removed: no longer the database password, `site_secret` or anything else from `config.ini`. The diagnostics report removes secrets by the same rule
* Security: ActivityPub deliveries are refused unless their signature covers the request target, host, date and body digest
* Security: API requests (signed with a user's API key, or carrying an access token) are refused on the account pages under `/account/`, so a leaked key or token can't change the account's password or email address or read its API key. Those pages need a browser session
* Security: IndieAuth authorization codes and Micropub access tokens are generated from the system's random source. Tokens already issued keep working
* Security: a Micropub access token authenticates requests to the Micropub endpoint only. Before, a request to any page of the site could carry one and act as the token's user.
* Security: the Micropub endpoint holds an access token to the scope its member approved: publishing needs `create` (or `post`), deleting needs `delete`, a file needs `media`, `create` or `post`, and asking what the endpoint can do needs any Micropub scope. A token that lacks one is answered 403 with `insufficient_scope`. A client that was approved for `create` only and also deletes posts needs to be approved again for `create delete`. Tokens stored with no scope keep working as before, and the member can revoke any of them at `/account/indiepub`.
* IndieAuth supports PKCE (`S256`), and no longer issues an access token when a client asked only to authenticate (no scope)
* Fixed draft posts being readable by URL when their access was set to public
* Fixed posts containing emoji and other multi-byte text failing to save or to be found in search on MySQL
* Fixed posting forms: cancel buttons, saving drafts and reply-to links
* Fixed webmention parsing of h-feeds, and the styling of comment sources
* Fixed the asynchronous queue losing its MySQL connection
* Fixed the WebSub subscription challenge response and range requests for files
* Tests now run in GitHub Actions against SQLite, MySQL and MariaDB (and MongoDB, for the import)
* Security: the full export archive (every account's password hash and the site's private keys are in it) can be downloaded by administrators only, is never cached, no longer holds the boot configuration or any secret setting in `config.json`, and is removed after a week
* Export and import: the admin export page now offers the full archive and the link to the finished one; "Include private posts?" really leaves private posts and drafts out of an administrator's RSS or WXR file, and private posts and drafts are marked as such in the file; the account export's checkbox works
* Export and import: imports never announce what they bring in (no federation, syndication, webmentions or hub pings), keep private posts private and drafts as drafts, import Blogger comments and drafts, and fail cleanly, with the failure mail, on a file that is empty, not XML or has no posts; pictures are fetched through the site's HTTP client with its limits
* Export and import: the work runs in the queue's worker when the queue is asynchronous, and after the response otherwise, without the ten seconds of waiting; the import form for "Idno" RSS files, which never worked, is gone (choose WordPress)
* Fixed the queue's worker using another upload directory than the site's pages (its host was empty)
* Every content type sends its webmentions through the queue: with the background queue on, saving a post with many links no longer waits for the sites it links to; one link that fails no longer stops the others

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

The first release in nine months. It brings a new theme and new plugins, a long list
of security fixes, and much more reliable federation. **Read the [upgrade notes](install/upgrade.md) before you
upgrade**: PHP 8.3 is now required, sample web server configurations have new rules to copy in, and a setting
turned off in an environment variable with a word such as `false` is now really off, which changes what a site
does if it was running with the setting on without knowing it. Authors of plugins and themes should read [the notes on upgrading a plugin or
theme](developers/plugins/upgrading.md).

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
* Added a guide to the codebase for contributors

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

2.0 (not yet released)
----------------------

* MongoDB is no longer supported as a database. A site configured for it does not start and says so; `php bin/console idno:import:mongo` moves its records and GridFS files to MySQL, MariaDB or SQLite
* Both installers refuse MongoDB instead of writing a MySQL configuration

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
