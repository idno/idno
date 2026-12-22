# Content types

This page lists each kind of post your site can hold, which plugin provides it, and how it appears to people on other
networks: on the fediverse (Mastodon and other servers that speak ActivityPub) and on the AT Protocol (the network
Bluesky is built on). Read it to decide which plugins to turn on, and to know what your members' posts look like
outside your site.

Only public, published posts leave your site, and nothing leaves a [private site](../admin/private-sites.md). The
**ActivityPub** plugin sends posts to the fediverse. The **Atmosphere** plugin saves posts to a member's own AT
Protocol account, once that member has connected one. See [Federation](../admin/federation.md) for what you set up, and
[Atmosphere](atmosphere.md) for what a member sees.

## At a glance

| Post | Plugin | On the fediverse | On the AT Protocol |
|---|---|---|---|
| [Status update](#status-updates) | Status updates | A note | A status record, and a Bluesky post if the member asks |
| [Article](#text-posts) | Text posts | An article, with its title | A standard.site document |
| [Photo](#photos) | Photos | A note with the pictures attached, each with its alt text | A photo record with up to four pictures, and a Bluesky post if the member asks |
| [Audio](#audio) | Audio | A note with the file attached | An audio record and a podcast episode, and a Bluesky post if the member asks |
| [Video](#video) | Video | A note with a link to the video | A video record, and a Bluesky post if the member asks |
| [Event](#events-and-rsvps) | Events | An event | A calendar event that calendar apps on the network can read |
| [RSVP](#events-and-rsvps) | Events | A note in reply to the event | An RSVP to the event's record, for an event on the same site |
| [Check-in](#check-ins) | Checkin | A note, with the place when it is precise | A check-in record, with the place as a visitor may see it |
| [Bookmark](#bookmarks) | Bookmark | A note with a link to the page | A bookmark record; a like or repost is not saved |
| [Page](#static-pages) | Static pages | Not sent | Not saved |

On the fediverse, a post that replies to another one is sent as a reply, hashtags are sent as tags, and anyone may quote
a public post. A member's followers see a post when it is published, and are told when it is changed or deleted. A post
a moderator takes down is deleted on the servers that received it.

## Status updates

The **Status updates** plugin (a short message, optionally in reply to another post) is on for a new site.

- **Fediverse:** a note with the text. When the update replies to a post, it is sent as a reply to that post.
- **AT Protocol:** a record of its own (`co.idno.feed.status`) with the text, the link back to the post and the
  time. It does not show up in a Bluesky timeline unless the member turns on **Also post my status updates, videos,
  audio and photos to Bluesky**. Then it is also a Bluesky post: a reply in the thread when it replies to a Bluesky post,
  a quote when it links to one.

## Text posts

The **Text posts** plugin (articles with a title and a longer body) is on for a new site.

- **Fediverse:** an article, with the post's title as its name.
- **AT Protocol:** a [standard.site](https://standard.site) document, so readers such as Leaflet and Frontpage can find
  it. Articles are not Bluesky posts.

## Photos

The **Photos** plugin is on for a new site. A photo post holds one or more pictures, a title and a description.

When someone writes a photo post, **Add photos** takes several pictures at once, up to ten at a time, and more can be
added later by editing the post. Each picture has its own box, "Describe this picture for people who cannot see it":
its **alt text**, which a screen reader reads aloud in place of the picture and which anyone sees when the picture does
not load. An alt text is kept as one line of plain text of at most 1,500 characters. A picture with no alt text uses the
post's title in its place on your site, and is sent with no description to other servers, so ask members to write one.

A post with several pictures is shown as a **carousel**: one picture at a time, shown whole in a square frame, on the
post's page and in streams. Visitors move through it with previous and next buttons, the arrow keys, or by swiping or
scrolling sideways, and a row of dots under the picture shows where they are and goes to a picture when its dot is chosen (a screen reader is told "Picture 2 of 5"). Without scripts the pictures are a
row that scrolls sideways. A feed lists every picture.

![A photo post with several pictures shown as a carousel, with a next button and a row of dots under it](../img/screens/using-carousel.png)

- **Fediverse:** a note with the title and description, and every picture attached, each with its alt text as its
  description.
- **AT Protocol:** a record of its own (`co.idno.feed.photo`) with the title, the description and up to four pictures,
  each with its alt text. As a Bluesky post, a photo carries up to four pictures too, each with its alt text. See
  [Atmosphere](atmosphere.md#also-post-to-bluesky) for how pictures are chosen and resized.

## Audio

The **Audio** plugin (its folder is `Media`) takes an uploaded audio file, and turns your site into a podcast.

- **Fediverse:** a note with the title in bold and the description, and the file attached as audio. A video file is
  attached as video.
- **AT Protocol:** a record of its own (`co.idno.feed.audio`), and, as a podcast episode, an entry in the member's
  podcast series. It becomes a Bluesky post only when the member asks.

## Video

The **Video** plugin is not on for a new site. It posts a video that lives on another service (see [Video](video.md)).

- **Fediverse:** a note with a link to the video.
- **AT Protocol:** a record of its own (`co.idno.feed.video`) with the title, the description, the address of the video
  and, for a YouTube video, the video's own picture. A video in a Bluesky post is saved as a quote of that post. It
  becomes a Bluesky post only when the member asks. Videos are saved only while the Video plugin is on.

## Events and RSVPs

The **Events** plugin posts an event, with its name, summary, start and end times and place, and lets members reply to
one.

- **Fediverse:** an event, with its name, summary, start and end times and place. An RSVP is a note in reply to the
  event that begins with the answer ("Yes:", "No:" or "Maybe:") and then what the member wrote.
- **AT Protocol:** an event is a calendar event in the shared community lexicon (`community.lexicon.calendar.event`), with its
  name, description, start and end and a link to its page, so calendar apps on the network can list it. A place that is a
  web address makes it a virtual event at that address; a place in words is given as a link to the event's page, named by
  the place. An RSVP to an event on
  the same site is an RSVP record (`community.lexicon.calendar.rsvp`) that points at the event's record, with the answer
  as going, interested or not going. An RSVP to an event on another site is not saved.

## Check-ins

The **Checkin** plugin posts a place, with an optional note.

- **Fediverse:** a note that begins "Checked into" and the place, followed by what the member wrote. When the post has an
  exact position, it is sent as a place with its coordinates. A member can protect a check-in's location for 24 hours
  after posting it. While it is protected, the place is not named and no location is sent.
- **AT Protocol:** a record of its own (`co.idno.feed.checkin`) with what the member wrote, a link to the post and the
  place. A protected check-in is saved without the name and address of the place and with an inexact position; it is not
  rewritten when the protection ends unless the post is saved again.

## Bookmarks

The **Bookmark** plugin (its folder is `Like`) saves a link to a page, with the member's own comment. The same plugin
makes likes and reposts.

- **Fediverse:** a note with the member's comment and a link to the page, named by the page's title.
- **AT Protocol:** a bookmark is a record in the shared community lexicon (`community.lexicon.bookmarks.bookmark`) with the
  address and the tags, so bookmark apps on the network can list it. A like or a repost is not saved: on the AT Protocol
  those point at a record, and a web page is not one.

## Static pages

The **Static pages** plugin makes pages that stand apart from the stream, such as an "about" page. A page is part of the
site, not a post: it is not sent to the fediverse and not saved to the AT Protocol. See
[Plugin settings](../admin/plugin-settings.md#pages).

## Portfolios

[Portfolios](portfolios.md) collect posts into lists on a member's profile. A portfolio is not a post and is not sent
anywhere.

## Where next

- What each bundled plugin does: [Official plugins](project.md).
- Setting up federation: [Federation](../admin/federation.md).
- Writing your own content type: [Writing plugins](../developers/plugins/index.md).
- Saving your own kind of record to the AT Protocol: [Your own records on AT Protocol](../developers/plugins/atproto.md).
