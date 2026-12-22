# Idno's lexicons

The schemas of the AT Protocol records that Idno defines itself, in the `co.idno.feed`
namespace. A member's status updates, videos, audio, photos and check-ins are written to their PDS as
these records (see `Record/FeedRecord.php`; a check-in is built by its own plugin, `IdnoPlugins/Checkin/Checkin.php`).
Events, RSVPs and bookmarks use the shared community lexicons instead, which other apps already read. They are not Bluesky records, so nothing written
with them shows up in Bluesky.

| File | Record |
|---|---|
| `co.idno.feed.status.json` | A status update |
| `co.idno.feed.video.json` | A video, by its address |
| `co.idno.feed.audio.json` | An audio file, by its address |
| `co.idno.feed.photo.json` | A photo post: up to four pictures, by their addresses, with their alt text |
| `co.idno.feed.checkin.json` | A check-in: the place (a `community.lexicon.location.geo`), what its author wrote, and the post's address |

## Publishing them

A PDS stores records of a lexicon it does not know without checking them, so the plugin
works before these are published. Publishing lets other software find the schemas
(<https://atproto.com/specs/lexicon#lexicon-publication-and-resolution>):

1. Choose the account that will hold them, and note its DID.
2. Add the DNS record `_lexicon.feed.idno.co  TXT  "did=<that DID>"`. The name is the
   namespace (`co.idno.feed`) reversed; one record covers the schemas.
3. In that account's repository, write each file as a record of the collection
   `com.atproto.lexicon.schema`, with the NSID (`co.idno.feed.status`, ...) as the record
   key and `"$type": "com.atproto.lexicon.schema"` added to the file's content.

## Changing them

Once published, a lexicon can only grow: new fields must be optional, and no field may
be removed, renamed, made required or given a tighter limit
(<https://atproto.com/specs/lexicon#lexicon-evolution>). A change that breaks those rules
needs a new name. Read the files with that in mind before publishing them.
