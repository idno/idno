# Testing

Reference for Idno's coding agents and contributors. The core rules are in `AGENTS.md`; read this file before you change code in this area, and update it in the same change when behaviour changes. Cross-references name the file that holds the section.

## Build & Test

```bash
# Install dependencies
composer install

# Local test rig: a database + php -S web server (http://127.0.0.1:8089/)
composer test:up        # start the rig on SQLite: needs nothing but PHP (the default); creates the schema
composer test:up:mysql  # start the rig on MySQL 8 in Docker (127.0.0.1:33306)
IDNO_RIG_MYSQL_IMAGE=mariadb:10.6 composer test:up:mysql  # the same, on MariaDB 10.6 (any MySQL or MariaDB image)
composer test           # run the full suite (core + plugins + unit tier); needs the rig, either mode
composer test:down      # stop the rig, whichever mode, and delete its database

# The dependency-free unit tier (Tests/Unit/): needs no rig, no database server, no configuration
composer test:unit

# The MongoDB import's end-to-end test (Tests/Import) against a real MongoDB, in Docker (needs nothing
# but Docker; see "Importing a MongoDB site" (docs/agents/upgrade.md))
composer test:mongo-import

# The mail delivery test (Tests/Mail/MailpitDeliveryTest) against real Mailpit servers, in Docker (see "Mail" (docs/agents/mail.md))
composer test:mail

# The file store's test (Tests/Storage/S3ServiceTest) against an S3-compatible service, in Docker (see "The file store" (docs/agents/storage.md))
composer test:s3                   # with Docker absent or not answering it prints "Docker is not running: the S3 service test needs it." and exits 1, as test:mail does (it does not skip)

# Run one directory or file (a plugin's tests, the kernel tests, ...)
composer test -- IdnoPlugins/ActivityPub/Tests/
composer test -- Tests/Kernel

# Coding standard and PHP syntax check
vendor/bin/phpcs -n
php -l path/to/File.php

# The command line (Symfony's commands and the legacy console plugins), against the test rig
composer console -- list
composer console -- idno:upgrade   # create or upgrade the database (the rig runs it on test:up)
composer console -- idno:upgrade --drop-legacy   # list (and with --yes delete) a completed upgrade's legacy_ tables
composer console -- idno:import:mongo --target=sqlite:///data/new.sqlite   # move a MongoDB site into a new, empty database
```

- `composer test` is `IDNO_DOMAIN=127.0.0.1 IDNO_PORT=8089 php -d error_reporting=22527 vendor/bin/phpunit`:
  the rig's address, and PHP deprecations excluded (on PHP 8.5 legacy code emits them, and the rig's
  `pedantic_mode` turns them into exceptions). Do not run bare `vendor/bin/phpunit` locally. CI
  (`.github/workflows/tests.yml`) does run bare `vendor/bin/phpunit`, because its php.ini already
  excludes deprecations.
