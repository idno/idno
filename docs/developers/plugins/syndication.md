# Syndication and webmentions

This page is for a plugin that sends a member's posts to another service, and for a content type or page that talks to other sites with webmentions.

Idno follows the IndieWeb idea called **POSSE**: publish on your own site, syndicate elsewhere. A member writes a post here and chooses which other services get a copy. A **webmention** is how one website tells another "I linked to you", and it is what makes replies and likes work between independent sites.

## Syndication

### How a post reaches a service

1. Your plugin **registers a service** with `Idno\Core\Syndication`, naming the kinds of post it takes. The **kind** is what `getActivityStreamsObjectType()` returns: `note`, `article`, `image`, `event` and so on.
2. The edit form of each of those kinds draws a button for the service, for a member the service is switched on for.
3. The member ticks it and publishes. `Entity::publish()` saves the post and calls `syndicate()`, which triggers `post/<kind>` and `syndicate`. For each service or account the member ticked, the `Syndication` component queues one event named `post/<kind>/<service>`, for example `post/note/bananagram`.
4. Your listener hears that event, sends the post, and records the address of the copy on it.

Nothing is queued for a draft, during an import, or outside a page (a script or a cron job has no form to read).

### Registering a service

Register in `registerEventHooks()` of your `Main`, as the Webhooks plugin does:

    function registerEventHooks()
    {
        \Idno\Core\Idno::site()->syndication()->registerService('bananagram', function () {
            $member = \Idno\Core\Idno::site()->session()->currentUser();

            return $member && !empty($member->bananagram_token);
        }, ['note', 'article']);
    }

* `registerService($service, $checker, $content_types)` takes the service's name (made lower case), a function that says whether the signed-in member has the service switched on, and the kinds it takes. Idno calls the function when it draws a form, not while your plugin loads, so it may read the member. Here the member has connected an account, whose token you keep on the member, never printed. See [Storing and finding data](data.md).
* `registerServiceAccount($service, $username, $display_name)` adds an account, and the member gets one button for each. Accounts are registered while plugins load, before anyone is known, so they are the site's, as Webhooks does for each hook an administrator saved. The `$username` comes back as `syndication_account` in the event. A service with no accounts has one button, and `syndication_account` is `false`.

Each edit form draws the choices with a line like this one from the Status plugin. A content type of your own adds the line to its form with its own kind:

    {{ idno_include('content/syndication', {services: syndication_services('note'), content_type: 'note', posseLinks: object.getPosseLinks()}) }}

The generic button is enough. To change it, add `content/syndication/<service>.html.twig` to your plugin's `templates/default/` folder, or `content/syndication/icon/<service>.html.twig` for an icon. A service that already has a copy of the post is shown disabled.

### Sending the post

Write the listener as a service in `Service/`. The site's HTTP client suits a service's own fixed API; see [Making outbound HTTP requests](http.md).

    #[AsEventListener(event: 'post/note/bananagram')]
    #[AsEventListener(event: 'post/article/bananagram')]
    public function send(Event $event): void
    {
        $post = $event->data()['object'] ?? null;
        if (!$post instanceof Entity || !$post->isPublic()) {
            return;
        }
        $member = $post->getOwner();
        if (!$member || empty($member->bananagram_token)) {
            return;
        }

        $response = $this->client->request('POST', 'https://api.bananagram.example/v1/posts', [
            'auth_bearer' => (string) $member->bananagram_token,
            'json'        => ['text' => $post->getPublicTitle() . ' ' . $post->getSyndicationURL()],
            'timeout'     => 15,
        ]);
        if ($response->getStatusCode() !== 201) {
            return;
        }
        $address = UrlValidator::httpUrl($response->toArray(false)['url'] ?? '');
        if ($address === '') {
            return;
        }

        // The queue holds the post as it was when the member published: read it again before saving
        $current = $post::getByID($post->getID());
        if ($current instanceof Entity) {
            $current->setPosseLink('bananagram', $address, 'Bananagram');
            $current->save();
        }
    }

