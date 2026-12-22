# Atmosphere

The Atmosphere plugin saves what members publish on your site to their own accounts on the Atmosphere: the
network of apps built on the AT Protocol, of which Bluesky is the best known. The posts stay on your site;
syncing only makes them easier to discover and gives members a copy in an account they own.

How each kind of post is saved is summarized on [Content types](content-types.md).

The plugin used to be called StandardSiteSync. A site that had it switched on has Atmosphere switched on after
the upgrade.

## Turning it on for the site

Switch on the **Atmosphere** plugin on the Plugins page of the administration, then open **Atmosphere** in the
administration menu and turn on **Sync members' posts to the Atmosphere**. Nothing is synced until a member
connects their own account. A site that is private (visitors must sign in) never syncs anything.

## Connecting your account

Open **Account settings**, then **Atmosphere**. Enter the handle of your AT Protocol account (for most people,
their Bluesky handle, such as `yourname.bsky.social`) and choose **Connect**. You are taken to your own server to
approve the connection, and brought back here. From then on, each post you publish or change is saved to your
account. Choose **Disconnect** to stop.

![A member's Atmosphere settings page with the handle field and Connect button](../img/screens/account-atmosphere.png)

If you already have posts, **Sync all my posts** sends them too. Posts that are already in your account are skipped,
so it is safe to run it again.

## What is published where

| A member publishes | What is saved to their account | Seen on Bluesky |
|---|---|---|
| An article | A [standard.site](https://standard.site) document, so readers such as Leaflet and Frontpage can find it | No |
| A status update | A record of its own (`co.idno.feed.status`) with the text, the link back to the post and the time | Only if the member asks (see below) |
| A video (while the Video plugin is on) | A record of its own (`co.idno.feed.video`) with the title, the description, a link to the video and a picture when there is one | Only if the member asks |
| Audio | A record of its own (`co.idno.feed.audio`), and, as a podcast episode, an entry in the member's podcast series (`live.voxport.podcast.episode` and `.series`) | Only if the member asks |
| A photo | A record of its own (`co.idno.feed.photo`) with the title, the description and up to four pictures, each with the alt text its author gave it | Only if the member asks, with the pictures |
| An event | A calendar event (`community.lexicon.calendar.event`) that calendar apps on the network can read | No |
| An RSVP to an event on the same site | An RSVP (`community.lexicon.calendar.rsvp`) that points at the event | No |
| A bookmark | A bookmark (`community.lexicon.bookmarks.bookmark`) with the address and the tags | No |
| A check-in | A record of its own (`co.idno.feed.checkin`) with the place as a visitor may see it | No |

A like, a repost and a static page are not saved. Other plugins can save their own kinds of record: see
[Your own records on AT Protocol](../developers/plugins/atproto.md).

The records of Idno's own kinds are described in the plugin's `lexicons` folder. They are not Bluesky posts, so
nothing in them shows up in a Bluesky timeline.

### Also post to Bluesky

On the Atmosphere page a member can choose **Also post my status updates, videos, audio and photos to Bluesky**. Each one is
then also written as a Bluesky post, with a link back to the post here where one is needed. Links, `@mentions` and
`#tags` in the text become clickable in the Bluesky post. A status update that replies to a Bluesky post is posted
as a reply in that thread, and one that links to a Bluesky post quotes it. A post that was already syndicated to
Bluesky by another plugin is not posted twice. A photo is posted with its pictures (up to four, each with its own alt text, and its width and height when they can be read). They are taken from the files your site stores: a picture too large for Bluesky (2 MB) is sent as the largest of its thumbnails that fits, and a picture that is not a JPEG, PNG or WebP, or has no such file, is left out. If none can be sent, the post carries a link card for the photo's page instead. A photo that an earlier version saved as an article-style document has that document replaced by the new record the next time it is saved or synced. Turning the choice off posts nothing new; a post that is already on Bluesky is still updated when it is edited, and removed when it is
deleted, made private or taken down.

### Editing, deleting and taking posts down

* Editing a post changes its record in the member's account. If the member changed that record
  themselves in the meantime, it is replaced by the version on your site. If they deleted it, it stays deleted.
* Deleting a post, making it private or draft, or a moderator taking it down or hiding it (a ban hides all of a
  member's posts) deletes its record, and its Bluesky post, from the member's account. Restoring the post
  publishes it again.
* If the Video plugin is switched off, videos are not saved to the account any more. The records already written for them are still deleted when the video is deleted, made private or taken down.
* A private site writes nothing, and a post that is not public and published is never written.

## When the connection stops working

If the site cannot save a post to your account, the Atmosphere page in your account settings says so. When the
connection has expired, nothing you publish is synced until you disconnect and connect again; then **Sync all my
posts** sends what was missed.
