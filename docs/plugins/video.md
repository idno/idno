# Video

The **Video** plugin lets members post a video that lives on another service. They paste its address, and Idno shows
the video's player on the post, with a link to the video where it is hosted.

The plugin is bundled but not switched on for a new site. Switch it on from the Plugins page of the administration.

## Where the videos can come from

- YouTube (including Shorts, and `youtu.be` links), Vimeo, Dailymotion and TikTok. Idno recognises these from the
  address alone.
- Bluesky: paste the address of a post that has a video. Idno asks Bluesky's public service about the post once, when
  it is saved, and the video plays in the browser from Bluesky's own video host. A short script helps browsers
  that cannot play that kind of stream.
- PeerTube and Loops. Anybody can run a PeerTube or Loops server, so the address alone proves nothing. When a member
  posts one, Idno asks that server whether it really has the video, and only then shows its player.

A start time in the address (`?t=1m30s` and the like) is kept.

## Posting a video

Choose **Video** when you write a new post, paste the address, add a title and some text if you like, and publish. If
the address is not one Idno can use, the form says so and nothing is posted. Only the person who posted a video (or an
administrator, as with any post) can change or delete it.

## What the administrator controls

Open **Video** in the administration menu.

- **Videos from PeerTube and Loops.** Because these servers can be anywhere, you can turn them off, and then only the
  services named above are accepted. Videos already posted from them are shown as a plain link.
- **Blocked hosts.** A list of PeerTube or Loops servers (one a line) that members cannot post from. A video already
  posted from a blocked host is shown as a link only.

If the site's configuration fixes these settings, the page says so.

## What visitors get

The player is the service's own, in a frame. The frames of PeerTube and Loops servers, which nobody has vouched for,
are sandboxed and sent no referrer, and the post says which server the video is on. The plugin's style sheet and
script load only on a page that shows a video.

Each post is marked up for the IndieWeb: the post is an `h-entry` and the link to the video is a `u-video`. A feed gets
the link, not the player. The post is sent to the Fediverse as a note with a link to the video.

## Upgrading from 1.x

Videos posted on Idno 1.x keep their addresses. They are shown as before while the Video plugin is on: the upgrade
leaves it on if it was on, and otherwise you switch it on from the Plugins page.
