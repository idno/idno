# Your posts beyond the site

This page shows you how people on Mastodon and other networks can follow you, how to connect a Bluesky account, what
leaves the site for each kind of post, and how people can follow you with a feed reader. It also says what the site
doesn't do.

Everything here applies to public posts only. A post set to **Members only** or **Private**, a draft, and a post the
moderators took down never leave the site. If your site is private, nothing leaves it at all.

## Following you from Mastodon and the fediverse

The fediverse is the name for Mastodon and the many other services that talk to one another using a standard called
ActivityPub. With the ActivityPub plugin on, which it is for a new site, anyone on one of those services can follow you.

Your address there is your username, an `@` sign, then your site's name: if you are `janedoe` on `example.com`, it
is `@janedoe@example.com`. Someone on Mastodon pastes that into the search box and presses **Follow**. Your site accepts
the follow for you. Nobody needs to approve it, and Idno doesn't show you a list of your followers.

From then on, your public posts are delivered to your followers. When you edit a post, they get the change, and when
you delete one, their servers are asked to delete it. A server that already has a copy can keep it. People on other
servers can also quote your public posts.

This works in one direction. You can't follow people on Mastodon from Idno, and the home page shows the posts of
members of your site, not a timeline from the fediverse. To read Mastodon, use Mastodon.

## Connecting a Bluesky account

Bluesky is built on the AT Protocol. The apps that use it are known together as the Atmosphere. Your administrator has
to turn on syncing for the site first. Then you connect your own account:

![The Atmosphere page in account settings, with a field for your handle and a Connect button](../img/screens/account-atmosphere.png)

1. Choose **Settings**, then **Atmosphere** in the menu on the settings pages.
2. Under "Get started", type your handle under **Your handle**, for example `yourname.bsky.social`, and press **Connect**.
3. Your own server asks you to approve the connection. Approve it, and you are brought back.

The page now tells you that you are connected. From then on, each public post you publish is also saved to your account, and
changed or deleted there when you change or delete it here. **Sync all my posts** saves the older ones, and it skips
any that are already there, so it is safe to press twice. **Disconnect** stops it.

What is saved lives in your account, but it doesn't show in your Bluesky timeline. To make some kinds of post appear
there, tick **Also post my status updates, videos, audio and photos to Bluesky** and press **Save**. It is off until you
turn it on. With it on, each of those posts also appears on Bluesky as a post, with a link back to your site when one is
needed. A photo goes with up to four pictures and their alt text. If you turn the choice off, nothing new is posted,
and posts already there stay until you delete them.

If the site can't save a post to your account, this page says so. If your connection has expired, it says "Your
connection has expired", and you disconnect and connect again, then press **Sync all my posts** to catch up.

If the page says syncing isn't currently available, your administrator hasn't turned it on.

## What is sent where

| Kind of post | To the fediverse | To your Atmosphere account | To Bluesky as a post |
|---|---|---|---|
| Status update | A note | A record | Only if you ask |
| Post | An article | A document that readers such as Leaflet can find | No |
| Photo | A note with its pictures and their alt text | A record, up to four pictures | Only if you ask |
| Bookmark | A note with your notes and a link | No | No |
| Event | An event, with its time and place | No | No |
| RSVP | A note that starts with your answer, in reply to the event | No | No |
| Location | A note, "Checked into" and the place | No | No |
| Audio | The file, attached | A record, and a podcast episode | Only if you ask |
| Video | A note with a link | A record | Only if you ask |

A location you protected with **Protect my location for 24 hours** goes without its position. Portfolios, pages the
administrator makes, and drafts don't leave the site. The Atmosphere columns apply only if you connected an account.

## Webmentions

A webmention is a short message one site sends another to say "I linked to you". When you publish a public post that
links to another page, or replies to one, your site sends that page a webmention. Sites that understand it may show
your reply or link. When another site links to yours, it sends one the other way, and your site shows the link under
your post, as a comment, a mention, a reshare or an event answer. See
[Replies, likes and responses](responses.md#what-appears-under-your-posts). You do nothing to switch this on.

## What the site doesn't do

- It doesn't show replies, likes or boosts that happen on Mastodon or Bluesky. They stay on those networks.
- It doesn't let you follow accounts on Mastodon or Bluesky, or show their posts.
- It doesn't email you when someone answers a post.
- It doesn't send anything out for a post that isn't public.

## Feeds

A feed lets someone read your posts in a feed reader. They never have to visit the site. The whole site's feed is at
`/feed.xml` (for example `https://example.com/feed.xml`), and `/rss.xml` and `/feed` give the same. For a feed of your own
posts, add `?_t=rss` to your profile's address:
`https://example.com/profile/janedoe?_t=rss`. The same works on a page of one hashtag. Every page also announces its feed
in a way that most feed readers find, so pasting a page's address into the reader is often enough.

A feed holds the posts that the person asking is allowed to see. A reader that isn't signed in gets public posts.

## Where next

- [Staying safe](staying-safe.md): reporting posts and people.
- [Your profile and account](account.md): export your posts.
- For the administrator's side of all this, see [Federation](../admin/federation.md).
