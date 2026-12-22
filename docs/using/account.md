# Your profile and account

This page shows you how to change what people see about you, update your account settings, understand the tools and
keys on the **Tools & Apps** page, download your posts, and leave the site.

## Your profile

Your profile is the page other people see when they look you up. Its address is your site's address followed by
`/profile/` and your username, for example `https://example.com/profile/janedoe`. It shows your picture, your name, a
short description, the websites you listed, and your posts.

![A member's profile page with a picture, a name, a description and a row of tabs above their posts](../img/screens/using-profile.png)

To change it, choose **Profile** in the navigation, then **Edit profile**. The form is titled "Edit your profile".

| Field | What it is |
|---|---|
| **Change photo** | Your picture. JPEG, PNG and GIF files work, and the form states the largest size. You see a preview before you save. |
| **Your name** | What shows on your posts and comments. |
| **About you** | A few lines about yourself. |
| **Your websites** | "Other places on the web where people can find you." Press **Add another website** for another box, or the **×** beside one to take it away. |

Press **Save Changes**, or **Cancel** to leave things as they were.

![The Edit your profile form with fields for a photo, a name, a description and websites](../img/screens/using-profile-edit.png)

Your username, the part of your profile's address that follows `/profile/`, is the one you chose when you joined. The
settings page doesn't change it.

## Account settings

Choose **Settings** in the navigation. The page, "Account Settings", has these fields.

| Field | What it does |
|---|---|
| **Your name** | The same name as on your profile. |
| **Your email address** | Used for account recovery and communications. |
| **Your current password** | Needed only to change your email address or your password. |
| **Your new password** | Leave it blank to keep your current one. A new one needs at least 10 characters. |
| **Your timezone** | The time zone your event form starts with. |

Press **Save updates**. The page says "Your details were saved." or tells you what it couldn't do, for example that
the email address is already in use, or that your current password isn't right.

![The Account Settings page with fields for name, email, passwords and timezone](../img/screens/using-account-settings.png)

### Email and language

Idno doesn't send you email about comments, stars or followers. The email you do get is about your account: an invitation,
a password reset and, if your site has moderation turned on, notes about a report you made or action taken on
your posts.

There is no language setting for a member. Your site's administrator picks the language of the site, or lets each
browser's language decide.

## Tools & Apps

Choose **Tools & Apps** in the menu on the settings pages. It holds three things.

**The bookmarklet.** A bookmarklet is a button you keep in your browser's bookmarks bar. Drag the button on this page,
named after your site, into the bar. While you read a page elsewhere, press it to start a post about that page: a
reply, an RSVP or a status update with a link. See [Replying to a page on another site](responses.md#replying-to-a-page-on-another-site).

**Your API key.** An API key is a secret code that lets an app or a script post to your site as you, without your password.
Most people never need one. Press the box under "Your API key", which first says "Click to show", and the key appears. Treat it
like a password. Anyone who has it can post as you. If it leaks, or you stop using an app, press **Revoke** and confirm.
The old key stops working at once, any app that used it needs the new one, and the site makes a new key for you.

**Apps you have allowed.** If your site has the IndiePub plugin, the menu also lists **IndiePub**. There, under "Micropub
accounts", you see each app that has been allowed to post for you, when, and what it can do. Press **Revoke access**
to remove one. Micropub is a standard that many posting apps understand, so you can write from an app on your phone
instead of in a browser.

Other plugins may add their own pages to the same menu. The **Atmosphere** page, for Bluesky, is described in
[Your posts beyond the site](beyond-the-site.md#connecting-a-bluesky-account).

## Exporting your posts

Choose **Export Data** in the same menu. The page, "Export your data", offers two files.

- **Download RSS Feed**, under "Export as RSS", is suited to moving to another content management system or to another Idno site.
- **Download WXR File**, under "Export as WordPress (WXR)", is the format WordPress imports, and it includes dates, slugs and
  comments.

Both contain only your own posts. Tick **Include private posts?** if you want the ones that aren't public as well. Leave it
unticked if you plan to give the file to a service that might show everything it receives.

The files carry the text of your posts, not the picture and audio files. If you want those too, ask your administrator to make
a full archive of the site.

## Leaving

There is no button for closing your own account. Ask an administrator of your site to delete it. Before you do:

1. Download your posts with **Export Data**.
2. Save your pictures and audio. They aren't in the export files.
3. If you want copies on other services removed, delete the posts yourself first, because each deletion asks those
   services to remove their copy. See [Writing and sharing](writing.md#editing-and-deleting).

When an administrator deletes an account, it is closed at once. Nobody can sign in to it, and its posts are hidden. The
posts and other content are then removed. If your site federates, people who follow you on other servers are told that the
account is gone. Your username is kept back until an administrator releases it, so that nobody new can take it and be mistaken for you.

## Where next

- [Your posts beyond the site](beyond-the-site.md): Mastodon, Bluesky and feeds.
- [Staying safe](staying-safe.md): reporting problems.
