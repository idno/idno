# AT Protocol for plugin authors

This page says what the bundled Atmosphere plugin does with the posts of a content type of your own: when it writes them to a member's AT Protocol account, what it writes, how the write runs, and how to check the result.

The **AT Protocol** is the network Bluesky is built on. With the Atmosphere plugin enabled, a member can connect their own account, and their public posts are saved there. It is the companion of [ActivityPub for plugin authors](activitypub.md).

You do not call the plugin, and your plugin should not name its classes, because it may be switched off. It listens to the `saved`, `updated` and `delete` events (see [Events](events.md)) and looks at your entity when they fire. What you control is what it finds there.

## When a post is written

A post is written to its owner's account, whoever saved it, when all of these are true:

* The plugin is enabled, and an administrator has turned on **Sync members' posts to the Atmosphere**.
* The site is public. A private site writes nothing, and a post saved on one never reaches the PDS (the member's own server).
* The owner has connected an account.
* `getActivityStreamsObjectType()` returns a real kind. The base `Entity` answers `entity`, and an empty answer means the same, so a record of your own that does not override the method is never written.
* The post is public (`isPublic()`) and its publish status is exactly `published`. Unlike ActivityPub, an empty status does not count.
* Your `asAtProtoSource()` does not return `null`. If it throws, or answers with something that is not a source of a kind the plugin knows, the plugin cannot tell what you meant: it writes nothing for the post, takes nothing away, and logs one warning that names your class.

What then happens, event by event:

| What happens to the post | What is written |
|---|---|
| A new public, published post is saved | The post's record |
| A public, published post is saved again | The record is replaced under the same key. A standard.site document is sent again at every save; a record of another kind only when what it would hold has changed. A record the member deleted on their own account is not put back |
| A like, reply or webmention is added to it | Nothing: the record does not hold them |
| A draft is saved | Nothing |
| A draft is published | The post's record |
| A post that was written is saved as private, or as a draft | Its records are deleted: the document or record, and the Bluesky post and podcast episode if it had them. Unlike ActivityPub, this does take it away |
| A published post is deleted, or a post that has a record | Its records are deleted |
| A draft that was never written is deleted | Nothing |
| A post is imported | Nothing. It is written when its owner next uses "Sync all my posts" |
| An account is removed | Nothing for each post: the records stay on the member's own account. The plugin logs how many removals were still waiting |
| A member disconnects | Nothing from then on. Records already written stay. Removals that were waiting are tried once first |
| A moderator takes a post down, or a ban hides it | Its records are deleted: a takedown makes the publish status `removed` or `hidden`, and the plugin sees only that the post is no longer published |
| A post is restored | The record is written again under the same key |
| The site is made private | Nothing at once. A post that has a record loses it the next time that post is saved |

The plugin does not listen to `moderation/takedown` or `moderation/restore`. A plugin that hides posts in its own way has to save them so that they are no longer public and published.

## What is written by default

A post whose type says nothing becomes a [standard.site](https://standard.site) document. `ATProtoClient::putDocument()` builds it from the post itself:

| Part of the document | Comes from |
|---|---|
| Key | The post's record id |
| `title` | `getPublicTitle()` |
| `description` | `getDescription()` |
| `path` | `getURL()`, as a path under the site's address |
| `content` | `getBody()`, as HTML |
| `publishedAt` | `created` |
| `site` | The member's publication record, `self`, which the plugin writes when the member first uses "Sync all my posts" |

For the kind `document`, the plugin reads only the kind from what `asAtProtoSource()` returns. Changing `title` or `html` in `$source` changes nothing, so to write something else, change the kind. The page's `<head>` then carries `<link rel="site.standard.document">`, and for a kind `record` it carries `<link rel="alternate" href="at://...">`.

A Bluesky post is written too only for the kinds `status`, `video`, `media` and `photo`, and only for a member who turned on **Also post my status updates, videos, audio and photos to Bluesky**. A post that is already on Bluesky is kept in step whatever the member chooses now, and a post that another plugin already syndicated there is not posted twice. A reply to something that is not a Bluesky post is not posted. A kind `document` or `record` never becomes a Bluesky post.

The kinds, and what you give for each, are in [How your content type is written to AT Protocol](index.md#how-your-content-type-is-written-to-at-protocol) and [Your own records on AT Protocol](atproto.md). Beyond `asAtProtoSource()`, the plugin reads `isPublic()`, `getPublishStatus()`, `getOwner()`, `getID()`, `getURL()`, `getPublicTitle()`, and `created`, `title`, `body` and `tags`.

## How the write runs

The plugin never writes during your save. It queues one of these events, with the post as `object`:

| Event | When |
|---|---|
| `atmosphere/sync` | A post is to be written. Queued again, delayed, for a post that gives a `changes_at` time |
| `atmosphere/unsync` | A post that has a record is no longer public and published |
| `atmosphere/delete` | A post is being deleted |
| `atmosphere/backfill` | One post of "Sync all my posts"; carries `entity_id` |
| `atmosphere/removals` | Delayed. Tries again to delete records the member's server refused; carries `member_id` |

The worker reads the post again from storage before it acts, so what it does follows the post as it is then. A post deleted meanwhile is not written, and one made private meanwhile is taken away.

Without the asynchronous queue, the queue runs each event at once, inside the request that saved the post, so a slow PDS slows publishing. Nothing is queued for later then: a `changes_at` time or a retry waits for the post's next save. `Idno::site()->queue()->isAsynchronous()` tells you which case a site is in. See [Events that run later](events.md#events-that-run-later) and [Running background services](../../install/advanced.md).

A write that fails is logged as an error, and your post is saved all the same. The queue does not retry the event. The member's settings page says the last attempt failed, with the date, and the server's HTTP status and error name. The write is tried again the next time that post is saved, or by "Sync all my posts". A connection the server no longer accepts shows "Your connection has expired", and nothing is written until the member disconnects and connects again. A later success clears the notice. A delete that fails is kept and tried again, five minutes later and then four times as long each time, up to six tries.

## Syncing older posts

"Sync all my posts" on the member's Atmosphere settings page walks every post of the member whose publish status is `published`, of every type, and queues `atmosphere/backfill` for each that passes the tests above. A post that already has its record is left alone, so your type is included if it is written at all, and running it twice is safe. It writes the publication record first. Without the asynchronous queue, the posts are written one after another during the request. It does nothing on a private site, while the site setting is off, or for a member who is not connected.

## What the plugin does not do

* **It reads nothing inbound.** A like, repost or reply on Bluesky never appears under your post. The only requests it makes of Bluesky are looking up a post that a status update replies to, quotes or mentions.
* **It has no event for changing what is written.** `asAtProtoSource()` is the extension point.
* **It has no console command.** Only the queue worker, `service-event-queue`, is involved.

## If your plugin writes to AT Protocol itself

The plugin offers no supported way to do it. Do not call its classes, and do not read the session it keeps on the member, because that holds the member's tokens. Describe your post in `asAtProtoSource()` and let the plugin write it, keep it in step and take it away. A collection the plugin writes itself, or that begins `com.atproto.`, cannot be named by a type.

## Checking your type's output

1. On a public site with the plugin on, connect a test account and publish a public post of your type.
2. Run `php bin/console service-event-queue --once` (it needs the asynchronous queue). It prints a line for each event it takes, so you should see `atmosphere/sync`. No line means one of the conditions above is false.
3. Open the post. A document or record shows its `at://` address in the page's `<head>`. Fetch that record from the member's PDS:

        curl 'https://pds.example/xrpc/com.atproto.repo.getRecord?repo=did:plc:abc&collection=com.example.recipes.recipe&rkey=3kabc'

4. Look at the member's Atmosphere settings page for a failure notice, and the log for lines that start `Atmosphere:`.
5. In a test, build the source without a network. This is `EntitySyncTest`, cut down; it needs your lexicon file in `lexicons/` beside your plugin:

        public function testARecipeIsWrittenAsARecordThatItsLexiconAccepts(): void
        {
            $recipe = new Recipe();
            $recipe->title = 'Flatbread';
            $recipe->ingredients = ['flour', 'water'];
            $recipe->setAccess('PUBLIC');
            $recipe->setPublishStatus('published');
            $this->assertNotFalse($recipe->save(true));

            $sources = new PostSource(Idno::site()->config(), Idno::site()->language(), Idno::site()->plugins(), new NullLogger());
            $source = $sources->source($recipe);

            $this->assertSame('record', $source['kind']);

            $validator = new LexiconValidator(dirname(__DIR__) . '/lexicons');
            $this->assertSame([], $validator->validateRecord(['$type' => $source['collection']] + $source['record']));
        }

    `PostSource` is in `IdnoPlugins\Atmosphere\Service` and `LexiconValidator` in `IdnoPlugins\Atmosphere\Tests`. A test may name the plugin's classes; your plugin's own code should not. `EntitySyncTest` goes further, with the PDS replaced by a mock HTTP client.

## Where next

* [How your content type is written to AT Protocol](index.md#how-your-content-type-is-written-to-at-protocol)
* [Your own records on AT Protocol](atproto.md)
* [ActivityPub for plugin authors](activitypub.md)
* [Events](events.md)
* [Atmosphere](../../plugins/atmosphere.md)
* [Private sites](../../admin/private-sites.md)
