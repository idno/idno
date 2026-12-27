# The queue of events

Reference for Idno's coding agents and contributors. The core rules are in `AGENTS.md`; read this file before you change code in this area, and update it in the same change when behaviour changes. Cross-references name the file that holds the section.

#### The queue of events

The events a site queues to run later (syndication, federation, webhooks, ...) are messages on Symfony
Messenger's Doctrine transport. `symfony/messenger` and `symfony/doctrine-messenger` (`^8.0`) are
required. The classes `Idno\Core\AsynchronousQueue` and `Idno\Core\SynchronousQueue`, the console plugin
`ConsolePlugins/EventQueueService` and the pages `/service/queue/*` no longer exist.

- `Idno\Legacy\MessengerEventQueue` (final, an `Idno\Core\EventQueue`, built by
  `LegacyServiceFactory::queue()` whatever `event_queue` says, from closures that read the legacy
  configuration, session, event dispatcher and logger when needed: the queue is built before they exist,
  and the bus is fetched when the first event is sent) is `Idno::site()->queue()`. `isAsynchronous()` reads
  the `event_queue` setting at each call: `AsynchronousQueue`, `Idno\Core\AsynchronousQueue` (any case,
  leading backslash optional, as `componentFactory()` resolved it) is true; unset, empty, `SynchronousQueue`
  and any other value false, and any other non-empty value logs ONE warning. `enqueue($queueName,
  $eventName, array $eventData, $runAsUser = null)`: asynchronous, it dispatches a `QueuedEvent` (queue name
  `default` when empty; run as the named user, else the session's user, else nobody; `false` is nobody whoever is logged in, for an event that must not depend on a user who may be gone when it runs) and returns the
  transport's message id as a string, or false (logged: the event's name and the exception's class, never its
  data) when it cannot be sent; otherwise it triggers the event at once, catching and logging an exception
  as `SynchronousQueue` did, and returns an opaque 32-hex id whose result `isComplete()`/`getResult()` keep
  for the request (false and null for any other id: nothing reports on an asynchronous event). Bundled code
  asks `queue()->isAsynchronous()` (ActivityPub, Atmosphere's backfill); a plugin must not test a class.
  The legacy queue name (`default`, the first argument, kept in `QueuedEvent::$queue`) is NOT the transport's
  `queue_name` (`idno`, `failed`): every legacy queue name shares the one `idno` transport; nothing bundled
  enqueues to a name but `default`.
- `Idno\Queue\LegacyQueueDrain` moves the previous queue's records (entities of
  `Idno\Entities\AsynchronousQueuedEvent`, which still exists for this) that are not complete into the queue,
  oldest first, when the worker starts: per record ONE transaction in which the record is deleted (the delete
  is the claim: a worker that finds it already gone sends nothing, so two workers starting together move each
  record once; it is the one SQL statement of its own, on the table `JsonRecordStore::tableName()` gives,
  because `RecordStore::delete()` does not say whether it removed a row) and a `QueuedEvent` is sent; a failure
  of either rolls both back. A record whose data does not unserialise to an array, holds an object of a class
  that no longer exists (`__PHP_Incomplete_Class`, found by walking the value), or whose send fails, stays, is
  counted in `left` and logged once with its id and event name (never its data). 1.x queued `serialize($eventData)`
  with public ids and entity objects inside, so the move converts them to ids: `runAsContext` (the member the
  event runs as), `user_uuid` to `user_id` for `activitypub/deliver` and `uuid` to `account_id` for `account/remove`
  are named by the record whose `uuid` is EXACTLY the value (`RecordStore::findByUuid()` and a byte comparison; one
  that no record has is left, and the event handler drops an event of a member who was closed, banned or deleted, with
  its own line), and an entity object in the data is read again by `_id` through the optional
  `Idno\Queue\EntityReloader` (`Idno\Legacy\LegacyEntityReloader`, so that the event sees the owner and the
  readers as they are now). `drain(?\Closure
  $shouldStop)` asks before each record and ends there (whole records only). `removeCompleted($limit = 500)`
  deletes complete records of the class (the old garbage collector is gone, nothing else reads them), the
  command calling it once at each start (a failure of that housekeeping is one warning, never an obstacle to
  consuming). A claim that fails because the database is busy or locked (`ResilientTransport::isInterruption()`,
  the one classification the queue uses) means another worker is moving the record: not counted as left, not a
  warning, the drain goes on. It reads documents through the `RecordStore`, never entities.
