# Import and export

Reference for Idno's coding agents and contributors. The core rules are in `AGENTS.md`; read this file before you change code in this area, and update it in the same change when behaviour changes. Cross-references name the file that holds the section.

#### Import and export

The admin pages `/admin/export/`, `/admin/import/` and the account export pages use bounded services in
`Idno/Portability/` (a scanned directory; public container services that need the legacy application, so they
are built only when a page, a job or the worker asks). The services depend on five small interfaces,
implemented over the legacy application by adapters in `Idno\Legacy`: `SiteFacts` (`LegacySiteFacts`: the
site's address, host, temporary directory, download limit, content types, who is an administrator),
`FeedShell` (`LegacyFeedShell`: the RSS template's document with no items), `ExportState`
(`LegacyExportState`), `ResultNotifier` (`LegacyResultNotifier`: the mails) and `PostWriter`
(`LegacyPostWriter`: articles and notes saved through `Entity::save()`, so slugs, tags, file links and events
work). `Idno\Core\Migration`'s static methods are deprecated delegates for one release.

- `ArchiveExporter::export($requestedById)` (only for an administrator: a `\RuntimeException` otherwise) writes the
  A record whose class implements `Idno\Portability\ExportRestricted` is asked `isHiddenFromExportBy($administratorId)` and left out of `entities.json` and `exported_data.sql` (`CollectionDump::inserts()` takes a row filter) when the answer is yes: the Moderation records about the administrator who exports (a case about them or their content, its reports and log lines). `exportToFolder()` (the operator's archive) is made for nobody and holds every record.
  archive's files to a private working directory (`<temporary>/idno-export-<32 hex>`, mode 0700, files 0600,
  removed on success and on failure), reads entities a few at a time (keyset paging on the store's own order, `created` then `_id` descending: never an
  offset, so an entity added or removed between two pages neither repeats nor skips one) through
  `EntityRepository::hydrate()`, copies
  attached files as streams (`FileStore`; an attachment the store does not have is fetched from its address
  through the site client only when the address is the site's own origin, else through the REMOTE client
  (`idno.http_client.remote`, a service closure: private and reserved addresses refused, redirects checked), at
  the size limit; one that fails is skipped with a log line), writes `exported_data.sql` through `CollectionDump`, builds
  the zip with `ZipArchive` (`ext-zip`, a Composer `suggest`) from the files, and stores it through
  `FileStore` with the metadata `restricted = admin`, `purpose = export`. Layout: `idno.json` (an archive made earlier calls it `known.json`; `zip()` and `Migration::archiveExportFolder()` accept both), `config.json`
  (`{"config": the STORED settings with `SettingsRedactor::redact($settings, null)`, and without any key
  `BootConfig::all()` holds (`Config::save()` copies those into the stored settings) or names in
  `ArchiveExporter::SERVER_SETTINGS`}`: never the boot
  configuration), `entities.json` (a list ending with `{}`), `json/<id>.json` (the entity's JSON plus its
  `access` and `publish_status`), `html/<id>.html` (the entity's drawn content inside an `<article class="h-entry">` (`h-event` for an event) with the
  author as an `h-card`, the address and the date: the page's shell, with its edit controls and tokens, is not drawn),
  `exported_data.sql` (the records as stored, password
  hashes and ActivityPub private keys included, because it is what restores the site), `files/readable/<id>.<ext>`
  and `files/uploads/<host>/<a>/<b>/<c>/<d>/<id>.file` (+ `.data`), to which an entity's attachment address
  (`../files/uploads/...`) points. These hold EVERY file of the file store, not only attachments: after the entity pass `writeStoredFiles()` walks `FileStore::ids()` (a generator over
  Flysystem's deep listing, so on S3 it is paged listing requests and nothing is held) and copies each id not already copied, as a stream (a member's profile picture, a photo's
  `thumbs_*`, an upload no post holds such as the Micropub media endpoint's, a plugin's files). A file whose metadata is an earlier archive (`MADE_AT`, `restricted = admin`) or a
  staged import or export (`purpose` `import` or `export`) is left out, so archives do not nest. A store that cannot be listed is counted once as an unread file
  (`ExportReport::fileUnread('file-store-listing')`), so the mail says the archive is not complete. `exportToFolder($parent)` and `zip($folder, $path)` are its halves.
  An entity whose `jsonSerialize()` is `[]` (an `Invitation`, whose code is a credential; IndiePub's `IssuedToken` and
  `RedeemedCode`) has no JSON file, no entry in `entities.json` and no page: it is in `exported_data.sql` only, as the
  member records (with their `indieauth_tokens`) are.
- One entity that cannot be written (any `\Throwable`, an `\Error` too, from serialising or drawing it) never ends
  the export: it is counted (`ExportReport::$unrendered`), logged once with the exception's class and the
  entity's record id (never its content), and stays in `exported_data.sql`; the result mail says "N entries could not
  be rendered and are included as data only".
- A file the file store FAILED to read (not "does not have": the store threw, `FileStoreException`, in `ArchiveExporter::copyAttachment()`) is not in the
  archive and the export goes on: it is counted once per file id (`ExportReport::fileUnread()`, `$filesUnread`), logged by exception class, and the result
  mail says "N files could not be read from the file store and are not in the archive. Check the file store, then export again." (an export is a backup:
  it must not look complete when it is not). The job does not fail for it: the archive is made, and a retry would meet the same store.
- The archive is for administrators only, in ONE place: `Idno\Legacy\LegacyStoredFiles` (see Security (docs/agents/security.md)). The export page says so
  next to the button, and says it must be kept as a database backup.
- A post's id in an export or a feed (the RSS `guid`, the JSON Feed `id`, a JSON `uuid`, the Markdown front matter `guid`) is `Entity::publicId()`: the stored value, byte for byte.
- `FeedExporter::rss($hidePrivate, $userId, $wxr)` yields the document in chunks (the shell, then each item,
  then the rest; nothing on disk); `stream()` copies it to a `php://temp` stream (memory up to 1 MiB, then a
  file PHP removes itself) for the pages, which send `Content-Length`. `$hidePrivate` builds the criteria
  explicitly (`access` PUBLIC, `publish_status` published or empty), so an administrator's export hides private
  posts and drafts too; with private posts included the viewer's own rules apply (an administrator reads every
  member's). `Entity::rssSerialise()` writes `wp:status` `publish`, `private` or `draft` as the entity is.
- `WordPressImporter::import($path, $ownerId)` and `BloggerImporter::import(...)` (Atom and RSS) return
  `['posts', 'comments', 'media', 'skipped']`; a file that cannot be read, is no XML or holds no post is zero
  posts, logged, never an exception. `SafeXml::load($path, $maxBytes)` (32 MiB for the importers) refuses a
  file that is too large, not well-formed, or has a document type declaration (looked for in the prolog only,
  so `<!DOCTYPE` in a post's CDATA is fine), with `LIBXML_NONET` and no entity substitution, and puts
  libxml's error handling back. WordPress: only `post` items; `publish` is public and published, `private` (or a
  password) private to the importing user, `draft`, `pending`, `future` and `auto-draft` drafts, anything else
  skipped; only approved comments of type comment; a comment author's address only when http or https;
  categories and tags as hashtags; an untitled post under 600 characters is a note. Blogger: `settings` and
  `template` entries skipped, drafts (`app:draft` yes, `blogger:status` DRAFT) imported as drafts, `SOFT_TRASHED`
  skipped, pages stay articles, comments become replies to the post their `thr:in-reply-to` names wherever it
  is in the file. An RSS item with `wp:status` private or draft is imported private or as a draft.
- An import goes on past an item that fails: each item (a post, its comments, a Blogger entry) is imported inside its
  own `\Throwable` catch, counted as skipped and logged with the exception's class and the item's title (control
  characters replaced, 80 characters), never the exception's message. A staged upload is marked `import_started`
  (time) in its metadata when its job begins; a job that finds the mark REFUSES to run it (the failure mail says it
  was started before and may have imported posts: a message put back by `--requeue-abandoned`, or a duplicated
  job for the SAME staged upload, never runs it twice. Uploading or submitting the same file twice is not caught:
  each submit stages a NEW upload, so its posts are imported twice). After `ImportResult::MAX_CONSECUTIVE_FAILURES` (25) items in a
  row fail (a success between resets the count) the import STOPS and is a failure: the importer's counts carry
  `stopped`, and the failure mail says it was stopped after repeated errors, how many posts were imported before
  that, and to check the site's log. The result mails carry the counts (`ResultNotifier::importFinished($user, $ok,
  $imported, $skipped, $startedBefore)`). A picture's temporary file goes in the job's own working directory
  (`ImportedMedia::inDirectory()`, only for an `idno-import-<32 hex>` directory).
- The full archive needs `ext-zip`: `ArchiveExporter::zipAvailable()` (with an injectable closure) decides, the export
  page shows a notice in place of the button when it is false (both templates), and the generate page refuses.
- Pictures: `ImportedMedia::forDomain($domain)->fetch($url)` / `import($url)`: only http or https on the
  scheme's own port, no user name, the domain or a subdomain, extension jpg jpeg png gif webp, through the REMOTE
  client (a closure fetched at each fetch), cut at `webservice_max_download` (a body of limit + 1 bytes is
  refused), and kept only when `getimagesize()` says the bytes are one of those types; else null and one log
  line (never the exception's message or the address's query). `ImportedImages::bring($html, $media, $siteUrl)`
  replaces each fetched address in the HTML (as written, and with `&amp;`), and the stored files are attached
  to the post (`attachFile()`), so the file route applies the post's access. The domains: `wordpress.com`
  and `blogspot.com` (Blogger's pictures on `blogger.googleusercontent.com` stay hot-linked).
- Nothing an import brings in is announced. `Idno\Portability\ImportMode` (a public service) holds a depth
  counter; the importers wrap their work in `during()` (reset in a `finally`: a worker lives on). The places
  that would announce ask `Idno::importInProgress()`: the ActivityPub and Atmosphere `saved`/`updated`
  hooks, `Entity::syndicate()`, the WebSub `published` hook and `Webmention::pingMentions()` (the
  `IDNO_NOMENTION` constant still works for scripts). Pinned by `ImportTest` (a follower's sink on the rig)
  and `QueuedPortabilityTest` (the worker).
- `PortabilityJobs`: `beginExport()` (one export at a time; `ExportState::begin()` refuses while one runs unless
  its flag is six hours old), `exportState()` and `removeExpiredArchive()` (an archive is removed when a new one
  is made and when it is a week old, counted from when it was MADE: the time is stored with its id,
  `export_file_created`, and is the "Generated" date the page shows, never `export_last_requested`, which a later
  request moves; checked whenever the export page is loaded or an export asked for: there is no scheduler),
  `markRecordedArchive()` (an archive recorded by an earlier release has no `restricted` mark: it is written on
  every page load and export request) and `sweep()` (at most hourly, on a page load and a job start: the
  working directories of this install in the temporary directory, exactly `idno-export-`, `idno-import-` or
  `idno-archive-` plus 32 hex digits, a real directory owned by the current user (the temporary directory is
  shared: nothing else is touched), older than 24 hours; and, from the list the jobs keep in the settings
  (`portability_tracked`: id, kind `upload` or `archive`, time; at most `TRACKED_LIMIT` (50), the oldest beyond it
  deleted when a new one is added), an upload older than 24 hours and an archive that is not the recorded one a
  week old, files already gone dropped from the list. THE FILE STORE IS NEVER LISTED: a page request must not
  read a whole upload tree (minutes on a large store or S3). A stored upload or archive is recorded when it is
  stored (`stageUpload()`, `runExport()`) and forgotten when it is removed; a job killed between storing an
  archive and returning its id leaves a file nothing knows about),
  `stageUpload()` (the upload waits in the file store, `restricted`,
  `purpose = import`, removed when the import ends), `runExport($userId)` and `runImport($userId, $fileId, $type)`.
  A job never throws: any `\Throwable` is logged, the flag cleared, the failure mail sent, and the event is
  not parked in the failure transport. `runImport` reads and removes only a file whose `purpose` is `import`
  (the event names a file by id), and only for an administrator. `LegacyExportState` re-reads the stored
  settings before every change and sets only its own keys (`export_last_requested`, `export_in_progress`,
  `export_file_id`, `export_filename`, `export_file_created`, `portability_last_sweep`, `portability_tracked`): a worker's
  configuration object is as old as the worker. JOB AGAINST JOB: the settings are ONE document and each change is a reload, then a save of the whole
  document, so two writers at once (an export and an import, a job and a page's sweep, two jobs of two workers)
  can lose one of the two changes: the one that saved first is overwritten by the one that read before it. What
  can be lost is a tracked file (nothing then sweeps it: it stays until someone deletes it), an `export_in_progress`
  flag or the recorded archive (the page then shows no archive; the file stays restricted). Nothing is corrupted,
  and a lost change is never a secret leaking. A SETTINGS SAVE elsewhere during an export (an administrator
  saving the site's configuration page, whose form was loaded before the export began) writes the whole
  settings document and can restore the old export state: the page then shows no archive or no running export,
  and `export_in_progress` clears by itself after six hours; the archive file stays restricted and the sweep
  removes it after a week.
- The export pages are `Idno\Http\Controller\PortabilityController` and one service, `Portability\PortabilityPages` (a member's export page `idno_account_export` and its feeds `idno_account_export_rss`, `idno_account_export_wxr`: POST, `accountPage: true`, `#[IsGranted('ROLE_USER')]`; the administrator's `idno_admin_export`, `idno_admin_export_generate` (a GET: the redirect to the export page), `idno_admin_export_start` (the POST on the same address), `idno_admin_export_rss` and `idno_admin_export_wxr`: `settingsPage: true`, `#[IsGranted('ROLE_ADMIN')]`; the gate is each action's, because one class holds both kinds). The classes `Idno\Pages\Account\Export*` and `Idno\Pages\Admin\Export*` are deleted, and core registers each pattern where it did, with `Idno\Legacy\ControllerRoute`. What the service asks the site's queue is the interface `Portability\JobQueue` (`Idno\Legacy\LegacyJobQueue`: `isAsynchronous()` and `enqueue()` on the `default` queue, a kernel test of each: `LegacyJobQueueTest`); the services of `Idno\Portability` (`PortabilityJobs`, `ArchiveExporter`, `FeedExporter`) are service closures, and the requester is the firewall's (`Security::getUser()`). A FEED (`feed($page, $ofTheRequester, $wxr)`) makes the document first, into the `php://temp` copy `FeedExporter::stream()` gives (with `set_time_limit(0)`, as the legacy page did), so a failure is a message and a redirect back to the page; the answer is a `StreamedResponse` that ends the output buffers (`FileStream::endOutputBuffers()`), passes the copy through and closes it, with `Content-Length` the copy's size, `Content-Disposition: attachment; filename=user_export.rss|user_export.xml|export.rss|export.xml`, `Content-Type` `text/rss;charset=UTF-8` or `application/xml`, and `X-Content-Type-Options: nosniff` (the one header that differs from the legacy answer). `allposts` is read as text and is "on" as PHP read it (not `''` or `'0'`). STARTING THE ARCHIVE (`startExport()`) keeps the legacy order: no zip extension (an error message), another export running (`beginExport()` is false: an error message), then with the asynchronous queue `enqueue()` of `portability/export` run as the administrator (a refusal cancels the export and says so), and without it the job is registered with `PageContext::afterResponse()`, so the redirect is the answer and the job runs when the kernel terminates; the answer is the redirect to the export page in every case. Pinned by `Tests/Characterisation/PortabilityAnswersTest` (recordings from the legacy pages: `fixtures/answers/portability/`: the four downloads, the start with each queue (the asynchronous one on a second server of the same site), a second start while one runs and the GET of the start address; the archive's id and the times the page prints are replaced by labels), `Tests/Portability/FeedExportStreamTest` (a 20 MB feed under a 32M memory limit with output buffering on) and the matrix. A start that fails for want of the zip extension is not recorded: the rig has it.
- The pages: the import page is `PortabilityController::adminImport()` (`idno_admin_import`, a GET: `PortabilityJobs::sweep()`, then the page) and
  `adminImportUpload()` (`idno_admin_import_upload`, the POST), both `settingsPage: true` and `ROLE_ADMIN`, one call each of `PortabilityPages::import()`
  and `upload()`; the class `Pages\Admin\Import` is deleted and core registers `/admin/import/?` with `ControllerRoute`. `upload()` reads its file through
  the page context (`PageContext::file('import')`: an `Upload` with a state, never `$_FILES`) and refuses, with a session message, a redirect to the page
  and nothing stored or queued, in this order: a request with no source of `PortabilityJobs::IMPORT_TYPES`; no file (`Missing`, which includes a file field
  sent as a list); a file PHP refused for its size (`TooLarge`); a file that is not `Received`, is empty or cannot be read; one over
  `WordPressImporter::MAX_BYTES` (32 MiB; the legacy page failed with a server error for this one: its message was translated without the number it
  holds). Otherwise it stages the upload (`stageUpload($upload->path, $upload->name)`; a failure is logged with the exception's class only), and with
  `JobQueue::isAsynchronous()` enqueues `portability/import` (data `user`, `file`, `type`; run as the user; a refusal discards the upload and says so)
  or, without, registers the job with `PageContext::afterResponse()`. The archive's start does the same
  with `portability/export` (data `user`). The listeners are registered by `Idno\Core\Admin::registerEventHooks()`
  (the worker's boot has them). The "Idno" import form, which had no code behind it, is gone: an Idno RSS file
  imports through the WordPress form. Pinned by `Tests/Characterisation/ImportAnswersTest` (recordings from the legacy page; the file field sent as a list is its `CHANGED` case).
- The worker is a console process: `Config::loadIniFiles()` gives it the host of the boot `url` (its host
  was empty, so its file directory, named after the host, was not the pages'). Pinned by
  `Tests/Queue/QueueWorkerHostTest`.
- `SettingsRedactor::redact($settings, $replacement)` is the one rule for which settings are secrets
  (a password, secret, token, key, credential, signature, salt, DSN, JWT, HMAC, authorization, bearer, OAuth,
  IndieAuth, cookie, `private` or service user name, at any depth, and the names `dbstring` and `proxy_string`; an OAuth `client_id` is public, and a number under a
  key that names a duration (`form_token_expiry`) is no secret; a value that starts `sk_live_`, `sk_test_`,
  `rk_live_` or `rk_test_` is removed whatever its key). It is a DENYLIST of key names: a secret under another name is
  not found, so an archive's `config.json` is to be reviewed before it is shared; a string that is an address with a user name or
  password has them removed wherever it is, through the LAST `@` (`withoutUserInfo()` fails closed: a secret holding `/`, `?`, `#` or `@` goes whole, and `https://host:8080/@user` is over-redacted; `PWD` and `OLDPWD` are not secrets, `MYSQL_PWD` is; a `password=`, `pwd=`, `passwd=` or `pass=` parameter of a connection string is removed up to the next `;` whatever the setting is called, and a password may hold white space on one line); a key that names a `webhook` keeps its entries with each address
  reduced to scheme and host (the path is the secret). The diagnostics page (marker `** REDACTED **`, on a
  copy, for the configuration, `$_SESSION` and `$_SERVER`) and the archive's `config.json` (keys removed) use it.
- An import reads its upload from a file in a private directory this install makes
  (`<temporary>/idno-import-<32 hex>`, mode 0700, removed when the import ends).
- A command-line process (the queue worker, a console plugin) draws the core templates as a web request does: core's
  directory is the template cascade's last base (the cascade is built with it, nothing adds it at boot), so the export
  and import result mails have bodies in the worker. Pinned by
  `Tests/Kernel/ConsoleTemplatesTest`, `TemplateContractTest::testConsoleProcessFindsCoreTemplates` and `Tests/Acceptance/PhaseWalkthroughTest`. What the worker sends to other
  servers (ActivityPub activities, webmentions) is built by the request that queued it, not drawn in the worker
  (`QueuedDeliveryTest::testTheContentTheWorkerDeliversIsTheFormattedBodyOfThePost`).
- `Entity::getBySlug()` finds the stored (percent-encoded) slug of a path segment the web server decoded, and the
  `:slug` route token matches any segment without a slash or a dot: an article titled `Café notes` is served at
  `/2024/caf%C3%A9-notes` (`SlugRoutingTest`).
- `WordPressImporter` appends a category as a hashtag only when the body does not already show that tag (a
  re-import of an export of this site does not repeat them).
- The deprecated `Migration::archiveExportFolder()` makes its zip in a directory of its own in the temporary
  directory (`idno-archive-<32 hex>`, mode 0700) and returns the path inside it; the caller removes both.
- The console never creates a Site record: under `IDNO_CONSOLE`, `Idno::site_details()` uses the `Site` record
  whose domain is the host of the boot `url` (the worker's host), else the only `Site` record there is, else none
  (a console process does not create one). Creating one in the worker made a second
  site per queue run. A web request finds the record by that domain, else uses the `Site` record the site already has (a
  moved site's record keeps the domain it was made with and is not rewritten; when a 1.x database holds several, the one named after the host, else the OLDEST by `created`: the lookup reads two records, and only for several asks again), and makes one only when there is none: the
  host is the configured `url`'s (see "Configuration"), never the request's, so no request can make a second record. Pinned by
  `Tests/Queue/QueueWorkerHostTest` and `Tests/Characterisation/PublishedIdentifiersTest`.
