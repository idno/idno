# Your own records on AT Protocol

When the [Atmosphere](../../plugins/atmosphere.md) plugin is on and a member has connected an account, each public post
is saved to that account. Your content type decides what it is saved as. It can be one of the kinds Idno already knows
(see [How your content type is written to AT Protocol](index.md#how-your-content-type-is-written-to-at-protocol)), or a
record in any lexicon you choose: one you publish yourself, or a shared one that other apps already read.

You do not talk to the member's server. You say which collection the record belongs to and what its fields are, and
Atmosphere does the rest: it writes the record when the post is published, replaces it when the post changes, removes it
when the post is deleted, hidden or taken down, tries again when the server is unreachable, and keeps a private site's
posts to itself.

## Say what the record is

Override `asAtProtoSource()` on your entity class and return the kind `record`:

    public function asAtProtoSource(array $source): ?array
    {
        return [
            'kind'       => 'record',
            'collection' => 'com.example.recipes.recipe',
            'record'     => [
                'title'       => (string) $this->title,
                'ingredients' => array_values((array) $this->ingredients),
                'url'         => $source['url'],
                'createdAt'   => $source['created_at'],
            ],
        ] + $source;
    }

* `collection` is the name (the NSID) of your lexicon's record. Any name is yours to use except the ones Atmosphere
  writes itself (`app.bsky.feed.post`, `site.standard.document` and `.publication`, `co.idno.feed.status`, `.video`,
  `.audio` and `.photo`, `live.voxport.podcast.series` and `.episode`) and the protocol's own (`com.atproto.*`).
* `record` holds the fields exactly as your lexicon names them. Atmosphere adds `$type` and nothing else, so include
  every field your lexicon requires. `$source['created_at']` is the time the post was made, in the form a `datetime`
  field takes, and `$source['url']` is the post's address.
* Everything in `record` is public: it is copied to a server outside your site. Give only what a visitor who is not
  signed in may see.
* Return `null` when a post should not be saved at all. A record saved for it earlier is then removed.

The record's key is made from the post, so saving a post twice never makes two records.

## Point at another record

Some records answer another one: an RSVP points at an event, a review at the thing reviewed. AT Protocol calls that a
strong reference (the record's address and the fingerprint of its content). List such fields under `refs`, by the address
of the post on your site:

    return [
        'kind'       => 'record',
        'collection' => 'community.lexicon.calendar.rsvp',
        'record'     => ['status' => 'community.lexicon.calendar.rsvp#going'],
        'refs'       => ['subject' => $this->eventUrl()],
    ] + $source;

Atmosphere looks up the record of that post and writes the reference into the field. If the post has no record yet,
Atmosphere writes that post first, as long as it is public and its owner has connected an account. If it cannot be
written, your record waits until your post is next saved. If you already
hold a strong reference, give it as `['uri' => 'at://...', 'cid' => '...']` instead of an address.

## Say when the record will change

Sometimes a post reads differently later without anybody saving it: a check-in keeps its exact place back for a day,
then shows it. Give the time of that change as `changes_at` (a Unix time still to come), and Atmosphere saves the record
again once it has passed:

    'changes_at' => $this->created + 86400,

This needs the site's queue to be running a worker. Without one, the record is updated when the post is next saved.

## Attach a picture

To put a picture in a blob field, name the field under `blobs` with the id of a stored file:

    'blobs' => ['cover' => $this->coverFileId()],

The file must be one your post holds (`getAttachedFileIDs()`), and a JPEG, PNG or WebP of at most 2 MB. Atmosphere
uploads it and writes the blob into the field. A picture that cannot be uploaded is left out and the record is still
written, so do not make a blob field required unless your post always has one.

## Publish your lexicon

A member's server stores a record of a lexicon it has never heard of, so your plugin works before the lexicon is
published. Publishing it lets other software find the schema and build on your records. Keep the schema file in your
plugin (the bundled ones are in `IdnoPlugins/Atmosphere/lexicons/`, and its `README.md` has the publishing steps).

Before you invent a lexicon, look for a shared one. The
[community lexicons](https://github.com/lexicon-community/lexicon) cover calendars, bookmarks and locations, and a
record in a shared lexicon shows up in every app that reads it. The bundled plugins use them: an event is a
`community.lexicon.calendar.event`, an RSVP a `community.lexicon.calendar.rsvp`, and a bookmark a
`community.lexicon.bookmarks.bookmark`. A check-in is Idno's own `co.idno.feed.checkin`, with its position as a
`community.lexicon.location.geo`.

## What to keep in mind

* Do not refer to Atmosphere's classes: the plugin may be off or not installed, and your type must work without it.
* If your method throws, or names a collection it may not, Atmosphere cannot tell what you meant. It writes nothing for
  that post and leaves whatever the post already has on the member's account as it is.
* Test your record against your lexicon. `IdnoPlugins/Atmosphere/Tests/LexiconValidator.php` checks a record against
  schema files, and `EntitySyncTest` shows a content type being written and removed against a stand-in server.
