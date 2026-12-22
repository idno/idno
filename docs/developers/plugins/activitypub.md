# ActivityPub for plugin authors

This page says what the bundled ActivityPub plugin does with the posts of a content type of your own: when it sends them to the Fediverse, what it sends, how the delivery runs, and how to check the result.

**ActivityPub** is the protocol Mastodon and the rest of the Fediverse speak. With the ActivityPub plugin enabled, each member is an account that people on other servers can follow, and the member's public posts are delivered to those followers.

You do not call the plugin, and your plugin should not name its classes, because it may be switched off. It listens to the `saved`, `updated` and `delete` events (see [Events](events.md)) and looks at your entity when they fire. What you control is what it finds there.

## When a post is sent

The plugin sends a post when all of these are true:

* The site is public.
* `getActivityStreamsObjectType()` returns a real kind. The base `Entity` answers `entity`, and an empty answer means the same, so a record of your own that does not override the method is never sent.
* The post is public (`isPublic()`), and its publish status is `published` or empty.
* Its owner is a member who is not banned and whose account is not being deleted.
* Your `asActivityPubObject()` does not return `null` or throw (see below).

What followers' servers are then told:

| What happens to the post | What is sent |
|---|---|
| A new public, published post is saved | `Create` |
| A post that was public and published, and still is, is saved again | `Update` |
| A like, reply or webmention is added to it | Nothing: the activity does not carry them |
| A draft is saved | Nothing |
| A draft or a private post becomes public and published at a later save | `Create`: it is new to followers' servers |
| A post that was public and published is saved as private, or as a draft | `Delete`, so followers' servers take their copy away |
| A published post is deleted | `Delete` |
| A draft is deleted | Nothing: no server ever had it |
| A post is imported, or removed with its account | Nothing. When an account is deleted, followers get one `Delete` of the account |

A moderator's takedown sends a `Delete`, and restoring the post sends a `Create`. A plugin that hides posts in its own way can trigger the events the Moderation plugin does, `moderation/takedown` and `moderation/restore`, with the post as `object`. ActivityPub then sends the `Delete` or the `Create` for a public post that had been published.

## What a post looks like

The plugin builds one object for a post, in `ActivityBuilder::buildObject()`. Deliveries, the member's outbox and the post's own address all use it, so a server that fetches the post reads what a server that was sent it read.

| Part of the object | Comes from |
|---|---|
| `type` | `Article` when the kind is `article`, otherwise `Note` |
| `id` | `publicId()` |
| `url` | `getURL()` |
| `name` (articles only) | `getPublicTitle()` |
| `content` | `getFormattedContent()`: the `body`, with links and hashtags made, and paragraphs for the kind `note` |
| `published`, `updated` | `created` and `updated`; `updated` only when later than `created` |
| `tag` | The hashtags in `getDescription()` and in `tags` |
| `attachment` | `getFormattedAttachments()`: the images in the body |
| `inReplyTo` | The first of `getReplyToURLs()`, when `isReply()` is true |
| `location` | `publicLocation()`, only when the position is precise |

A type with a different shape overrides `asActivityPubObject(array $object): ?array`, which gets this object and returns it changed. [How your content type appears on the fediverse](index.md#how-your-content-type-appears-on-the-fediverse) lists what you may and may not change. Three things to know beyond that page:

* **Attached files do not travel by themselves.** `attachFile()` keeps a file on your post, but only images written into the body are in `attachment`. Photo and Media add their own files in `asActivityPubObject()`. This is Photo's way, cut down:

        function asActivityPubObject(array $object): ?array
        {
            $files = [];
            foreach ($this->getAttachments(false) as $attachment) {
                if (empty($attachment['url'])) {
                    continue;
                }
                $files[] = [
                    'type'      => 'Image',
                    'mediaType' => (string) ($attachment['mime-type'] ?? 'image/jpeg'),
                    'url'       => $attachment['url'],
                ];
            }
            if ($files !== []) {
                $object['attachment'] = $files;
            }

            return $object;
        }

* **Send what a visitor may read.** Other servers are never signed in. Use `getPublicTitle()` and `publicLocation()` rather than the stored title and location, as Check-in does.
* **To keep a type out of the Fediverse**, return `null` from `asActivityPubObject()`, as StaticPages does. The post still has a kind, so it can be syndicated. Returning `false` from `getActivityStreamsObjectType()` takes the type out of both, which suits a record that is not content, as the Moderation plugin's records do.

## A private site

A private site federates nothing. It has no actor, inbox or outbox, and every ActivityPub address answers "not found". Each request and each delivery asks again, so making the site public or private takes effect at once. A delivery queued while the site was public is refused when it runs on a private one, and posts made while it was private are not sent when it is public again. [Private sites](../../admin/private-sites.md) lists what stops.

## How delivery uses the queue

For each follower inbox (a shared inbox counts once for each server) the plugin queues the event `activitypub/deliver`, with `user_id`, `activity` and `inbox`. The worker signs the activity with the member's key and posts it through the remote client ([Making outbound HTTP requests](http.md)). The activity is built when the post is saved, so followers receive the post as it was at that save.

Without the asynchronous queue, the queue runs each event at once, inside the request of the member who saved. The plugin logs a warning that says so. `Main::deliversInBackground()` tells you which case a site is in. A delivery that fails is logged and not tried again. See [Events that run later](events.md#events-that-run-later) and [Running background services](../../install/advanced.md).

## If your plugin tells other servers things itself

Keep the same promises the plugin keeps:

* Send nothing from a private site: check `\Idno\Core\Idno::site()->config()->isPublicSite()`.
* Send only public, published posts.
* Do nothing while `\Idno\Core\Idno::announcementsSuppressed()` is true. It is true during an import and while an account is removed, and a listener that announces a deletion must stay quiet then.
* Do slow work through the queue.

## What the plugin does not do

* **It does not store or show anything inbound but follows.** The inbox takes a `Follow` (accepted at once), the `Undo` of a follow, the deletion of a remote account, and a request to quote a public post. A like, a boost, a reply or any other activity is answered with 202 and thrown away, so a reply from Mastodon never appears under the post.
* **It does not follow anyone.** The actor's following count is 0.
* **It has no event for changing an activity.** `asActivityPubObject()` is the extension point.
* **It does not send your files.** Add them in `asActivityPubObject()`, as above.

## Checking your type's output

1. On a public site with the plugin enabled, publish a public post of your type.
2. Ask for its address as ActivityPub. This is the object followers get:

        curl -H 'Accept: application/activity+json' https://example.com/recipe/1a2b3c/flatbread

    A 406 with an `error` means the page is not given to other servers: the post is not public, or its type answered `null`. A 403, 404 or 410 means the post is gone, or the one asking may not read it: `curl` is not signed in, so a draft is refused this way.
3. To see deliveries, run `php bin/console service-event-queue --once`. It prints a line for each event it takes, `activitypub/deliver` for each inbox, so a post with no followers queues none.
4. In a test, `ActivityBuilder::buildObject($post)` returns the array, or `null`. `IdnoPlugins/ActivityPub/Tests/PostObjectTest.php` builds posts of a type of its own.

## Where next

* [How your content type appears on the fediverse](index.md#how-your-content-type-appears-on-the-fediverse)
* [Syndication and webmentions](syndication.md)
* [Events](events.md)
* [AT Protocol for plugin authors](atmosphere.md)
* [Your own records on AT Protocol](atproto.md)
* [Federation](../../admin/federation.md)