- Every Composer script that runs PHPUnit or the rig (`test`, `test:unit`, `test:up`,
  `test:up:mysql`, `test:down`) is a list whose first entry is `Composer\Config::disableProcessTimeout`:
  Composer's default 300-second process timeout would kill the whole suite on MySQL (about four
  minutes). Arguments after `--` still reach the command. Keep that entry when you change one.
  Rough times: the unit tier about fifteen seconds (3,512 tests); the whole suite (9,195 tests) 40 minutes on SQLite, 66 minutes on MySQL 8.0 and 58 minutes on MariaDB 10.6 (all on one development machine with other work running beside it; the figures move with the machine's load: an earlier MySQL run took 88 minutes).
- Likewise run the console as `composer console -- <command>` against the rig; on a site without
  `pedantic_mode` it is `php bin/console <command>` (`idno.php` and `known.php` are aliases). See
  "Console commands" below.
- PHPUnit config: `phpunit.xml` (bootstrap: `Tests/_bootstrap.php`; `phpunit.xml` sets `memory_limit` to 512M, because the
  whole suite runs in one process: the peak is 275 MB on SQLite, 283 MB on MySQL 8.0 and 283 MB on MariaDB 10.6, of 9,195 tests each, well under the guard's 380 MB; the largest classes each leave about 20 MB or
  less behind: a second kernel's container, the export archive tests), and it peaked at 455 MB when every entity a test
  built was kept alive for the rest of the run by the event listener `Entity::registerEventHooks()` added for each object
  (see below)) for `composer test`. The extension `Tests\Support\MemoryGuard` and its listener
  `Tests\Support\MemoryGuardListener` (both listed in `phpunit.xml`, so not in the unit tier; the listener forwards the suite
  events of each class, which bracket `setUpBeforeClass()` and `tearDownAfterClass()`, where a test hook runs after
  `setUpBeforeClass()`) record, for each test class, the memory in use when its suite starts and, after a garbage collection,
  when it ends (what the class left behind, what it allocated in `setUpBeforeClass()` included; a class whose tests run in
  more than one stretch, in a random order, has its figures added up), and FAIL the run (a message on standard error naming the five classes that left the most
  behind; exit status 2 when a test errored, as PHPUnit's own, else 1) when the peak passes `MemoryGuard::LIMIT_MB` (380;
  `IDNO_TEST_MEMORY_LIMIT_MB=<n>` changes it, 0 turns the failure off, and a value that is not a whole number stops the run
  at once with a message). The same `phpunit.xml` runs in CI's MySQL and MariaDB jobs; `IDNO_TEST_MEMORY_REPORT` gives the peak of a run on either, and a peak above about 300 MB is a cause to fix or a limit to raise. To rank a whole run: `IDNO_TEST_MEMORY_REPORT=/tmp/memory.json composer test` writes every class's figures
  (`peak` and, per class, `tests`, `start`, `kept` in bytes). When the guard fires, look for a test case property, a static, a
  listener, a kernel or a `Process` that outlives its test (release it in `tearDown()`), not for a higher limit; a class that
  keeps more than a few megabytes is worth a look. `Tests/Unit/Support/MemoryGuardTest` pins the verdict, the limit's parsing, the exit status and the class bounds.
  `phpunit.unit.xml` (bootstrap: `Tests/_bootstrap_unit.php`, one suite `Unit` covering `Tests/Unit/`)
  for `composer test:unit`
- Test tiers. **Unit** (`Tests/Unit/`, `composer test:unit`): runs with nothing but PHP and Composer's
  autoloader (and the PHP extensions `composer.json` requires, `pdo_sqlite` included).
  The services of the bundled plugins have their unit tests in `Tests/Unit/Plugins/<Plugin>/`.
  A plugin's own tests (`IdnoPlugins/<Name>/Tests/`) that the rig's plugin list cannot serve (Moderation, Portfolios, Video, Atmosphere are not on in it) run on a private site with the plugin enabled (`Tests\Support\PrivateSiteTestCase`); `Tests\Support\RedrawnPage` undoes, before a comparison, what the pages that were redrawn since changed in the XHR recordings (those recordings are the legacy pages', and are not written again).
  `Tests/_bootstrap_unit.php` loads only `vendor/autoload.php`: a unit test must not use
  `Idno::site()`, boot the kernel, read `configuration/` or the environment's site settings,
  connect to a database SERVER, open a database FILE outside a temporary directory it creates and
  removes, touch the network, or need the web server. It may start a short child PHP process
  (`PHP_BINARY`, given only the autoloader), as `PluginCodeCheckTest` does to see what a process
  that stops leaves behind. An in-memory SQLite database (`:memory:`) is
  allowed: the storage contract runs on one in the unit tier. It must not depend on which
  bootstrap ran: `Tests/Unit/` is also part of `composer test` (it falls under the `Idno Basic
  Unit Tests` suite's `Tests/` directory, once), where it runs after the full bootstrap.
  **Everything else** (`composer test`) needs the rig, in either mode (see below): kernel tests (`Tests/Kernel`), console command tests (`Tests/Console`: a command built with the rig's store and run in process, `ConvertFieldCommandTest`; `FilesMoveCommandTest` builds its command over two temporary directories, and runs the console application on the rig's own store for a dry run),
  the storage contract bound to a private MySQL or MariaDB database of the rig's server
  (`Tests/Storage/JsonMySqlRecordStoreTest`: `JsonRecordStore` with `MySqlDialect`, which skips on
  SQLite; the contract itself, `Tests/Storage/Contract/RecordStoreContract`, is dependency-free and
  also runs against the in-memory store and against `JsonRecordStore` on in-memory SQLite in
  `Tests/Unit/Storage` (`InMemoryRecordStoreTest`, `JsonSqliteRecordStoreTest`); its expectations
  are the MySQL store's, and the hooks a binding overrides are only where the databases really
  differ: `expectLongSearchTermToMatchSubstring`, `expectBooleanModeSearch` (no full-text index in
  memory or on SQLite), `expectNonAsciiCaseToBeIgnored`, `expectAccentsToBeIgnored`,
  `expectExpansionsToBeEqual`, `expectTrailingSpacesToBeIgnored` and
  `expectTextToSortFoldedToUpperCase` (MySQL's `utf8mb4_unicode_520_ci` against the in-memory
  store's upper-case folding and SQLite's NOCASE),
  `expectCreatedToBeComparedInTheTimeZoneOfItsSave` (the in-memory store keeps `created` as text),
  `expectFloatsInExponentFormToMatchTheirJsonText` (MySQL 8's JSON functions); `SettingsRecordStore` has the same two bindings of one test case
  (`Tests/Storage/Contract/SettingsRecordStoreContract`: `Tests/Unit/Storage/SettingsRecordStoreTest`
  on an SQLite file in a temporary directory and `Tests/Storage/SettingsRecordStoreMySqlTest` on a private MySQL or MariaDB
  database); the
  SQLite tests that need a kernel or a database file, `SqliteConnectionTest` and
  `SqliteConcurrencyTest`, are in `Tests/Storage`; the entity query contract,
  `Tests/Storage/Contract/EntityQueryContract`, needs the rig and runs against
  `EntityRepository` in `EntityRepositoryTest` (MySQL and SQLite; both contracts were first proven
  against the old SQL backend, `Idno\Data\MySQL`, since removed, and pin its behaviour as
  literals, with the deliberate differences listed under the `db()` bullet); the storage services are tested in
  `StorageServicesTest`, and `EntityRepository::count()`'s criteria in the unit tier,
  `Tests/Unit/Storage/EntityRepositoryCriteriaTest`; the `db()` adapter in
  `Tests/Kernel/RepositoryDataConciergeTest`), the black-box characterisation suite
  (`Tests/Characterisation`, which drives the running site over HTTP) and the plugin tests.
- Tests bootstrap from environment variables `IDNO_DOMAIN` / `IDNO_PORT` (default `localhost`, 80)
- Tests require a running database and web server; `composer test:up` provides both (see `Tests/rig/` and `docs/developers/testing.md`)
- The rig needs PHP's `intl` extension for the tests that write a date in another language (`LocalDatesTest` skips them without it, saying so); CI loads it in every job, and the Docker image installs it.
- The rig has two modes, with the same web server (`php -S` on 127.0.0.1:8089, `Tests/rig/router.php`,
  `APP_ENV=test`, `APP_DEBUG=1`), the same `pedantic_mode` and the same plugins; only the database
  settings differ (`Tests/rig/config.sqlite.ini` and `Tests/rig/config.ini`, pinned by
  `Tests/Kernel/RigScriptsTest`). The web server runs four workers (`PHP_CLI_SERVER_WORKERS=4` in
  `up.sh`, as CI's servers run eight): the site makes requests to itself while it serves another (a
  webmention to a page of its own, an outbound request answered by a `/_test/` route), which would
  wait for ever with one worker. The workers are children of the server and outlive it, so `down.sh`
  stops them before it stops the server, and by the pids `up.sh` recorded when the server's own process has died first (`RigScriptsTest` pins the count and that they stop):
  - **SQLite** (`composer test:up`, the default): no Docker, nothing but PHP. The database file
    (`site.sqlite`, with its `-wal`/`-shm` files) and the upload directory (`uploads/`) are in
    `<sys_get_temp_dir()>/idno-test-rig-<first 12 hex digits of the SHA-256 of the checkout's real
    path>/`, so two checkouts (git worktrees) never share a database or uploads. `up.sh` creates it
    as an empty file (a re-run keeps the file there and its data). No step of this mode runs `docker`.
  - **MySQL** (`composer test:up:mysql`): MySQL 8 in Docker on 127.0.0.1:33306, database
    `known_unittest`, created empty by the image; the upload directory is in the same per-checkout
    temporary directory. Use it for anything that touches the SQL dialect, search (MySQL's full-text
    index), the schema migrations on MySQL or MySQL's refusals and error codes: the tests bound to
    those skip on SQLite and say why. Run the whole suite on MySQL (and on MariaDB, below) before
    merging such a change (CI runs SQLite, MySQL and MariaDB).
    `IDNO_RIG_MYSQL_IMAGE` selects the Docker image (default `mysql:8.0`; e.g. `mariadb:10.6`, whose
    image honours the `MYSQL_*` variables; the healthcheck uses `mysqladmin` or `mariadb-admin`,
    whichever the image has). The image the database was started from
    is recorded in the per-checkout temporary directory (`mysql-image`; none recorded means
    `mysql:8.0`): `test:up:mysql` with another image stops the running database first (`down.sh`),
    and the container is started with `--renew-anon-volumes`, so whenever compose recreates it (a new
    image, or any change to the service in `docker-compose.yml`) it starts on an empty data directory
    (the schema is created again, below), and the previous test data is gone; a re-run that needs no
    new container keeps its data. `down.sh` removes the container's data volume
    (`docker compose down -v`). The whole suite passes on MySQL 8.0 and MariaDB 10.6 alike.
    **MySQL 8.4** (`IDNO_RIG_MYSQL_IMAGE=mysql:8.4 composer test:up:mysql`) refuses foreign keys to a
    column that is not unique (`restrict_fk_on_non_standard_key` is on), as a managed 8.4 service does
    for a real 1.x database: run `Tests/Upgrade` (and `Tests/Storage`, `Tests/Console`) on it whenever the
    upgrade's table handling changes. The 1.x fixture (`Tests/Upgrade/LegacyFixture`) allows such keys
    in its own session while it builds the old schema and restores the default after, so the code
    under test meets the server as it is. CI does not run 8.4 yet.
  - In both modes, once the database is up and before the web server starts, `up.sh` creates the
    schema with `bin/console idno:upgrade` (the tables and the field indexes; see "Console
    commands"), in the rig's environment (`APP_ENV=test`, `APP_DEBUG=1`, deprecations excluded, as
    `composer console` runs it); on a database that has the schema it re-checks the core declared
    indexed fields and, last, those of the enabled plugins (creating any that are missing) and otherwise
    says there is nothing to do (the command then runs with the legacy application booted, as any command does
    with the schema gate open).
    No SQL file is loaded; `up.sh` has no special case for the gate.
  - Starting one mode while the other is running stops the other first (`down.sh`, which deletes its
    database). `composer test:down` stops whichever is running (it is safe when nothing is), deletes
    the per-checkout temporary directory (and, in MySQL mode, the container), and leaves
    `configuration/config.ini` as it is. It always completes that cleanup: when the container cannot
    be stopped (Docker absent or not running) it prints a warning and carries on. It signals only
    the rig's own `php -S` and that server's worker processes (the process in `Tests/rig/.server.pid` must be `php ... -S 127.0.0.1:<port>
    ... Tests/rig/router.php`; any other process is left alone and the stale pid file removed). The
    mode is recorded in `Tests/rig/.mode` (gitignored) only once its database is up, so a
    `test:up:mysql` that fails (Docker not running) leaves nothing a plain `test:up` must stop.
    `IDNO_RIG_PORT` overrides the web server's port for `RigScriptsTest` only (the rig's config says 8089).
  - `configuration/config.ini`: every config the rig writes starts with the marker line
    `; idno-test-rig: generated by the local test rig (Tests/rig/); composer test:up may replace this file.`
    (`Tests/rig/lib.sh`; a file starting with the rig's older first line,
    `; Idno configuration for the local test rig (see Tests/rig/up.sh).`, counts as the rig's too). The
    rig writes the file when there is none and replaces one that carries the marker (that is how the
    mode switches); it never touches one without the marker (a developer's own): `up.sh` exits 1 and
    says so, before starting or stopping anything.
  - On SQLite, these skip, each with its reason: the tests on private MySQL databases
    (`JsonMySqlRecordStoreTest`, `SettingsRecordStoreMySqlTest`, `IndexedFieldsMySqlTest`,
    `SchemaMigratorMySqlTest`, `InstallerSchemaTest`; their contracts run on SQLite in the unit
    tier; and `Tests/Upgrade/LegacyDataCopierTest`, `Tests/Upgrade/LegacyTablesTest` and every case of
    `Tests/Upgrade/UpgradeEndToEndTest` but the empty database's: no 1.x site runs on SQLite), the MySQL connection service's tests (`Tests/Storage/DatabaseConnectionTest`: nothing of
    it compiled into the container, lazy, the old backend's session, failures), and the `RepositoryDataConciergeTest` cases that need MySQL (`requireMysql()`: the old
    backend's MySQL connection, full-text settings, a lost MySQL connection, `database` names that
    mean MySQL). `EntityRepositoryTest` and `UpgradeCommandTest` run on both. Nothing else skips
    but `PagePerformanceTest`, which skips without `IDNO_TEST_PERFORMANCE` (the unreachable-database tests run on both: a closed port on MySQL, a database file in a
    missing directory on SQLite); the characterisation suite runs in full on both.
- Every test server (the rig's, a private site's, an uninstalled site's, the end-to-end tests') keeps its PHP session files in a directory of its own
  (`session.save_path`: the rig's is `sessions/` in its per-checkout temporary directory, a private site's `sessionDirectory()`, each removed with its owner; CI's servers use `$RUNNER_TEMP/idno-sessions`) and has the
  temporary directory of the PHPUnit process (`TMPDIR`, so that what it writes there, the mail log and the sinks, is where the test reads it): PHP's default session
  directory is shared by every process of the machine, accumulates the sessions of every test of every checkout for a week, and the garbage collection of it that one
  request in a thousand runs stats every file, for tens of seconds. `Tests\Support\WebServer` starts and stops every `php -S` of the tests (it records the workers' pids once the
  server listens and ends them all in `stop()`, also when the master has died; it signals only a recorded pid whose command line is still its server's); a test that
  starts a server uses it, never `proc_open()` and `pkill`. A test of a private site that asserts nothing was mailed for a failure calls `MailsAlerts::mailAlertsToAnAdministrator()` first (a site with no `oops_notify` never mails one, so the assertion could not fail).
- A test that needs a site of its own extends `Tests\Support\PrivateSiteTestCase` (abstract): each test starts
  `php -S` (four workers, a free port, never 8089) on a private database (a private database of the rig's MySQL or
  MariaDB server, or an SQLite file in a temporary directory; the schema from `idno:upgrade`), with its own
  `IDNO_URL`, `IDNO_TEST_HTTP_ALLOW` naming itself and an upload directory (`IDNO_UPLOADPATH`, removed in
  `tearDown()`, with an assertion that the rig's shared upload directory gained no file), and stops it and drops the
  database in `tearDown()`. The site is SYNCHRONOUS. It gives `site()`, `baseUrl()`, `console()`, `runInSite()`,
  `registerUser()` (the site's first administrator, made as the installation's last step makes it, then logged in over HTTP; a member on a site that has one)/`publishStatus()` (over HTTP), `sessionCookie()`, `formToken()`, `serverLog()`, and a subclass
  adds to the site's environment by overriding `siteEnvironment()` (`IDNO_THEME`, the mail switches) and to its PHP settings by overriding `siteIni()` (the site's sessions are files in `sessionDirectory()`, its own directory, for the site's servers and for `console()` and `runInSite()`; a `session.save_path` in `siteIni()` replaces it; on MySQL and MariaDB the sessions are the rows of `idno_sessions` in the site's own database, which `siteConnection()` reads; `StatelessAuthenticationTest` proves its property on each); `IDNO_TEST_SERVER_NO_PATH_INFO=1` and
  `IDNO_TEST_SUBDIRECTORY=<name>` in the environment make the server behave as Apache or nginx do for the route table's path, and serve a site under `/<name>/`; `IDNO_TEST_SERVER_NAME_FROM_HOST=1` makes `SERVER_NAME` the request's `Host`, as Apache does by default, for a test of what a visitor's `Host` header must not decide). `startExtraServer(array $environment, array $ini = [], string $host = '127.0.0.1'): string`
  starts a second `php -S` (a free port, stopped in `tearDown()`) on the same database and upload directory, with other
  environment variables or PHP settings (the production environment, opcache), and returns its base URL. `$host` is the host name in that URL (`localhost` is another name for the loopback address): a site moved to another host, not only another port.
  Anything a test keeps between tests for a site (a logged-in session cookie, what its seed returned) is keyed by `siteKey()` (the
  site's own directory), never by `baseUrl()`: ports are handed out in turn and come round again in a long run (every connection
  takes one), so a later site can get the address of an earlier one, and a cookie cached by address is then a session the new
  site never issued (its POSTs are refused with a redirect, which looks like success to a test that checks only the status).
  A class whose tests only READ the site shares one site (`protected const SHARED_SITE = true`): the first test starts it, `seedSharedSite()` writes what
  every test reads (once, after the site has answered a request), and the site, its extra servers (kept by environment and ini) and its database stay until
  `tearDownAfterClass()`. After every test the fingerprint (`siteFingerprint()`: the rows of `idno_entities`, `idno_reader`, `idno_site`, the settings and
  the names and sizes of the uploaded files; never sessions or the queue) is compared with the one taken after seeding: a test that changed the site fails
  ("changed the shared site") and the next test gets a rebuilt site; the site's cache pool is emptied; every test must ask for the same environment
  (`Tests/Characterisation/SharedSiteTest` pins the guard for an entity row, a setting, an uploaded file, a record of the `reader` collection and a write through an extra server, the environment check and the kept extra servers). A test that changes the site (a user, a post, a setting, a plugin) stays in a class of its own that is not shared,
  or puts the change back exactly; `RenderedSiteTestCase::seedSite()` returns what it seeded the first time on a shared site.
- A test that needs a site with the asynchronous event queue (the rig's site is synchronous) extends
  `Tests\Queue\AsyncSiteTestCase`, a `PrivateSiteTestCase` that sets `IDNO_EVENT_QUEUE=AsynchronousQueue` (through
  `additionalEnvironment()`; `siteEnvironment()` stays the test class's) and adds `runWorkerOnce()`
  (`bin/console service-event-queue --once`, same environment), `sink()`, `queuedEvents()` and
  `failedEvents()` (the messages waiting in, and failed from, the `idno_messages` table), `markTakenAgo()`,
  `addFollower()` and `storeQueuedEvent()`. `Tests/Queue/QueuedDeliveryTest` and `QueuedDeliveryBehindTlsTest` pin what queued events
  deliver (the signed ActivityPub delivery, webmentions, who an event runs as, failing events, the
  worker's output), `QueueWorkCommandTest` the worker command and `QueueSettingSiteTest` (and its
  synchronous twin) what the `event_queue` setting means to the code that asks; they do not run in the
  unit tier and skip on a MongoDB site.
- Import and export are tested in `Tests/Portability/` (the importers on two hand-written fixtures, the feed
  and archive exports, the jobs with doubles for their state and mail, a 64 MiB file exported under a memory
  limit of 32M in a subprocess, `QueuedPortabilityTest` on an asynchronous site), `Tests/Unit/Portability/`
  (`SafeXml`, `SettingsRedactor`, `ImportedMedia`, `ImportedImages`), `Tests/Kernel/PortabilityServicesTest`
  and, over HTTP, `Tests/Characterisation/AdminPortabilityPagesTest` (who reaches the pages, the downloads,
  who can fetch an archive, the work after the answer) and `AdminImportWithoutPedanticModeTest`.
- Acceptance tests (`Tests/Acceptance/`, what a site owner does, end to end, with the pieces working TOGETHER;
  each walkthrough is one ordered scenario on one site that carries its state from step to step, driven over
  HTTP with forms and their signed tokens through `Tests\Acceptance\Browser`, the worker as a subprocess, mail
  read from a `ScriptedSmtpServer`). `PhaseWalkthroughTest`, on an asynchronous site whose server demands a login:
  the mail settings saved on `/admin/email` (a wrong password fails, the corrected one works, and a fresh process
  of the site means the saved port), an invitation and its link, a password reset, French and English pages, the
  full archive (queued, worked, mailed, downloaded with `Cache-Control: private, no-store` by the administrator
  only, opened and checked for the member's posts with their access and publish status, an uploaded file's bytes,
  the record dump and no secret), a WordPress import (nothing announced to a follower, the draft not public) and
  the HSTS state of a host seen by a second process and expired (three command-line processes: an outbound HTTPS
  request cannot be made in a test, and nothing a request does reaches the pool, so that a web process and the
  worker share it is NOT covered). `UpgradedSiteWalkthroughTest` (MySQL and MariaDB; skips on SQLite): a 1.x
  database whose stored settings have `smtp_host` with no port, an empty `smtp_secure` and `cache`, upgraded over
  HTTP; the reset mail is delivered with those settings (a fresh process of the site builds the transport for
  port 25, in the clear, through `TestMailTransportFactory::built()`), the `cache` setting is warned about once per
  process that uses the cache, and French is shown. `RoundTripTest`: a WXR exported from one site is imported
  into a second, empty one (`restartSite()` stops the first), and its docblock lists what survives and what does
  not. A defect a walkthrough finds in production code is a test of the wanted behaviour that calls
  `markTestIncomplete()` when it sees the defect, so it takes over by itself when the defect is fixed. Run it
  with `composer test -- Tests/Acceptance` on each database; the manual checks that no test replaces are in
  `docs/developers/release-checklist.md`.
- Pages that controllers serve are pinned at four levels. Unit tier: `Tests/Unit/Http/Page/` (the attribute, the context, the renderer with doubles, the two listeners, `AddedHeaders`, `PageRedirect`, `PageNotModified`, `ConditionalRequest`, `HttpDate`),
- The post permalink (`Idno\Pages\Entity\View`, which every bundled content type's permalink and `/view/<id>` route to) is held to recorded answers (`Tests\Support\RecordedAnswers`) captured from the legacy page, on the site `PermalinkSiteCase` seeds (the golden pages' site, a third member, Bob's post of each content type and of each state, a deleted post, a non-ASCII slug, a one-word slug, a note with an annotation of each kind, the `hub` setting): `Tests/Characterisation/PermalinkAnswersTest` (`fixtures/answers/permalink/`: each content type in each form AS A VISITOR; each state of a post for a visitor, another member, the owner and an administrator in HTML, JSON and Markdown; the owner and an administrator for Bob's post of each content type, the annotated note and the draft; each route shape, spelling and method; conditional requests, recorded in the direction the legacy page compares them; and the number of database statements of a visitor's GET, in `statements-sqlite.txt` or `statements-mysql.txt` by the database family), `PermalinkWalledAnswersTest` (a private site, `permalink-walled/`: a visitor and a member for the states and for a status and an article in each form, the owner and an administrator for a few posts), `PermalinkWritesTest` (POST, DELETE, PUT and PATCH by each kind of requester, in the plain, XHR, `?_t=json` and signed forms; `permalink-writes/`), `PermalinkWebmentionsTest` (`permalink-webmentions/`: what the page does with a mention it is handed) and `PermalinkStructuresTest` (the one layout; a stored `permalink_structure` ignored; the other two layouts a site could once choose, sent to the post's address; `permalink-structures/`: the `year-slug-*` and `hub-empty-*` recordings are the legacy page's, the `other-layout-*` ones were captured on purpose when the setting was removed). Each answer the page that serves the permalink now gives differently, on purpose, is listed in its class's `CHANGED` (`PermalinkAnswersTest`: the conditional requests, whose recordings keep the legacy comparison, and the XHR GET and HEAD; `PermalinkWritesTest`: a DELETE with no form token, and the JSON that tells a signed request where to go), the recording is kept as the legacy page made it and the test asserts the new answer.
  `Tests/Unit/Http/Controller/` (each service on doubles of its interfaces, `HomepageControllerTest` and `DiscoveryControllersTest` for the routes and attributes), `Tests/Unit/Http/PageRouteConventionTest`;
  the kernel tier (`ControllerPageTest`, `ControllerPageEquivalenceTest` and `ControllerPageMembersTest`: the current page against a real legacy page; `LegacyPageLifecycleTest`, `LegacyPageDrawerTest`,
  `LegacyHeaderReconcilerTest`, `LegacyRoutedPagesTest`, `PageRoutesTest`, `SitePageRoutesTest`, `PageRedirectKernelTest`), over HTTP each page held to what a legacy page did (`SitePageDrawingTest` on the fixtures
  `LegacyDrawPage` and `SitePageFixtureController`), the real pages line by line (`PortedPagesTest`, `PageContractTest`, `CachingHeadersTest`, `PageHeadersTest`, `PrivateSiteAccessTest`,
  `WebmentionToADeletedPageTest`) and the home page's replacement (`StaticPagesHomepageTest`, `StaticPagesHomepageMatrixTest`). The Legacy pages plugin's own tests (a third-party `Page` served, refused and
  taking a core address while the plugin is on; its address the 404 while it is off) are in `IdnoPlugins/LegacyPages/Tests/`.
  The fixtures: `Tests\Fixtures\SitePageFixtureController` (a controller site page), `LegacyPlainPage`, `LegacyDrawPage`, `LegacyAccountDrawPage` and `LegacyAdminDrawPage` (real legacy pages to compare with),
  `ClaimingPage` (a legacy page at `/_test/legacy-claim`, and at the login address under `IDNO_TEST_CLAIM_ROUTES=login-hijack`) and `TestEventHooks` (switched by `IDNO_TEST_HOMEPAGE_LISTENERS`, `IDNO_TEST_RECORD_PAGES`, `IDNO_TEST_DRAW_HEADERS`).
- The shortlink and the annotation pages are held to recorded answers the same way: `Tests/Characterisation/AnnotationAnswersTest` (a shared site, the permalink site with annotations on Bob's posts of each state and a short code on six posts: `fixtures/answers/annotations/` for the lists and the single annotations in each form, for each state of a post and each viewer, and for each spelling and method; `shortlink/` for `/s/<code>`) and `AnnotationDeleteTest` (`annotation-delete/`: a POST to the delete addresses by each kind of requester, on a site of its own), with the cases the pages answer differently on purpose in each class's `CHANGED`; `AnnotationOtherLayoutTest`, `AnnotationOtherLayoutDeleteTest` (on `AnnotationLayoutSiteCase`) and `PermalinkStructureFormTest` hold what no legacy page did.
- The profile page (`Idno\Pages\User\View`, at `/profile/<handle>`, its friendly content paths and `/actor/<handle>` where ActivityPub does not take it) is held to recorded answers the same way: `Tests/Characterisation/ProfileAnswersTest` (a shared site on `ProfileSiteCase`, the permalink site with the accounts' `updated` fixed: `fixtures/answers/profile/` for Ada's, Bob's and Carol's profiles to each viewer in each template type, each friendly path, page of the stream, spelling and method, a signed request, a conditional request, what the ActivityPub plugin answers at `/actor/<handle>`, and `statements-<family>`, the database statements of a visitor's GET), `ProfileWalledAnswersTest` (`profile-walled/`, a private site) and `ProfileWritesTest` (`profile-writes/`, on a site of its own: the edit form's multipart POST and each way a DELETE is made, by each kind of requester); `ProfileSubdirectoryTest` asserts the page under `/blog/`.
- The page of a stored file (`/file/<id>` and `/file/<id>/<name>`) is held to recorded answers the same way: `Tests/Characterisation/FileAnswersTest` (a shared site on `FileSiteCase`, the permalink site with ten files of fixed ids and 300 bytes each: a public image, a PDF, an HTML file that is a download, a file attached to each of Bob's notes (public, members only, private, draft), an archive carrying `restricted`, one carrying `site_export` and the one the settings record as `export_file_id` in capitals: `fixtures/answers/files/` for each file to each viewer, each form of a `Range` header, a HEAD and an OPTIONS request, a signed request, a conditional request, an XHR request, an id that is no file and each spelling of the address), `FileWalledAnswersTest` (`files-walled/`, a private site) and `FileSubdirectoryTest`; every seeded file has a fixed modification time (`FileSiteCase::WRITTEN`), which is its `Last-Modified`; the legacy page sent the time of the request, and a recording marks `Last-Modified` instead of holding it (`withTheRequestTimeMarked()`, the marker stands for both), and every answer that sends a file carries `Content-Security-Policy: sandbox` (a PDF's does not), asserted and taken off before a recording is compared (`forTheRecording()`). The cases the page answers differently on purpose are in the class's `CHANGED` (case => reason) and each is held to its recording but for what changed (`KINDS`: the download's name, a 416's `Content-Length: 0`, the legacy 404 page of a request the route does not take, an XHR request's headers, the conditional request's corrected comparison and dating, a file of a post the viewer may not read answering as a missing file: `hidden`). `FileStreamingTest` streams 64 MiB from a server with `memory_limit=32M` and `output_buffering` on, whole and in a range, and a HEAD of it.
- Recorded answers (`Tests\Support\RecordedAnswers`, a trait): the status, headers and body of a page, normalised and kept as a text file in `Tests/Characterisation/fixtures/answers/<group>/<case>.txt`, so that a controller that replaces a legacy page is held to what the legacy page answered. A test calls `assertRecordedAnswer($group, $case, $response)` and `assertRecordedAnswersComplete()` from `tearDownAfterClass()`; a case named in the class's `CHANGED` constant (case => reason) is neither compared nor written, and the test asserts it itself. A file is `status <n>`, each header by lower-case name (sorted, values in the order received; `date`, `set-cookie`, `x-idno-build-fingerprint`, `connection`, `keep-alive`, `host` and a foreign `x-powered-by` left out; an `expires` is `<past>` or `<future: N days from the request>`), a blank line and the body through `PageNormaliser`. The rule for a recording: seed every entity, file, annotation and setting it shows with fixed `_id`, uuid, slug, `created` and `updated`; capture on the commit before the change (`IDNO_TEST_CAPTURE_GOLDENS=1`: the run writes and then FAILS naming the files; refused when `CI` is set); capture twice and require the second to equal the first (`IDNO_TEST_CAPTURE_GOLDENS=verify` compares two captures in one run and writes only when they match); commit the recordings in a commit of their own. The comparison normalises the site's address in the body and in every header value, and records `content-length` only as whether it equals the byte length of the answer's own body; `date` and `set-cookie` are never recorded. A capture refuses to write a recording that holds a 64-digit hex run (a form token the normaliser does not know) or the value of a cookie the response set, a `CHANGED` case needs a reason (a capture run fails for one no test recorded; a compare run never fails for a case it did not meet, so a filtered run passes, and a `CHANGED` entry whose case no test records any more goes unnoticed until the next capture run), `Tests\Unit\Support\RecordingOrphansTest` (`Tests\Support\RecordingOrphans`, which reads the sources of the classes that use the trait) fails for a group directory or a recording file whose group or case no such class names as a literal (so write each group and case as a literal: one built in a loop, or named only in a trait the check does not read, is reported as an orphan), the guard also catches a session id percent-encoded, form-encoded or JSON-escaped in a body or a header value, and a group or case name is lower case letters, digits, dots, hyphens and underscores.
  A class opts into the GRADUATED form with `protected const RECORD_MAIN_ONLY = true;` (read by `normalise()` through reflection on the using class): the status and every header are recorded as above and an HTML body as its `<title>` element and the first `<main` to its `</main>`, so a change to the shell or the menu touches the goldens only; a body with no `<main>` and every non-HTML body stay whole (`RecordedAnswers::titleAndMain()`, pinned by `Tests/Unit/Support/RecordedAnswersMainOnlyTest`).
- What every `/account` and `/admin` route (and `/search/users/`) answers to every kind of caller is ONE generated matrix, not a group of recordings: `Tests/Characterisation/SettingsPagesMatrixTest` (a shared site, served twice over one database, the second server with `IDNO_WALLED_GARDEN` as the private site) and its fixture `Tests/Characterisation/fixtures/settings-pages-matrix.txt` (outside `fixtures/answers/`, so `RecordingOrphansTest` does not see it), one line a cell `<form> <path> as <caller>[@private]: status= type= location= shell= title= main= [keys=] cache-control= pragma= expires= vary= x-robots-tag= x-content-type-options= referrer-policy= access-control-allow-origin= other=`. The routes are the keys of `Tests/Kernel/fixtures/core-routes.php` under `/account` and `/admin` plus `/search/users/?` and `/admin/welcome/?`, less the three visitor pages and the omitted keys, so a deleted route's lines must go with its key (a recorded cell no route makes fails the test); the callers are `visitor`, `member`, `admin` (session) and `member-signed`, `admin-signed` (API signature); the forms are `get`, `json`, `jsonp`, `xhr`, `post` and `put` (no form token, empty body), and a malformed `Host` is held by a test of its own (`testARequestWithAMalformedHostIsRefusedByEveryPage`, a 400 for every page); a private-site cell is a visitor in every form, any other caller's `get`, or a member's or a signed member's `post`. A `post` cell records `token=refused` when the session holds, afterwards, the message the site adds for a missing form token (the reference text is read at seeding from a POST to the account settings, so no wording is kept in the test; a follow-up `GET /?_t=json` reads and uses it up), `token=none` when it holds none (the walled garden refused a visitor first, or a page accepted the POST), `token=signed` for an API signature, which needs no token. Every answer is asserted, in compare mode too, to hold no seeded API key, no seeded password, no `$2y$` hash and no other session's form token or id. A mask whose pattern changes no cell fails the test. A cell never writes (the fingerprint of the shared site is compared after the test; the first load of `/admin/export/` and `/admin/import/` writes the sweep's time, so the seeding loads them). `location` keeps the redirect's query (the site's address and a base64 `fwd` decoded). `main` is the first 16 hex digits of the SHA-256 of the normalised `<main>`, or `body:` and the same of the whole normalised body when the answer has none (every JSON answer: its sorted top-level `keys` are recorded in clear too); `golden` for the administrator's `get` on the OPEN site of a page a golden holds (a `@private` cell is hashed), `env` for the cells of `ENVIRONMENT` (the Diagnostics report, which no fragment can mask), `-` for an empty body. What is normalised before the hash: `PageNormaliser` (the site's address, ids, tokens, a time zone label's offset), the same for markup inside a JSON string, the time zone `<select>` reduced to its selected zone, the page of an exception reduced to its message, each seeded API key masked by its own marker (`{ada-key}`, `{bob-key}`), and, by `MASKS` (glob => `[pattern, replacement, what varies]`), the fragments of the About and Export pages that show the release or the server. Globs (`CHANGED`, `ENVIRONMENT`, `MASKS`) are matched on the cell's key with `*` within a segment (not across `/`), `**` anywhere and `{a,b}` for either text (so one entry names the routes and callers of a change; each alternative must match a cell); an entry that matches no cell, or a `GOLDEN` path that is no route, fails the test; a `CHANGED` cell replaces only the fields it lists and every other field is still compared. A capture (`IDNO_TEST_CAPTURE_GOLDENS=verify`) runs the matrix twice, refuses a 64-digit hex run, a seeded key, the seeded password or a session cookie, and empties and fills `<sys_get_temp_dir()>/idno-matrix-<12 hex of the checkout's real path>/` with every cell's masked `<main>` or body, `secrets.txt` (a seeded key in a page) and `defects.txt` (a status above 501, a PHP message, a stack trace, a path, a password hash, a 64-digit hex run or an unexpected address in a body as sent) for diffing.
- What a member or an extender sees of the editing pages, beyond the two matrices and the recordings: `Tests/Characterisation/UploadedFilesTest` (a photo is stored and shown, a post with no file or a file of another kind is refused, a profile picture is taken only when it is a picture), `RefusedFormKeepsChoicesTest` (a form that cannot be saved comes back at 400 with the access the member chose and every typed field, escaped, for every content type, and stores nothing), `RepliesAsStatusUpdatesTest` (replies stored as their own class by an earlier version are listed, shown and federated as status updates, on a shared site), `AnnotationPostAccessTest` (a like or reply only on a post the member may read), `PlaceLookupSiteTest` (the check-in lookup over HTTP: who may ask, what the site sends, what it keeps, what an owner can switch off), `ContentPagesRoutingTest` (a content type's addresses are served by the site's form and delete only where its plugin asked, and a plugin's own page keeps its addresses), `PermalinkWriteAccessTest` (the pages that change something take the session's form token), `BuiltInLookScriptsTest` (what the look's inline scripts do, the photo preview among them). No test drives a browser: the check-in form's script, the photo preview, the share page's focus script and the reorder script of the static pages are listed for a manual check in `docs/developers/release-checklist.md`.
- Commits that do not pass the suite on their own, for `git bisect skip` (the four tests they leave red pass again in the commit after): the check-in usability commits `f9a69b03a`, `f1c3c1785` and `f00a28db8`; the commit "feat!: serve the profile edit form from a controller"; and the two commits "fix: reordering static pages and the bookmark title lookup take the session's form token" and "fix: bound the share redirect's encoded address, hide a closed account's profile edit form, and correct the share and profile notes", which are followed by "test: give the static page reorder test an order that does not depend on equal priorities".
- The engine of that matrix is the trait `Tests\Support\AnswerMatrix` (the cell line, the field comparison, the `CHANGED`/`ENVIRONMENT`/`MASKS` globs, capture and verify, the fixture's read and write, the secret and defect checks, the scratch directory): a using class (which also uses `RecordedAnswers`) gives its cells (`matrixCells()`, each with its `key`), how it asks one (`matrixAnswer()`, which builds the line with `matrixDescribe()`), its fixture, heading, scratch prefix, the secrets a written fixture must not hold, the markers of the seeded secrets and the addresses a body may hold. The second matrix is `Tests/Characterisation/ContentPagesMatrixTest` (a shared site on `PermalinkSiteCase`, with Dora, a member whose `read_only` is set; fixture `fixtures/content-pages-matrix.txt`, scratch `idno-content-matrix-<12 hex>`): every page that edits, deletes or uploads content (each content type's new-post form, the form and the delete address of Bob's post of that type, `/edit/<id>`, `/delete/<id>`, `/attachment/<post>/<file>/`, `/annotation/post/`, `/share/`, `/profile/bob/edit/`, `/service/geo/geocoder/`) by `visitor`, `owner` (Bob), `member` (Carol), `admin`, `readonly` (session: `get`, `json`, `xhr`, `post`, `put`; `host` for the visitor) and `owner-signed`, `member-signed` (`get`, `json`, `xhr`, `put`, `host`, and a `post` only where the signed member is refused before anything is written: another member's post's edit and delete addresses and its file). Its `MASKS` replace the times of the post a new-post form describes (it does not exist yet) and the `rand()` id of a rich text field in a form's JSON. What the forms DO is recorded by `ContentWritesAnswersTest` (`content-writes/`, on a site of its own: for each content type a new post, a draft, a form that cannot be saved, an edit of Bob's post, a POST to an edit address whose id names no post, a signed new post and the delete, each followed by the page loaded next; a post a request makes gets fixed times written after the request, and its id, uuid, slug, address and file ids are labels named after the case that made it, `{post-id:status-create}`) and `EntityPagesAnswersTest` (`entity-pages/`: the generic edit and delete pages, the delete of a post's file, likes, an unlike and a reply, the share page, the profile edit page and the place lookup; the key of an annotation a request makes is a label and its time is fixed). Both run their scenario on a second site of their own when a capture is verified.
- Authentication, sessions and form tokens are pinned over HTTP in `Tests/Characterisation`: `AuthMatrixTest` (seven pages by six kinds of caller on the rig's site, and `PrivateSiteAccessTest`, the home page, its stream (`/content/all`) and the login page by five kinds of caller on a private site of its own, `walled_garden` set through `IDNO_WALLED_GARDEN`: anonymous, member and administrator by session, member and administrator by API signature, and an administrator's session carrying a member's signature, which acts as the member and leaves the carried session intact), `LoginFlowTest` (the login form, the two failure messages, `fwd`, `_t=json`, logout and its unsanitised redirect to the Referer, a blocked address, the events of authentication through `Tests\Fixtures\EventRecorder`), `CsrfTest` (the session's one token: the time and action a form names are ignored, a token lasts the session, it changes with the session id at login and does not survive logout, a form from before the upgrade fails once; the token endpoint), `SessionCookieTest` (name, flags, `SameSite=Lax`, no P3P, a session with the `secure` flag still logs in) and `SessionDataAcrossLoginTest` (registration on a site that has an administrator, which never makes one, a site with no user, which lets nobody register, password reset and change, the IndieAuth approval, and that a signed request leaves no login behind), `PasswordResetFlowTest` (the reset on a private site: where it ends, who is sent a code, where the code may appear, a refused code) and `PrivateSiteFrontDoorTest` (what a visitor and a member see at the door of a private site). The helpers they share are the trait `Tests\Support\LogsIn` (used by `PrivateSiteTestCase`, `Tests\Acceptance\Browser` and the characterisation tests that log in): a test never keeps its own copy of "log in over HTTP", "read the session cookie" or "read a form's token", and reads the session cookie's name from the configuration. `Tests\Fixtures\EventRecorder` (test environment only, wired in `config/services_test.php` as the configurator of the legacy event dispatcher) appends the authentication events to the file `IDNO_TEST_RECORD_EVENTS` names; inert otherwise. Each assertion is what the site does today, defects included (a logout message that is never shown, an unsanitised logout redirect); a change of one is made on purpose, in the test that pins it. The public pages are pinned the same way: `PortedPagesTest` (the home page in each form, the streams, feeds, search, tags and the small public endpoints, on the rig's site), `PageContractTest` (a private site that records `page/ready`, `page/head` and `page/get` through `Tests\Fixtures\PageEventRecorder`, installed by `TestEventHooks` when `IDNO_TEST_RECORD_PAGES` names a file, and answers a walled garden for each page) and `StaticPagesHomepageTest` (a static page as the home page).
- The third matrix is `Tests/Characterisation/PluginPagesMatrixTest` (a shared site, served twice, the second as the private site; fixture `fixtures/plugin-pages-matrix.txt`): the pages of the bundled plugins (the controllers now: ActivityPub's inboxes, actor, collections, NodeInfo, quote stamp and administration page, StaticPages, IndiePub's sign-in, token, Micropub, account pages and approval, HomepageTypes, the Like callback, Webhooks and Styles, whose cells were re-recorded when they moved: a method the route does not list gets the site's 404 page, a visitor is refused with JSON at the Like callback, an XHR answer has no XHR cache headers, and the stylesheet's answers carry its `ETag`, its five minutes of caching and `nosniff`; `Tests/Characterisation/StylesStylesheetTest` pins the 304 and the new link after a save) by `visitor`, `member`, `admin`, `member-signed`, `admin-signed`, `member-bearer` (only the IndieAuth token and Micropub endpoints) and `visitor@private`, in the forms `get`, `head`, `xhr`, `post`, `post-token`, `put` and `delete`. Bob's IndieAuth token, a public note, a static page, a stylesheet and a webhook are seeded with fixed values. A cell never changes the shared site (its fingerprint is compared afterwards); the signed administrator's requests to the admin and static page addresses answer 403 (closed to signed requests), which the matrix and `PluginWritesAnswersTest` both record. What those pages STORE is recorded by `PluginWritesAnswersTest` (`plugin-writes/`, `RECORD_MAIN_ONLY`: Styles, Webhooks, home page types, static pages (category, order, home page, and a page's save and delete by form, by its own address and by a signed administrator), the Like callback and IndiePub tokens, each as the redirect and the stored value read back; each case starts from members' sessions emptied of messages, and the day a token was issued and a made page's random id are masked). The rig's plugins include Styles and HomepageTypes (`alwaysplugins[]`).
- The registration page and the invitations are pinned by `Tests/Characterisation/RegistrationAnswersTest` (recorded answers, `fixtures/answers/registration/`, on a site of its own: the form to a visitor of an open and of a closed site, with a valid, an administrator's, an
  expired, a withdrawn, a resent, a used and a wrong code; each field the POST validates, with the form drawn again for a failed one; a signed-in member; the user limit; a private site; the setting pinned closed. Every case is captured from the page as it is: the first
  recordings were made from the page before invitations had roles, and were captured again for the answers that changed), `InvitationRegistrationTest` (who becomes an administrator, whose address the account has, one link used twice and at once), `AdminUsersInvitationsTest`
  (sending again, withdrawing, the box for an administrator invitation, the safeguards) and `InvitationAccessTest` and `ArrayInputTest` (who can read an invitation; every text field of the page as an array). The storage rule they stand on is in the contract
  (`RecordStoreContract::testOfTwoClaimsOfOneRecordExactlyOneWins`, every binding).
- Template rendering is pinned by `Tests/Kernel/TemplateContractTest` (the cascade as `DefaultTemplate` keeps it, on
  the fixture bases of `Tests/Fixtures/Templates/`, one subprocess a case because `Bonita\Main`'s paths are
  process-static: `Tests/Kernel/template_contract.php`), by `Tests/Templating/TemplateTypeRequestTest` (which `?_t=`
  types a request may choose, and that `?_t[]=` asks for no type and is no server error) and by golden pages,
  `Tests/Templating/fixtures/pages/` (`twenty26/`: Idno 2026, the look of every site, for a visitor; `logged-in/`: the
  administrator; and `non-html/`: RSS, JSON Feed, JSON, JSONP, the
  ActivityPub actor, KML, the JSON of each content type's permalink, its Markdown form (`markdown-<name>.md`, by the `.md` address), the Markdown of the listing pages, the login page and two error pages (`?_t=markdown`) and the password reset mail's two parts), made by
  `RenderedPagesTest` (`IDNO_THEME=Twenty26`: the name the look had as a theme, resolved to the built-in look) and
  `RenderedPagesNoThemeTest` (no theme: the variable unset; the same goldens, but `logged-in/admin-themes.html`, which says when a theme is pinned and so is drawn by this class alone) on private
  synchronous sites (`RenderedSiteTestCase`: fixed handles, entity ids, user ids, slugs, `created` and `updated`, a
  fixed public key, one post of each bundled content type and enough public notes for a second page; the page's own
  ids are the only variable things). A page is compared after `Tests\Templating\PageNormaliser`, which replaces only
  the site's address, the form token and its time (only a value of the token's shape), ids made by `uniqid()`,
  `md5(rand())` and `rand()` (numbered by first appearance), the base64 address in an annotation's delete link, the
  built assets' modification-time cache-buster, the password reset code and the file of a draw case in a debug error page, and, for an HTML page only, makes white space
  that touches a tag one line break; the contents of `<script>`, `<style>`, `<pre>` and `<textarea>` are untouched (an unclosed one: everything after
  its opening tag), a comment is one token whatever it holds (what stands before its first tag kept, the rest normalised as markup). It does NOT fold
  the spellings of a character (`&amp;` and `&`, `&#039;`, `&#39;`, `&apos;` and `'`, `&quot;` and `"` are different pages): a golden records how a template escapes, so a change
  in escaping shows. every replacement is in
  `Tests/Unit/Templating/PageNormaliserTest` with a near-miss it must not touch, and a new one needs a reason there. The
  JSON goldens of the form pages (`json-account-settings-logged-in`, `json-status-edit-logged-in`) pin `formFields` and the absence of `csrf` (the form token is never printed)
  (the second replaces the time of the note that does not exist yet, in that page's test, not in the normaliser), and every mail
  of `templates/email*` has a golden (`non-html/mail-<name>.html` and `.txt`, drawn in the site by
  `RenderedSiteTestCase::drawMails()` from `MAIL_CASES`: fixed variables, the shell's link made with no request path, so a mail
  drawn by the web path, the password reset, differs only there).
  A golden is written, not compared, when `IDNO_TEST_CAPTURE_GOLDENS=1`: that run always FAILS, naming the files it wrote
  (so a capture is never a green run), is refused when `CI` is set, and also fails if two looks render a shared golden
  differently. Goldens are captured from the code they pin, are the same on SQLite, MySQL and MariaDB, and a change to one
  is made on purpose, in a commit that says which page and why. `*.json` is gitignored, so JSON output is saved as
  `.txt`. `Tests/Templating/fixtures/fallback-trace.php` has `traced`: for each type that is not a web page, the `classic`
  files it draws, derived from a real traced run; and `classic`: every file under `templates/classic/` of core and the
  bundled plugins, computed from the file system and asserted (`Tests/Unit/Templating/ClassicTemplatesTest`: each has a `default`
  template of the same name beside it (a Twig file: `CoreTemplatesAreTwigTest` forbids a `.tpl.php` there), only `.tpl.php` files are in `classic`, and the recorded list is the file system's). With
  `IDNO_TEST_TEMPLATE_TRACE=<file>` in the site's environment every template draw appends `type<TAB>name<TAB>file`
  (file relative to the project, or `-`) to the file, through `Idno\Templating\TemplateRenderer::$trace`, a static `?\Closure` hook that
  only `Tests\Fixtures\TemplateTrace` (a `kernel.request` listener registered in `config/services_test.php`) sets, and
  only when the variable names a file; nothing is called or written otherwise. `Tests/Kernel/BuiltInLookTest` is the built-in look
  on private sites: no theme, a stored `Twenty26` (resolved, never saved or announced) and a retired theme (saved as no theme and
  announced once), a pinned theme, `?_t=modern` (the default type), `?_t=classic` and traversal types (refused, in any letter case: on a file
  system that ignores case `CLASSIC` is the directory), a third-party plugin's `templates/modern/` file (still wins; one deprecation
  line a request) and a theme in `Themes/` (its `default/` override and `[extensions]`), a hostile webmention author and the drafts page.
  The Twig templates of core and the bundled plugins are proven by the golden pages and by the tests that pin
  what a golden does not draw; the `.tpl.php` files they replaced are gone, and nothing compares a Twig file with another rendering.
  `Tests/Unit/Templating/CoreTemplatesAreTwigTest` holds the end state: no `.tpl.php` is left under a `default`, `email` or `email-text`
  directory of core or a bundled plugin, and a locator over core and every bundled plugin resolves a Twig file for every name that has one there.
  The draw cases are goldens too: `TemplateDrawCasesTest` writes the normalised output of each labelled case (every `draw*Cases()` group, the mails that
  have no golden page, and `DRAWS`) to `Tests/Templating/fixtures/draws/<group>-<case label>.html` (`.txt` for the plain text of a mail; never `.json`, which git
  ignores) and compares it on every run, with `IDNO_TEST_CAPTURE_GOLDENS=1` writing them by the page goldens' rules (`RenderedSiteTestCase::drawGolden()`). A case that
  is not the same twice is made so in the case (a fixed `_id` for an entity it creates, a fixed stored time), never skipped. `Tests/Templating/JsonKeysTest` requests
  `?_t=json` of every page of the visitor, member and administrator lists, pins the sorted top-level keys of each answer in `Tests/Templating/fixtures/json-keys.php`
  (a page that is not JSON by its status), and fails for a key at any depth that `SettingsRedactor` calls a secret, (a `csrf` key is one: the form token is never printed) except the few names listed in
  `SECRET_NAMED_KEYS_ALLOWED` with why. `Tests/Templating/CanarySweepTest` creates each bundled content type and an annotation of each kind with `"><x-canary a='1`
  in every string a member or a remote party can set, draws the streams, permalinks and the owner's edit pages, and fails for an `x-canary` element (parsed with
  `Dom\HTMLDocument`) or an attribute the canary started.
  `Tests/Templating/TemplateDrawCasesTest` is a smoke test of what no golden page draws: it visits `EXTRA_PAGES` (admin, account,
  the welcome page, error and empty pages, as visitor, administrator, member and new user) and the golden pages' own visits (without comparing
  them), then draws in the site the mails, the entity, form, account, admin and plugin cases with hostile values, empty states and
  plugin states, and `DRAWS` (a template no page reaches); every page must answer below 500, every case must draw without an
  error, the `DRAWS` must differ from one another, and every Twig file of core and the bundled plugins must have been drawn at least once
  (read from the template trace, `Tests\Fixtures\TemplateTrace`, which its `runInSite()` installs in each script too): a new Twig file
  that no page or case reaches fails it. It extends `RenderedSiteTestCase` with `protected bool $compareGoldens = false`. The deliberate
  differences of the Twig look from the look it replaced, and the hostile values every template must escape, are pinned by assertions of
  their own, mostly `Tests/Templating/TemplateEscapingTest`, `FormControlsTest`, `UserSearchActionLinksTest`,
  `Tests/Kernel/BuiltInLookTest` and `Tests/Characterisation/MailFlowsTest`.
  `raw-allowlist.php` lists every `|raw` of a core or bundled Twig file with its reason (`RawUsageTest`: also `autoescape false`, `filter raw`, `apply raw`, `|raw()` and `source()`). `untranslated-text-allowlist.php` lists the words of a built-in or mail template that are shown as written (names of products, formats, protocols and fields), each with its reason (`UntranslatedTemplateTextTest`).
  `Tests/Templating/PagePerformanceTest` (skipped unless `IDNO_TEST_PERFORMANCE` is `record` or `compare`) is a tool for a change that may
  make pages slower, not a gate: it serves the fixture site from a server of the test (`PrivateSiteTestCase::startExtraServer()`: test
  environment, debug off, opcache on, checked through `/_test/server`; an outbound request fails at once), warms each page (`/` and a
  note's permalink) with 10 requests and times it in 5 blocks of 40 sequential requests; the number for a page is the smallest block median.
  `record` writes the two numbers to `<sys_get_temp_dir()>/idno-perf-baseline-<12 hex digits of the SHA-256 of the checkout's real path>.json`;
  `compare` asserts each is at most 1.20 times the baseline's and prints both numbers and ratios before the first is asserted. A baseline is a
  number from one moment of one machine (it varied 13% on a repeat): record it on the commit before the change, in the same session, compare
  after, and repeat a failing comparison before believing it. The two-server comparison with the old engine that the port was judged by
  (the home page about 1.18 and a note's permalink about 1.14 at the end of the port, medians of five runs) is gone with the old templates.
  Twig templates in the cascade are pinned by
  `Tests/Kernel/CascadeTest` and `TwigEngineTest` (the fixture bases' Twig files, one subprocess a case:
  `Tests/Kernel/template_twig.php`, run through `RunsTwigCases`), `TwigTrimTest` and, in the unit tier, `CascadeTwigLoaderTest`,
  `IdnoTwigExtensionTest`, `TemplateLocatorTest` and `EngineCostTest` (what drawing a template must not cost, counted: a path of the file system is asked about once, the
  loader resolves a name once, a compiled template is drawn without Twig building its extensions); see "Templates" (docs/agents/templates.md). In a stored draw the release, the build and the PHP version are written `{version}`, `{build}` and `{php}` (the administration panels print them, and they are facts of the run).
- A test never compares two separately generated timestamps for equality (a time the code under test made against `time()` or `date()` in the test, or two times made at two moments): it asserts against a stored value, an injected clock, or a range, and never sleeps to make two moments differ.
- Three test suites: `Idno Basic Unit Tests` (`Tests/`), `Characterisation` (`Tests/Characterisation/`), `Plugins`
- CI (`.github/workflows/tests.yml`): `phpcs`; the unit tier as its own job on PHP 8.4 and 8.5
  (`composer test:unit`, no services); the SQLite job on PHP 8.4 and 8.5, which uses the rig exactly as a developer does
  (`composer test:up`, then `composer test`; no service containers, no Docker); and the MySQL 8.0 job (PHP 8.4) and the
  MariaDB 10.6 job (PHP 8.5), which use the rig too (`composer test:up:mysql`, with `IDNO_RIG_MYSQL_IMAGE=mariadb:10.6` for MariaDB, then
  `composer test`): one configuration, one router and one way to run the suite on every database. No job loads a coverage driver
  (`coverage: none`). Each of those whole-suite jobs runs as four shards side by side, each with a rig of its own:
  `php Tests/rig/shard.php <shard> 4 <file>` writes a PHPUnit configuration that lists that shard's test files (every `*Test.php`
  under `Tests/` and a plugin's `Tests/`, dealt out by weight so the shards take about as long as each other; every file is in exactly
  one shard, and the same files always give the same shards) and `composer test -- -c <file>` runs it. A test therefore never relies
  on another test class having run before it. To run one shard locally, do the same two commands against the rig.
- Passwords are hashed at bcrypt cost 5 in the test environment (`config/services_test.php`; the site's own cost, `Passwords::COST`,
  is 12 and takes about a fifth of a second for every user a test makes and every login). A test that needs a hasher asks the
  container for `Idno\Security\Passwords`, never `new Passwords()`, whose hashes the site would upgrade at the next login;
  `Tests/Unit/Security/PasswordsTest` pins the cost a site hashes at. And, on PHP 8.4 only, the `mongo-import` job (a `mongo:6` service and the
  SQLite rig: `composer test -- Tests/Import` with `IDNO_TEST_MONGO_URL`, the one test that needs a
  MongoDB server; then the same on a `mysql:8.0` service (`Tests/build/config_mysql.ini` as `configuration/config.ini`, the schema from `idno:upgrade`, bare `vendor/bin/phpunit`), each run checked
  with `Tests/rig/mongo-import-check.php` that the end-to-end test ran), the `mail` job and the `s3` job (`Tests/rig/s3.sh`, the script `composer test:s3` runs; the server is Versity S3 Gateway's POSIX backend, `SERVICE_IMAGE` and `SERVICE_COMMAND` at the top of the script, plus the readiness check in `s3-container.sh`, are all a swap changes; it refuses unsigned requests and accepts both no ACL and `aws_acl=private`: an S3 service container and a PHP container on a network of their own, no host port; `Tests/rig/s3-check.php` fails a run in which `S3ServiceTest` skipped; it covers the store, not a whole site on the bucket: the file page's access check is the same on any store). Tests must not assume a
  particular site URL (use the site's configured URL, e.g. `$this->site()->baseUrl()`), plugin list
  or stored content beyond what both the rig's and CI's configurations provide; derive expectations
  from the configuration or the filesystem. Both load the same plugins: keep `alwaysplugins[]` in
  `Tests/rig/config.ini`, `Tests/rig/config.sqlite.ini` and `Tests/build/config_mysql.ini` in step
  (`Tests/Kernel/RigScriptsTest` checks the rig's two and the CI copy, and that it is the only
  `Tests/build/config_*.ini`). Every test that touches the database runs on MySQL and SQLite (the
  storage-bound classes key their skips on `ConnectionParameters::driverFamily()`).
