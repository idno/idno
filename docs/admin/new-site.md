# Setting up a new site

This page is a checklist for the first day of a new Idno site, after the installer has finished. Work through it in
order. Each step says why it matters and links to the page that explains it in full. It should take under an hour, plus
whatever time your mail service takes to approve you.

## 1. Sign in and look around

Sign in with the account you made during installation. It is the site's first administrator. Open `/admin/` to see the
administration pages (see [Administering an Idno site](index.md#finding-your-way-around)). Registration is closed on a
new site until you open it, so nobody else can sign up yet.

## 2. Name the site

On the [site settings page](site-settings.md) (`/admin/`), fill in **Site name** and **Site summary**, and choose the
**Site language**. The name appears in the header, the browser's title bar and every email. Press **Save updates**.

While you are there, decide:

- **Single user site.** Leave it on for a personal site. Turn it off for a community with several members.
- **Items per page.** The default of 10 suits most sites.
- **Per-post privacy.** On, authors choose who can see each post. Turn it off if every post should be public.

## 3. Check the basics

Open `/admin/diagnostics/` ("Diagnostics" in the menu). It should say "Basic checks on installation discovered no
problems." If it warns that the site is not loaded over HTTPS, fix that first: sign-in, federation and most IndieWeb
apps expect it. See [Site settings](site-settings.md#diagnostics).

## 4. Set up email

Without a mail service, invitations and password resets will probably not arrive. Open `/admin/email/`, enter your mail
service's details, save, and press **Send test email**. See [Email](email.md), and
[When email is not arriving](email.md#when-email-is-not-arriving) if the test fails.

## 5. Choose your plugins

Open `/admin/plugins/`. A new site has Status updates, Text posts, Photos, IndiePub, ActivityPub and Portfolios on.
Turn on what else your members need:

- **Audio**, **Video**, **Events**, **Checkin** and **Bookmark** for more kinds of post.
- **Moderation**, if strangers can join: members get a way to report problems and you get a queue to deal with them.
  See [Moderation](moderation.md).
- **Atmosphere**, to let members save their posts to their Bluesky account. See [Federation](federation.md).
- **Static pages**, for an "about" page. **Homepage content**, to choose which kinds of post the homepage lists.

[Official plugins](../plugins/project.md) has one line for each. Turn off ActivityPub if you do not want your members
to be followed from Mastodon.

## 6. Decide who can join

There are three choices.

- **Invitation only (the default).** Leave **Allow registration** off and invite people from `/admin/users/`. See
  [Members and invitations](users.md).
- **Open registration.** Turn on **Allow registration**. Anyone can then make an account from the sign-up page. Turn on
  Moderation first.
- **Private.** Turn on **Make site private** for a members-only community. Visitors who are not signed in see nothing,
  and the site stops telling other servers about its posts. See [Private sites](private-sites.md).

What a person sees when they are not allowed in is described under
[Registration and privacy](site-settings.md#registration-and-privacy).

## 7. If you will federate, start the queue worker

ActivityPub and Atmosphere deliver posts through the event queue. On a site with more than a handful of followers, turn
on the asynchronous queue and keep its worker running, or publishing becomes slow. This is a job for whoever runs the
server: see [Running background services](../install/advanced.md).

## 8. Set the look

Pick a theme on `/admin/themes/` if you have installed one, and adjust colors and fonts with the Custom CSS plugin if
you like. See [Plugins and themes](plugins-and-themes.md#themes).

## 9. Invite your first members

On `/admin/users/`, type their email addresses under "Invite people". Invite another administrator or two, so that you
are not the only one: Idno needs at least one administrator who can sign in, and moderation reports about you can only
be reviewed by someone else. See [Members and invitations](users.md#inviting-people).

## 10. Take a backup, and do it again regularly

Before anyone posts, make sure you know where your database and uploaded files are, and that you can copy them. See
[Backups](backups.md).

## Where next

- All the settings on one page: [Site settings](site-settings.md).
- Back to [Administering an Idno site](index.md).