- `Idno\Console\QueueWorkCommand` is `service-event-queue [--queue=default] [--interval=N] [--once]
  [--time-limit=N] [--requeue-abandoned]` (a Symfony command; the legacy console plugin of that name is gone, so it is listed
  while the schema gate is closed too, and refuses there with exit 1 after the console's closed-gate line). It
  exits 1 with `The event queue is not set to AsynchronousQueue. Set event_queue = 'AsynchronousQueue' in
  config.ini.` unless the queue is asynchronous; prints `Processing pending events from queue '<q>' (single
  run)...` (or the starting lines); says how many abandoned messages the `idno` queue has when more than 0
  (and how to requeue), or with `--requeue-abandoned` requeues those older than an hour and prints how many;
  drains the legacy records (one line only when something moved or was left); then runs a Messenger `Worker`
  on the container's `idno` transport (so `ResilientTransport` applies) and the default bus, printing one
  line for each event taken (`[date] Dispatching event <message id>: <event>`) and one when it is done
  (`Event <id> completed.`) or failed (`Error dispatching event <id>: <message> (kept in the failure
  transport ...)`). `--once` stops the worker when it is idle (everything waiting now, exit 0); otherwise it
  runs until SIGTERM, SIGINT or SIGQUIT, sleeping `--interval` seconds when idle, and stops itself with exit 0
  at `QueueWorkCommand::memoryLimitBytes()` (80% of `memory_limit` when set, at most 256 MiB) for a
  supervisor to restart (the usage it compares is `memory_get_usage(true)`, or the constructor's `$memoryUsage` closure: a test never lets it read its own process, which in a whole suite uses over 256 MiB and made the time-limit test stop at once). SIGTERM, SIGINT and SIGQUIT set a stop flag at any time (also before the worker
  exists): the drain ends between records, the command does not start consuming, exit 0. `--once` stops on
  a GENUINE empty read (`StopWhenQueueIsEmpty`: `ResilientTransport::lastGetWasInterrupted()` says a read
  returned nothing only because it was ridden out), waiting 0.5 s between reads, and after 30 s of
  interrupted reads in a row exits 1 with a line on stderr. A failing event never makes the exit code non-zero. `--queue` is
  accepted and one worker serves every queue name (one transport cannot be filtered by the name in the
  message); a worker given another name says so. It is the ONLY worker: `Idno\Kernel\MessengerTrimPass`
  removes `messenger:consume`, which lacks the checks below. After the queue check and before anything is
  drained or consumed it refuses (exit 1, one message on stderr) unless the BOOT configuration has an
  explicit absolute `url` (`Idno\Queue\WorkerSiteUrl::problem()`, a pure check: `http` or `https` and a
  host; the message names `url = "https://example.com/"` in `configuration/config.ini` and
  `IDNO_URL=https://example.com/`); the worker never guesses the address, because `url` is never stored
  in the database and an installer-made site has none in `config.ini`, so without a request the address
  would be built from `IDNO_DOMAIN` with an http scheme. A site without the asynchronous queue never
  needs `url` (the command refuses it for the queue first). The daemon stops itself, between messages,
  after `--time-limit` seconds (default 3600; 0 none; `--once` ignores it) so that a supervisor's restart
  re-reads settings and plugins, when a plugin is switched on or off on the plugins page (`Idno\Queue\WorkerRestart`, the same signal: a worker has the plugins of when it started, and an event queued for a plugin enabled since would find no listener and be acknowledged; the web server and the worker must share the kernel's cache directory for it to arrive), and on `messenger:stop-workers` (FrameworkBundle's
  `StopWorkerOnRestartSignalListener`, a subscriber on the event dispatcher the command's worker runs on, so
  `--once` runs stop too; pinned by a subprocess test); it needs a supervisor (systemd `Restart=always`, or cron with `--once`).
- REPLY CONTEXT (`Idno\Core\ReplyContext`, a legacy component made in `LegacyBootstrap` beside `LinkPreview`): a reply shows the post it answers
  above it (`entity/reply-context`, included by `entity/shell` under the "Replied to" line; `Entity::replyContext()` gives the list). A post of
  this site is read when the reply is drawn, through `Entity::getByURL()`, so a reader who may not read it gets no card and nothing is stored. A
  page of another site is NEVER fetched while a post is saved or a page is drawn: `published` queues `replycontext/fetch` (`entity_id`, `url`;
  at most three targets, none this site's, none already stored) and the handler, in the worker, fetches the page through `UnfurledUrl` (the
  remote client; a stored `UnfurledUrl` of the address is reused, so one page is fetched once), reads its main `h-entry` or `h-event` (author
  card, text, date) or, with none, its title and description, and stores the result on the reply as `reply_context[<address>]`, with `Entity::saveLocalChange()` (no `Update` is sent; the link preview is saved the same way).
  `UnfurledUrl::unfurl()` keeps a page's Microformats whether or not it has social card tags. Everything stored is another site's word: plain
  text cut to 280 characters, addresses only if http or https, the picture drawn through the image proxy (`ReplyContextTest`).
- THE SITE NEVER SENDS ITSELF A WEBMENTION. What a post says to another post of this site (a reply, a like, a share, an RSVP, a plain mention) is
  recorded on that post at once, in the request that saves it, by `Webmention::recordLocalResponses(string $pageURL, string $text)`, which
  `queueMentions()` calls first: for each link of the text that is this site's (`Webmention::isOwnAddress()`, `TargetHosts`) the target is found with
  `Entity::getByURL()` and given the post as the Microformats entry its own page would show (`Entity::addWebmentions()`, so the annotation, its key,
  the `annotation/add/<type>` events and the notice to the target's owner are those of a received webmention). What the post is comes from
  `Entity::responseProperties()` (the default: `in-reply-to` from `inreplyto`; RSVP adds `rsvp`, Like says `like-of`, `repost-of` or `bookmark-of`):
  a plugin's content type overrides it to say its own. A response is listed only where everyone who may read the target may read it (it is PUBLIC,
  or has the target's access); a post that is gone (`deleteData()` runs after the record is deleted) or not published any more withdraws what it
  said. It runs on a private site and on one no server can reach, and not during an import. RSVP calls it directly for an answer that is not
  PUBLIC (no other site is told). `pingMentions()` skips this site's addresses and `sendWebmentionPayload()` refuses them. The webmention a post
  sends on to the post it answers when it receives a response goes through the queue (`webmention/send`), never in the request
  (`EventPostTest`).
- Webmentions are sent through the queue, for every bundled content type, by ONE helper:
  `Idno\Core\Webmention::queueMentions(string $pageURL, string $text)` enqueues the event `webmention/sendall` (data
  `source` and `text`, queue `default`, run as the user who saved) and `Webmention::pingMentions()` sends them when the
  event runs (the listener is in `Webmention`'s `registerEventHooks()`). Status, Text (articles), Photo, Media, Like
  (bookmarks), Event, RSVP and Checkin call it from their save (and from `deleteData()`, which tells the pages a post
  linked to that it is gone); no bundled code calls `pingMentions()` directly, and a plugin that announces a post
  should call the helper, not `pingMentions()` (which still works, and sends at once, in the request). So with the
  asynchronous queue a save makes no outbound request however many links its text holds, and without it the queue
  runs the event at once in the request, as a direct call did. The caller builds `text` in the request (the
  template's `parseURLs()` of the post's title and description: the worker has no request or template state) and the
  helper checks the request-only facts HERE, because the worker cannot: nothing is queued on a site that is not public,
  while an import runs (`Idno::importInProgress()`), when the request carries `nomention` or the constant
  `IDNO_NOMENTION` is defined; `pingMentions()` asks about the site and the import again when the event runs. When each
  type calls it is unchanged: every save of a PUBLIC post that is published (not a draft; Media and RSVP have no draft)
  for all types but Checkin, which sends only for a new post; a delete (Status and Reply, Like, Text, Checkin, Event
  and RSVP; Photo and Media send nothing on delete) of a post that `Entity::announcesMentions()` says is announced: PUBLIC
  and published (an empty status counts as published). A draft's delete sends nothing: its address was never public.
  Nothing records that a post was once published, so one turned back into a draft sends nothing either when deleted
  (its address already answers as missing to everyone but its owner). `pingMentions()` sends to each link on its own: a link that throws is logged
  (`Webmention to <address> failed: <exception class>`) and the next is tried, so one bad link never fails the event
  (a failed event is not run again by itself, so links already sent are not sent twice; `Webservice::safeSend()`
  already turns an unreachable or slow host into a failed result, never an exception). Pinned by
  `Tests/Queue/ContentTypeWebmentionsQueuedTest` (every type on an asynchronous site: nothing sent by the save, one
  event queued with the post's address, the worker sends once as the member; edits, private posts and drafts, `nomention`,
  a delete, a draft's delete for each type that announces one, a slow link, an unreachable link and the failure transport), `ContentTypeWebmentionsSynchronousTest` (the
  same types sent during the request) and `Tests/Kernel/WebmentionQueueTest` (the helper's data and checks, a link
  that throws).
- Events run in the worker's process (the console), so their listeners must be registered there: the
  link-preview listener is registered by the console boot too (it was web-only). A listener must not read the
  request. `Page::isSSL()` in a console process (no `REQUEST_METHOD`) is true exactly when the explicit boot
  `url` is https (the worker refuses to start without one, above), so an activity's `keyId` built in the
  worker is https for an https `url` and http for an http one, whatever a web server would present, also with
  `IDNO_DOMAIN` set (pinned in a subprocess by `Tests/Queue/QueueWorkerSiteUrlTest`): a site served over TLS
  must have an https `url` configured, or what its worker signs and sends names http.

- `Idno\Queue\QueuedEvent`: the message, a value object: `queue` (the queue it was sent to), `event`
  (the event's name), `data` (an array) and `runAs` (the record id of the user it runs as, null for nobody). Payload keys that name a record are ids: `activitypub/deliver` carries `user_id`, `account/remove` carries `account_id`, `account/forget` carries `account_id` (the account that is gone) and `after` (where the last page ended, a `created` and an `id`, absent on the first), and Portability's `user` holds the member's id. The listeners read those keys and no others: work queued by Idno 1.x (`user_uuid`, `uuid`, a public id as the member it runs as) is renamed once, when `LegacyQueueDrain` moves it into the queue. `EventQueue::convertEntitiesToIDs()` and `convertIDsToEntities()` (instance methods; a stand-in is `{_class, id}`; one without an `id` is restored as null) have no caller: the queue keeps entity objects in its data.
  Messenger's default PHP serializer is kept ON PURPOSE: `data` may hold entity objects, as the data of
  an event always could (`serialize()`); `Tests/Queue/TransportTest::testAMessageKeepsItsDataIncludingAnEntity`
  pins it with a real entity. Do not switch it to JSON.
- `Idno\Queue\QueuedEventHandler` (`#[AsMessageHandler]`): runs the event as `runAs` (a user that no
  longer exists, or whom the session will not log on, is a `\RuntimeException` and nothing is triggered;
  `LegacyUserContext` reads the user uncached, never from the entity cache, so a user deleted after an earlier
  event cached them does not pass), returns what the listeners returned,
  and LETS EVERY THROWABLE OUT (`\Error` too) so that Messenger moves the message to the failure
  transport; nobody is left logged on either way. It depends on three interfaces of `Idno\Queue\`, not on
  the legacy application: `EventTrigger` (trigger a named event with its data), `UserContext`
  (`runAs($id, $work)`, `ensureNobodyLoggedOn()`) and `SiteLanguageContext` (`run($work)`); `Idno\Legacy\LegacyEventTrigger`,
  `Idno\Legacy\LegacyUserContext` and `Idno\Legacy\LegacySiteLanguageContext` implement them over the legacy event dispatcher, session and language service
  (aliased in `config/services.php`; they need the legacy application, so they are built only when a
  message is dispatched or consumed). The unit test uses doubles (`Tests/Unit/Queue/`). The event is replayed
  by its name (an earlier name of a renamed event is triggered as the event it is now) on the legacy dispatcher, which is the
  kernel's own ("One event path" (docs/agents/kernel-and-services.md)), so it reaches the listeners `addListener()` added and the
  container's listeners alike, an enabled plugin's `#[AsEventListener]` included (`Tests/Queue/QueuedPluginEventTest`).
  The event is handled IN THE SITE'S LANGUAGE (inside `runAs()`, `SiteLanguageContext::run()`: `Language::inLocale()` with the `language` setting, else `en_US`), so what the site sends to other servers
  (a check-in's text, a webmention's summary) is not in the language of whoever started the worker (`Tests/Queue/QueuedEventLanguageTest`). A worker lives long: `LegacySiteLanguageContext` reads the stored
  The worker also asks whether the site is private at the start of each event (`Idno\Queue\SitePrivacyContext`, `LegacySitePrivacyContext`, one read of the stored settings, skipped when `walled_garden` is fixed by the boot configuration), so a site made private after the worker started stops federating at once (`Tests/Queue/WorkerSiteIsPrivateTest`). `EventQueue::enqueueLater($event, $data, $seconds)` queues an event to run after a pause (the asynchronous queue only: it returns false otherwise); Atmosphere uses it to retry a removal.
  setting again for each event (and brings the setting in memory up to date, which is what `Email::inSiteLanguage()` reads), so a language an administrator saves applies to the next event without a restart;
  a language that `config.ini` or `IDNO_LANGUAGE` sets is the one in memory, which wins over what is stored.
  Only the asynchronous queue does this: the synchronous queue triggers the event at once inside the request that caused it, so with no site language what it sends to other servers is in that request's language (the posting member's browser).
- `Idno\Queue\WorkerHygiene` (a bus middleware, named in `config/packages/messenger.php`, and a
  subscriber of the worker's `WorkerRunningEvent`): for RECEIVED messages only (a `ReceivedStamp`; a
  message dispatched by a web request is untouched) it checks the site's DBAL connection before the
  message is handled and again after it (the handler may outlive the server's idle timeout, and the
  transport acknowledges on that connection) and closes a lost one so the next query opens a new one;
  after it, also when it failed, it makes sure nobody is logged on (each cleanup step on its own: a
  failure of one is logged and never masks the handler's own exception), and it empties the entity cache
  (`Idno\Queue\EntityCache`, a third small interface with the adapter `Idno\Legacy\LegacyEntityCache` over
  `Entity::clearEntityCache()`: `Entity::$entity_cache` is static and unbounded, and the old worker ran each
  event in a fresh request), so one event never sees what an earlier one loaded and memory does not grow with
  the number of events. The same connection check runs after each message and whenever the worker is idle.
- `Idno\Queue\ResilientTransport` decorates the `idno` transport (`config/services.php`; it takes the
  transport's tags, so the worker and anything else that receives from or sends to it
  get it). `get()` returns no message, after logging ONE warning line, when the transport fails because
  the database is locked or busy (DBAL's `RetryableException`: lock wait timeout, deadlock; on SQLite
  this is what a read gets when another process committed between the transport's SELECT and UPDATE,
  any commit, not only on `idno_messages`) or the connection was lost (`ConnectionLost`: it also closes
  the connection so that the next query opens a new one), so the worker sleeps and reads again.
  Any other failure propagates; `ack()` and `reject()` failures propagate too (a message that could not
  be acknowledged must be visible); sending is passed through.
- A worker killed while it handles an event leaves that event ABANDONED, and it is never run again
  unless an operator requeues it. The Doctrine transport gives any message taken longer ago than
  `redeliver_timeout` (default an hour) to the next worker; both transports set it to
  `AbandonedMessages::REDELIVER_TIMEOUT_SECONDS` (ten years), because an event may already have posted
  to another server and running it twice would deliver it twice. `Idno\Queue\AbandonedMessages` (on the
  site's connection, table `idno_messages`, every value bound) lists them for an operator:
  `count($queue = AbandonedMessages::QUEUE, $olderThanSeconds = 3600)`, `ids(...)` (at most 100) and
  `requeue(...)` (sets `delivered_at` to NULL for exactly those rows, in one statement, so the next worker
  runs them). `$queue` is the TRANSPORT's queue name (`idno`, the default, or `failed`), not the legacy queue
  name of an event. An age below `AbandonedMessages::MINIMUM_AGE_SECONDS` (60) is an
  `\InvalidArgumentException` from every method: a live worker holds its message that long (and an event may
  take minutes), so 0 would requeue a message being handled.
- `config/packages/messenger.php`: transports `idno` and `failed`, both `doctrine://default` (the site's
  own DBAL connection: one database, no second connection), table `idno_messages`, queue names `idno`
  and `failed`, `auto_setup` OFF; BOTH have `max_retries` 0 (a message is never retried by itself: what a
  queued event sends to other servers must not be sent twice; FrameworkBundle gives `failed` three retries
  unless told, so `messenger:failed:retry` of an event that fails again would run it up to four times);
  `failure_transport: failed`; `QueuedEvent` is routed to `idno`. A failed message stays in `failed` until
  someone looks at it (`messenger:failed:show|retry|remove`); an event runs again only when an operator
  retries it, once per retry, and retrying one that had partly succeeded sends again to whoever already
  received it. Messenger removes a message that fails without a retry and `failed` has no failure transport
  of its own, so `Idno\Queue\KeepFailedMessage` (a subscriber on the failure event, receiver `failed`) puts a
  retried event that fails again back in `failed` with the error of the retry, paused for a minute
  (`available_at`: Messenger lists and finds only available messages, so `messenger:failed:retry` does not find
  it again at once and loop); it reappears in `messenger:failed:show` a minute later. The new copy and the
  delete of the received copy's row are ONE transaction on the site's connection, so a crash between them leaves
  neither two copies nor none (the worker's later `reject()` deletes nothing, which the transport tolerates: it
  is `delete ... where id = ?` and returns whether a row went); if the copy cannot be written the exception
  propagates and the original stays. The copy has a NEW id. Pinned by `MessengerConfigurationTest`,
  `KeepFailedMessageTest` and `FailedRetryGuardTest`. The error stored with a failed message (`messenger:failed:show -vv`) can
  include the arguments of the failing call unless PHP's `zend.exception_ignore_args` is on (the production
  php.ini default): that output is sensitive.
- The table: `Idno\Storage\Migrations\Version20261121000000` creates `idno_messages` as literal SQL, the
  columns, types and index of the installed transport's own schema
  (`Connection::configureSchema()`): `id` auto-increment (`BIGINT`; `INTEGER PRIMARY KEY AUTOINCREMENT` on
  SQLite), `body` and `headers` text, `queue_name` `VARCHAR(190)`, `created_at`, `available_at` and
  `delivered_at` `DATETIME` (whole seconds, UTC, written and compared by the transport), and the index
  `(queue_name, available_at, delivered_at, id)`. On MySQL and MariaDB it is InnoDB and utf8mb4
  (`utf8mb4_bin` for the two text columns, the schema's `utf8mb4_unicode_520_ci` for `queue_name`); on
  SQLite `queue_name` is `COLLATE NOCASE`. Pinned against the transport's own declaration by
  `SchemaMigratorTest` and `SchemaMigratorMySqlTest`. It is the newest migration, so the upgrade holds it
  back until the declared indexes exist (see "The indexed-fields marker" (docs/agents/upgrade.md)); a database upgraded earlier
  needs one more upgrade step (the upgrade page or `idno:upgrade`) to get the table. `messages` is in
  `JsonRecordStore::SYSTEM_TABLES`: the table is never a collection.
- At run time the transport never issues DDL (auto_setup off: a missing table is an error, pinned by
  `testWithoutTheTableTheTransportFailsInsteadOfCreatingIt`). It sends with one transaction around an
  insert; it reads in a transaction with `SELECT ... FOR UPDATE SKIP LOCKED` on MySQL and MariaDB (the
  clause is left off on SQLite, which has none), then marks the row delivered; it acknowledges by deleting
  the row. `LISTEN/NOTIFY` (`pg_notify`) is PostgreSQL only and never used here. A message handled but not
  acknowledged (the worker was killed) is not delivered again: it is abandoned (above). `WorkerHygiene` checks
  the connection after the handler so that the acknowledgement is made on a live one.
- At most once, with several workers: pinned by `TransportTest::testTwoConsumersNeverHandleOneMessageTwice`
  (two consumer subprocesses, `Tests/Queue/consumer.php`, on a SQLite file and on MySQL/MariaDB: each of
  100 ids is handled exactly once, both consumers handled some and both exit 0). On SQLite the read runs
  in a deferred transaction, so a read that finds another process's commit in between fails at once
  ("database is locked", never waited for); the message is untouched (rolled back before it is marked
  delivered), and `ResilientTransport` makes the worker read again, so no worker dies of it.
- Console: FrameworkBundle registers `messenger:stop-workers`, `messenger:failed:show|retry|remove`,
  `messenger:stats` and `debug:messenger`; they are wanted and stay. `messenger:setup-transports` would
  create the tables outside the migrations and `messenger:consume` is a second, unchecked way to run a
  worker: `Idno\Kernel\MessengerTrimPass` (added in `Kernel::build()`, as `DoctrineTrimPass` is) removes both.
  `messenger:failed:retry` runs events, whose listeners are legacy code: `Idno\Console\Application` refuses it
  (exit 1, before a message is taken) while the schema gate is closed
  (`Application::NEED_THE_LEGACY_APPLICATION`), and also (same hook, `Application::failedRetryRefusal()`)
  without an explicit absolute boot `url` (`WorkerSiteUrl::problem()`, with the worker's message: a shell
  without it would sign what it sends with a guessed http url, and a remote server's refusal still counts as
  handled, deleting the message) and without message ids (it loops over the failure transport until nothing
  is available, and takes back an event it put back after the pause); the retry command's own hint to run
  `messenger:consume failed` does not apply (that command does not exist here). `messenger:stop-workers` works (the
  framework's cache pool `cache.messenger.restart_workers_signal` is on the kernel's cache directory:
  workers and the command must share `IDNO_CACHE_DIR`). Pinned by `Tests/Kernel/MessengerConfigurationTest`
  (test and prod containers).
- Tests: `Tests/Unit/Queue/QueuedEventHandlerTest` (doubles), `Tests/Queue/TransportTest` and
  `WorkerHygieneTest` (a SQLite file, and a private MySQL or MariaDB database on the rig's server; the
  tables come from the migrations only; `MessengerRig` builds the transport and bus as the config does),
  `Tests/Kernel/MessengerConfigurationTest` and `QueueAdaptersTest` (the container and the legacy
  adapters; the test container exposes the private transports and bus through `idno.test.*` aliases in
  `config/services_test.php`), `Tests/Kernel/QueueShimTest` (the adapter),
  `Tests/Queue/LegacyQueueDrainTest` (a SQLite file and a private MySQL or MariaDB database, two drains in
  subprocesses: `Tests/Queue/drain.php`), `AbandonedMessagesTest`, `QueueWorkCommandTest` and the
  black-box `QueuedDelivery*Test` classes.