`$this->client` is a `Symfony\Contracts\HttpClient\HttpClientInterface` taken in the constructor of a `final` service ([Services](services.md)). `Entity` is `Idno\Common\Entity`, `Event` is `Idno\Core\Event` and `UrlValidator` is `Idno\Core\UrlValidator`. The attribute is explained in [Events](events.md#listening-from-a-service).

The event carries `object` (the post), `object_type` and `syndication_account`.

### Recording the copy

`setPosseLink($service, $url, $identifier = '', $item_id = '', $account_id = '', $other_properties = [])` adds the address of a copy to the post. It saves nothing, so call `save()` after, and it returns `false` for an empty service or address. Pass the account's `$data['syndication_account']` as `$account_id` and its button stays disabled once there is a copy.

The post's page then lists its copies under "Also on:". Each is a link marked `u-syndication`, and `rel="syndication"` on the post's own page, so other sites can see where the copies are. The `content/syndication/links` template draws it inside `entity/shell`, and prints only an http or https address. The Webhooks plugin records none: it posts and reads no answer.

### Things to get right

* **The listener usually runs in the queue**, later, as the member who published, and outside their request. Take what you need from the event and the post. With the default queue it runs at once.
* **Idno does not check who may see the post.** It queues the event for any access. Check `isPublic()` before you make a public copy, and send what a visitor may read: `getPublicTitle()`, not the stored title.
* **A private site does not stop it.** The member chose the service for this post, so the Webhooks plugin sends there too ([Private sites](../../admin/private-sites.md)). If your copy would give away more than the member chose, check `\Idno\Core\Idno::site()->config()->isPublicSite()`.
* **Saving fires `updated`**, so with the ActivityPub plugin on, followers are sent an `Update` of the post. The event carries `was_public`, which says whether the post was published and readable by everybody before the save (`true`, `false`, or `null` when that is not known). Use it to tell a post that has just become public from one that already was.
* **Taking a copy down.** Deleting a post triggers `delete/<kind>` and `unsyndicate`. Check `\Idno\Core\Idno::announcementsSuppressed()` first and do nothing when it is true, as it is while an account is removed.

## Webmentions

### Sending

When a post is public and published, tell the pages its text links to. Call `\Idno\Core\Webmention::queueMentions($pageURL, $text)` after a successful save, and again from `deleteData()`, so that the pages you mentioned hear the post has gone. This is the Recipe plugin of [your first plugin](first-plugin.md), with the call added:

    function saveDataFromInput()
    {
        // ... read the form and handle a draft, as before ...
        $this->setPublishStatus('published');
        if (!$this->publish()) {
            return false;
        }
        if ($this->announcesMentions()) {
            \Idno\Core\Webmention::queueMentions($this->getURL(), \Idno\Core\Idno::site()->template()->parseURLs($this->getDescription()));
        }

        return true;
    }

    function deleteData()
    {
        if ($this->announcesMentions()) {
            \Idno\Core\Webmention::queueMentions($this->getURL(), \Idno\Core\Idno::site()->template()->parseURLs($this->getDescription()));
        }
    }

`$text` is HTML with its addresses made into links: build it here, because the worker has no template. `announcesMentions()` is true for a public post that is published, never for a draft. `queueMentions()` queues the event `webmention/sendall`, so with the asynchronous queue the save makes no request to other sites. It queues nothing on a private site, during an import, or when the request asked for none (`nomention`). A link to another post of your own site needs no webmention: it is recorded on that post at once, even on a private site.

A reply is marked with the class `u-in-reply-to` on its link to the post it answers, as the Status plugin does in `getDescription()`. That is how the other site knows it is a reply and not just a mention. A type that answers a post of this site as a like, a repost or a bookmark overrides `responseProperties()` to say so.

### Receiving

A post of your content type takes webmentions when it has a page: the `addRoute('/recipe/:id/.*', '\Idno\Pages\Entity\View')` line of your plugin's `registerPages()`. You implement nothing else. The site's webmention endpoint is `/webmention/`, advertised on every page. When a mention arrives, `Entity::addWebmentions()` reads the sender's page and stores a `reply`, `like`, `share`, `rsvp` or `mention` as an **annotation**, shown under the post. A sender whose page now answers 410 withdraws its mention.

To react, listen to `annotation/add/<subtype>`, which carries `annotation` and `object`:

    \Idno\Core\Idno::site()->events()->addListener('annotation/add/reply', function (\Idno\Core\Event $event) {
        $data       = $event->data();
        $post       = $data['object'];
        $annotation = $data['annotation'];
        // ...
    });

To refuse one, listen to `annotation/save` and answer `false`. Everything in an annotation was written by someone else's server: escape it, and put an address in `href` or `src` only after `\Idno\Core\UrlValidator::httpUrl()` (`|http_url` in Twig). See [Permissions and escaping](security.md).

### Which addresses accept a mention

`Idno\Http\Webmention\WebmentionTargets` decides this before the sender's page is fetched. An address is a target only when:

1. It is on the site's own host, as `url` sets it, or on a host in `previous_addresses`. The `www.` twin of a host and a subdomain are not the site's.
2. The page behind it has a service that takes mentions for that route. Posts, shortlinks and profiles have one. Feeds, search, tag pages and a plugin's plain controller have none.
3. The service says the address names something there that a visitor may read. A draft, a private post, a deleted post and one that never existed all get the same answer.

Anything else is refused with `target_not_found`, and the endpoint makes no request for it.

### A page of your own

A page that is not a post takes mentions through a service that implements `Idno\Http\Webmention\ReceivesWebmentions`. [Pages](pages.md#receiving-webmentions) shows the StaticPages plugin's `StaticPageWebmentions`, tagged with the name of the page's `#[SitePage]`. A receiver may take mentions only for pages your plugin adds, and a page of yours takes none while the plugin is off.

## WebSub

When a public post is published on a public site, Idno tells the site's WebSub hub, if the administrator set one, so subscribers hear of it. Any type published with `publish()` gets this without code from you.

## Where next

* [ActivityPub for plugin authors](activitypub.md)
* [Events](events.md)
* [Making outbound HTTP requests](http.md)
* [Permissions and escaping](security.md)
* [Federation](../../admin/federation.md)
