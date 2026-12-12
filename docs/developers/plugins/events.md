# Events

Idno tells plugins what is happening on the site by triggering events: a post is saved, a page starts, the plugins have loaded. A plugin listens to an event to react to it, and some events ask the listener for an answer.

An event has a name, such as `saved`, and carries data. A listener gets an `Idno\Core\Event`:

* `$event->data()` is the array of data the event was triggered with.
* `$event->response()` is the answer so far, and `$event->setResponse($value)` sets it. What a listener answers, and whether it should, depends on the event.
* `$event->keepResponseWhen($rule)` is for the code that triggers an event, to say which answers stay. When the response so far is one the rule accepts, a later `setResponse()` changes nothing, so the first acceptable answer wins.

## Listening from Main

Add a listener in your plugin's `registerEventHooks()` with `addListener($event, $listener, $priority)`:

    function registerEventHooks()
    {
        \Idno\Core\Idno::site()->events()->addListener('saved', function (\Idno\Core\Event $event) {
            $eventdata = $event->data();
            $object    = $eventdata['object'];
            // Do something with $object
        });
    }

The function you pass runs later, when the event fires, so it may read the request; what `registerEventHooks()` itself may do is in [Send nothing while registering](class.md#send-nothing-while-registering).

## Listening from a service

A method of a class in your plugin's `Service/` folder (or `Http/` or `Console/`) can listen with Symfony's `#[AsEventListener]`. The method takes the `Idno\Core\Event`:

    namespace IdnoPlugins\MyPlugin\Service;

    use Idno\Core\Event;
    use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

    final class Marker
    {
        #[AsEventListener(event: 'saved')]
        public function mark(Event $event, string $name): void
        {
            // ...
        }
    }

The method may take the event's name as a second argument, as above. The service takes what it needs in its constructor, as any service does; see [Services](services.md). Both kinds of listener hear the same events under the same names. A listener declared with the attribute:

* is called only while your plugin is enabled
* gets the event in the queue's worker too, when an event that was queued runs
* hears the events Idno triggers while it starts, from `plugins/loaded` on, so it can sign a request in on `user/auth/request`
* can also listen to one of Symfony's own events, such as `kernel.request`. In debug mode the profiler lists it as `PluginListener::__invoke`, the wrapper that checks your plugin is enabled

If the method the attribute names does not exist, your plugin is left out as one that could not be loaded, with the reason on the plugins page.

## Order

Listeners run in the order of their priorities. A higher priority runs first, and the default is 0. At the same priority, listeners declared with the attribute run before those added with `addListener()`. Pass the priority as the third argument of `addListener()` and as `priority:` in the attribute.

## Events a plugin hears

These are events a plugin listens to most. The data is what the event carries.

| Event | When | Data |
|---|---|---|
| `plugins/loaded` | The enabled plugins have been built | none |
| `page/ready` | A page begins, before it sends anything. Error pages and HEAD requests have it too | none |
| `page/head` | A page's headers are built | `page`; for a HEAD request, `page_class` and `arguments` |
| `saved` | A new post is stored | `object` |
| `updated` | A stored post is saved again | `object`, `annotations_only` |
| `deleted` | A post is deleted | `object` |
| `user/auth/request` | A request needs to know who is asking. Answer with the `User` you have authenticated, and only for a credential a browser does not send by itself | none |
| `homepage/types` | The list of content types the home page offers is built | `registered`; the answer is the list |
| `homepage/replace` | The home page is asked for | `page`, `renderer`; answer with a `Response` |
| `search/mentions` | The list of members a mention can name is built | `username`; the answer is the list |
| `webfinger` | A WebFinger answer is built | `object`; the answer holds the links |
| `indiepub/post/start`, `indiepub/post/success`, `indiepub/post/failure` | A client posts to the Micropub endpoint | the legacy page object as `page` |

`homepage/types` and `homepage/replace` are described in [Upgrading](upgrading.md#which-content-types-the-home-page-lists-the-homepagetypes-event). A plugin names its own events as it likes, with a `/` between the parts, and triggers them with `Idno::site()->events()->triggerEvent('myplugin/did-something', $data)`.

## Events that were renamed

An event that was renamed answers to both names, for both kinds of listener, and a listener of the earlier name hears the event under its name now. The earlier names are deprecated. Today the list is `pubsubhubbub/ping`, which is `websub/ping`. Use the new name.

## Events that run later

Work that should not hold up a page goes on the queue as an event. `enqueue()` takes the queue's name, the event's name, its data and the member it runs as:

    \Idno\Core\Idno::site()->queue()->enqueue('default', 'activitypub/deliver', [
        // the data the listener needs
    ]);

The queue's worker triggers the event by name, so both kinds of listener hear it. The member is the signed-in one unless you pass another member's record id (`$member->getID()`), or `false` for nobody. Put in the data only what the listener needs to find its work again, such as a member's record id: the data is stored. Never queue a public id (`getUUID()`) as the member: it names nobody, and the event runs as no one. The ActivityPub plugin listens in `Main`:

    \Idno\Core\Idno::site()->events()->addListener('activitypub/deliver', function (\Idno\Core\Event $event) {
        $data = $event->data();
        // ...
        Delivery::deliver($user, $data['activity'], $data['inbox']);
    });

Run the worker with `php bin/console service-event-queue`.

## An event cannot redirect

An event does not end the request. `Event::forward()` is gone, and with it the way a listener sent a `Location` header and ended the request from inside an event. To send someone elsewhere, return a redirect from your controller, or from a `homepage/replace` listener with `$renderer->redirect()`.
