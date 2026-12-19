# Kernel and services

Reference for Idno's coding agents and contributors. The core rules are in `AGENTS.md`; read this file before you change code in this area, and update it in the same change when behaviour changes. Cross-references name the file that holds the section.

### Kernel and services

- `Idno\Kernel` is configured by `config/` (`bundles.php`: FrameworkBundle, MonologBundle,
  DoctrineBundle (DBAL only, no ORM) and TwigBundle (see "Templates" (docs/agents/templates.md)); `packages/framework.php`: Symfony's session and error
  handling are disabled, the legacy application owns both; `packages/doctrine.php`: the DBAL
  connection, see below; `services.php`; `routes.php`).
  `Kernel::boot()` stops for a site with no configuration (`LegacyBootstrap::installed()` is false: `Kernel::installed()`, see "Installation" (docs/agents/installation.md)),
  asks the schema gate (`Idno\Upgrade\SchemaGate`, a public service, unless a kernel has already
  booted the legacy application in this process: `LegacyBootstrap::bootedInThisProcess()`), and
  boots the legacy application through `Idno\Legacy\LegacyBootstrap` only when the gate is open;
  `Kernel::legacyBooted()` says whether it did. Pass `bootLegacy: false` to the constructor to boot
  the kernel alone, as some tests do: such a kernel never asks the gate, and the gate's listener
  does nothing in it.
- `framework.handle_all_throwables` is FALSE (`config/packages/framework.php`): Symfony dispatches `kernel.exception` for an `\Exception` only, and an `\Error` thrown
  outside a site page's controller (a `kernel.request` listener, any other controller) ends at `FatalErrorPage`, as before. A site page's controller is the one place an `\Error`
  is made an exception (see "Errors on a site page" (docs/agents/routes-and-site-pages.md)).
- The listeners around site pages (`LegacyRoutedPages`, `PageRequestListener`, `PageExceptionListener`, `LegacyHeaderReconciler`) take what needs the legacy application as SERVICE
  CLOSURES (the route table, the lifecycle, the renderer, the logger) and do nothing, building nothing, unless the request is the main one, `Kernel::legacyBooted()` is true and the request is a site page's. `framework.disallow_search_engine_index` is left on (Symfony's `DisallowRobotsIndexingListener` adds `X-Robots-Tag: noindex` to a response with none in debug mode); the
  reconciler takes the tag off a SITE PAGE's response unless the response had it before, and every other controller keeps it. `Idno\Core\Session::init()` sets `session_cache_limiter('nocache')` itself,
  so the session's caching lines, which a site page sends in place of the response's, do not depend on the host's `php.ini`.
- The legacy application is a process-wide singleton (`Idno::site()`, `Idno::container()`,
  constants, shutdown functions). `LegacyBootstrap::boot()` is idempotent per process: once
  any kernel has booted it, booting another kernel leaves the first one's container and
  site in place. The trap: every kernel's container still builds its OWN legacy services
  through `LegacyServiceFactory` (a new, empty `PageHandler`, a new `Config`, ...). Only
  the first kernel booted in a process has legacy services wired to `Idno::site()`. In a
  second kernel, anything injected with `PageHandler` or `Config` gets objects that are not
  `Idno::site()`'s, and the Legacy pages plugin's dispatcher throws a `\LogicException` rather
  than serve 404s from an empty route table.
- `config/services.php` scans `Idno/<dir>` for each directory in
  `Idno\Kernel\CodeFingerprint::SERVICE_DIRECTORIES` (`Kernel`, `Config`, `Http`,
  `Console`, `Legacy`, `Storage`, `Upgrade`, `Queue`, `Mail`, `Portability`, `Templating`, `Security`, `Install`) and registers the classes as autowired, autoconfigured
  services, except the files it excludes (classes that are not services, or that are wired
  by hand). Value objects and static helpers in a scanned directory are not services and
  must be added to the `$excludes` map in `config/services.php` (today in `Idno/Storage/`:
  `ConnectionFactory.php`, `ConnectionParameters.php`, `Criteria.php`, `Criterion/`, `EntityClassFinder.php`, `EntityQuery.php`,
  `Attribute/` (attribute classes), `FixedAccessContext.php`, `FixedRecordDefaults.php`, `IdentityTypeMap.php`, `Migrations/` (the schema migrations),
  `Files/` (the file store, below), `MySqlSemantics.php`, `Platform/`, `QuoteNormaliser.php`, `RecordDefaults.php`, `RecordIndex.php` and `SettingsRecordStore.php`; in `Idno/Legacy/`, `FlysystemFile.php`, `FlysystemFileSystem.php`, `RepositoryDataConcierge.php`
  and `LegacySqlMaintenance.php`, which `LegacyServiceFactory::db()`
  builds, and `MessengerEventQueue.php` and `LateLogger.php`, which `LegacyServiceFactory::queue()` builds; in `Idno/Upgrade/`, the value objects `UpgradeProgress.php` and `PublicMessage.php`, the
  enum `SchemaStatus.php`, the exception `LegacyTableReferenced.php`, the static helpers
  `ServerVersion.php` and `UpgradePage.php`, and the copier's helpers `ConfigCopier.php`,
  `DocumentCheck.php`, `LegacySource.php`, `RowWriter.php`, and `Mongo/`, the MongoDB import, built with
  new by its command), or the container will try to autowire
  them. `RecordStore` implementations (`InMemoryRecordStore.php`,
  `JsonRecordStore.php`, `SettingsRecordStore.php`) are excluded too: the container's `RecordStore` is built by a factory (see
  the storage services below). The container's `Idno\Storage\TypeMap` is `AttributeTypeMap` (an alias in `config/services.php`). `BootConfigConnectionFactory.php` is
  excluded from the scan and wired by hand. In `Idno/Kernel/`, the files in `CodeFingerprint::NOT_SERVICES` are excluded: the
  compiler passes (`Compiler/`, `DoctrineTrimPass.php`, `MessengerTrimPass.php`, `TwigTrimPass.php`; the kernel adds them in
  `build()`) and the classes the kernel uses before the container exists (`InstalledPlugin.php`, `InstalledPlugins.php`,
  `PluginAutoloader.php`, `PluginCodeCheck.php`), and the two that cannot be autowired or hold only a list (`PluginListener.php`,
  whose constructor takes a `\Closure`, made by `PluginListenerPass`; `RenamedEvents.php`); in
  `Idno/Queue/`, the message `QueuedEvent.php`, the interfaces `EventTrigger.php`, `EntityCache.php` and
  `UserContext.php`, `ResilientTransport.php` (a decorator) and `KeepFailedMessage.php` (wired by hand),
  `StopWhenQueueIsEmpty.php` (built by the command) and the static helper `WorkerSiteUrl.php`; in
  `Idno/Portability/`, the static helpers `SafeXml.php` and `SettingsRedactor.php`, the value objects
  `ImportedPost.php`, `ImportedComment.php` and `ImportResult.php`, the helper `ImportedImages.php`, the five
  interfaces, and `ImportedMedia.php` (wired by hand: it takes a closure that fetches the remote client), and in `Idno/Templating/` the value objects and static helpers
  `LocatedTemplate.php`, `OutputBuffers.php`, `ShellHeaders.php`, `TemplateName.php` and `TypeChain.php` and the classes wired by hand (`CascadeTwigLoader.php`,
  `SlotRegistry.php`, `TemplateCascade.php`, `TemplateRenderer.php`, `TwigTemplateEngine.php`), and in `Idno/Install/`
  everything but the services (`InstallPaths`, wired with the project directory, `WebInstaller`, `SetupToken` and the two
  listeners): `AdministratorDetails.php`, `CheckResult.php`, `ConfigFile.php`, `DatabaseChoice.php`, `DatabaseFinding.php`,
  `FirstAdministrator.php` (an interface, aliased to `Idno\Legacy\LegacyFirstAdministrator`), `InstallForm.php`,
  `InstallPage.php`, `ServerChecks.php` and `SiteAddress.php`.
- The database connection: DoctrineBundle's `database_connection` service (`doctrine.dbal.default_connection`,
  autowired as `Doctrine\DBAL\Connection`). `config/packages/doctrine.php` configures no credentials:
  `Idno\Storage\BootConfigConnectionFactory` decorates the bundle's connection factory and, when
  the service is first fetched, replaces the parameters with `ConnectionParameters::fromLegacyConfig()`
  of the `BootConfig` (through `Idno\Storage\ConnectionFactory`, a static helper that is the one place
  deciding a legacy configuration's parameters and middlewares: `ConnectionFactory::forConfig()` gives
  the same connection, lazy, for any configuration, as the MongoDB import builds its target) (plus the `RDS_*` environment variables for `beanstalk-mysql`), so no
  configuration value is compiled into the container. It reproduces the legacy connection
  exactly: DSN charset `utf8mb4` (the schema's tables are utf8mb4), `Pdo\Mysql::ATTR_LOCAL_INFILE => 1`,
  `ERRMODE_EXCEPTION`, emulated prepares, the same session `sql_mode` and time zone. On a site whose
  `database` is `sqlite` (`dbname` is the database file's path, or `:memory:`), the factory also
  adds `Idno\Storage\Platform\SqliteConnectionSetup` to the connection's middlewares; on every
  site it adds `Idno\Storage\Platform\ConnectFailureIsFinal` last (a first connect that fails is
  never retried on that connection: see "The schema gate and the upgrade" (docs/agents/upgrade.md)); the MySQL connection's
  parameters and options are as before. The service is
  lazy: fetching it does not connect (the first query does; on an SQL site the `db()` service
  fetches it and connects it during `Idno::init()`, see the `db()` bullet below). What the
  `database` setting means is decided by `ConnectionParameters::driverFamily()`, which the
  connection factory and `LegacyRecordStoreFactory` use for every value:
  `mysql`/`beanstalk-mysql` → `mysql`, `sqlite` → `sqlite`, `mongo`/`mongodb` and the removed backend's class name `Idno\Data\Mongo` (any case, leading backslash optional) → `mongo`; any other
  value is `other` when it names a loadable backend class the way the legacy
  `Idno::componentFactory()` reads it (a full class name, or a class in `Idno\Data\`, extending
  `Idno\Core\DataConcierge`; `ConnectionParameters::backendClass()`), and otherwise `mysql`, because
  `componentFactory()` fell back to the old MySQL backend for a name it could not load.
  `LegacyServiceFactory::db()` decides `beanstalk-mysql` itself, in its own `switch`, before it asks
  `driverFamily()`: it copies the `RDS_*` server variables into the legacy config and builds the
  adapter on MySQL (`ConnectionParameters::fromLegacyConfig()` repeats that `RDS_*` mapping for the
  connection: keep them in step if you change either); every other value goes to `driverFamily()`
  (`mysql`/`sqlite`: the adapter; `other`: the class, through `componentFactory()`; `mongo`: a
  `\LogicException` with the MongoDB message, which only code that builds the service although the
  schema gate is closed can reach). `mongo` stays a family so that nothing connects for such a site
  and the gate can say what to do (`SchemaStatus::MongoRetired`). On a MongoDB or
  `other` site the container compiles and the kernel boots as before, but fetching the
  service throws a `\LogicException`: nothing but the schema gate may fetch the connection while
  the kernel boots (no `kernel.request` listener, no service built at boot; the gate's
  `SchemaState` checks `driverFamily()` first and fetches nothing on a site that is not SQL), and
  code that uses it must only run on an SQL site. Query logging and profiling are off (`config/packages/doctrine.php`). DoctrineBundle
  brings only the connection: `Idno\Kernel\DoctrineTrimPass` (a compiler pass added in
  `Kernel::build()`) removes every console command the bundle registers (no `doctrine:*` or
  `dbal:*` command exists; `dbal:run-sql` and `doctrine:database:drop` would act on the site's
  database) and its idle-connection `kernel.request` listener. `Tests/Kernel/DoctrineTrimTest`
  pins both in the test and prod containers. Do not add them back.
- SQL against the site's tables (`JsonRecordStore`, `SettingsRecordStore`, see "Database" (docs/agents/storage.md)): bind
  EVERY value as a string, as the old backend did (true is '1', false '', numbers their text, null
  NULL), except a float operand of a document-field condition, which is its JSON text
  (`RecordIndex::floatText()`); the contract pins behaviour that depends on it (`$lt` on a document
  field compares text). Never interpolate a value; identifiers are collection names reduced to
  `[a-zA-Z0-9_]` and indexed-field names `[a-z0-9_]{1,48}`, quoted by the `Dialect`, and the JSON path
  of an ad-hoc field is a bound parameter. A collection `c` exists when its table `idno_<c>` does
  (the `SchemaCatalog` says so); any other name gives false, null, `[]` or 0 without querying it. A
  `created` operand is read in PHP (`MySqlSemantics::epoch()`): one that is not a datetime literal
  makes the query match nothing on every engine, and is never sent. A SELECT the database rejects for
  its operand matches nothing (`Dialect::isRejectedOperand()`: on MySQL and MariaDB, error 1064 only
  for a statement holding a boolean-mode full-text search, whose parser rejects terms such as
  `abc@def.com`); every other driver error (lost connection, broken SQL) propagates. A write returns
  false when the database refuses the record's data (`Dialect::isRefusedData()`, an allowlist:
  constraint violations, deadlock and lock-wait, and on MySQL and MariaDB 1292, 1366, 1406, and the
  JSON functions' refusals of a document: MySQL 3140, 3141, 3157; MariaDB 4035 to 4040 when the
  message speaks of JSON, because MySQL uses those numbers for other errors); every
  other error propagates. `JsonRecordStore::save()` is ONE statement, so it returns the id only when
  the row is stored, false when the data was refused, and throws otherwise; `SettingsRecordStore`
  rolls its transaction back before it returns false or throws. `RecordStore::claim()` is `delete()` that says whether THIS call removed the record (one `delete ... where id = ?` and its affected rows; the settings store does the same for its one document):
  of any number of callers at once exactly one is told true, where `delete()` says true for an id that is not there; the contract holds every binding to it (`RecordStoreContract::testOfTwoClaimsOfOneRecordExactlyOneWins`). The `RecordStore` interface states
  this error contract for every implementation (what returns false, `[]`, 0 or null; everything else
  is thrown, from every method); `Tests/Unit/Storage/JsonRecordStoreFailureTest` and
  `SettingsRecordStoreContract` pin the throwing side.
- SQLite (`Idno\Storage\Platform\SqliteDialect`, SQLite 3.38 or later with the JSON functions,
  through `pdo_sqlite`; the connection setup refuses an older library, or one built without
  `json_valid()`, with a `\LogicException` naming the version required and the one found): the same
  stores, held to the same contracts with the hook values of `JsonSqliteRecordStoreTest`. **SQLite is
  a supported production database for a small site**: one server, a local disk, sessions as PHP files
  (see the `db()` bullet; kept in a private directory of the site's own when PHP's `session.save_path` and the boot setting `session_path` name none: `Idno\Security\SessionDirectory::choose()` picks `IDNO_SESSION_DIR`, else `var/sessions/`, else `<temporary directory>/idno-sessions-<12 hex of the SHA-256 of the project's real path>`, created 0700; an existing directory this user owns that is more open is tightened to 0700 and used; accepted only when it is no link, is a directory, is owned by this user, is writable, and `CacheDirResolver::usableAndPrivate($dir, requireOwner: true)` holds and `(fileperms & 0077) === 0` (a session file's name is its id, so a directory others can list gives sessions away; `CacheDirResolver`'s own rule is unchanged); `IDNO_SESSION_DIR` must be absolute; `Session::init()` then starts the session with that path and `session.gc_probability` 1, `gc_divisor` 1000, on a web request of a file-session site only: never under `IDNO_CONSOLE` and never under the `cli` or `phpdbg` SAPI (a script that boots `Idno/start.php` as another user would otherwise own the directory against the web server; `php -S` is `cli-server` and counts as web; an application server running PHP workers under the `cli` SAPI (RoadRunner, Swoole) is treated as the command line and keeps PHP's own session directory, so set `session.save_path` or `session_path` there; without ext-posix the owner of a directory cannot be learned, so every Idno-made candidate is refused and PHP's default and the one warning follow); a refused `IDNO_SESSION_DIR`, or a `var/sessions` that exists and cannot be used, is said in ONE warning (naming the setting, or `var/sessions` with the `chown` and `rm` fix, never a server path; a web request keeps no static between requests, so `Idno\Security\SessionDirectoryReport` remembers it in the site's own cache pool, key a hash of the setting and the problem, for an hour; the pool is fetched only when there is a problem to say, through a closure, because the session starts before the cache and logger; a missing, disabled or failing pool means the line is said once per request, never an exception) and the next candidate is taken; none usable: PHP's default and one warning naming `session_path`; every test server names its own `session.save_path` and `Tests/_bootstrap.php` gives the PHPUnit process one; pinned by `SessionDirectoryTest` and `FileSessionSiteTest`; members of a site whose sessions were in PHP's temporary directory were signed out once by the upgrade), search without a full-text index, ASCII-only case folding (below), backups
  with `.backup` or a copy of the file while no writer is active. It is NOT supported on a network
  filesystem (NFS, SMB) or with several web servers on one file. The web installer and `idno:install` can set up an
  SQLite site (see "Entry points" (docs/agents/entry-points-and-request-lifecycle.md)), and so can a configuration written by hand (`database =
  sqlite`, `dbname = data/idno.sqlite`); the test rig's SQLite mode is an SQLite site too (see
  "Build & Test"). Where the file lives: `dbname` is the
  file's path; one that is not `:memory:` and not absolute (no leading `/`, no Windows drive) is under
  the project directory (`ConnectionParameters::fromLegacyConfig($config, $server, $projectDir)`: every
  caller passes it, the connection factory the kernel's `kernel.project_dir`; with null a relative path
  is left as written), and the `data/` directory (tracked only for its `.htaccess` and `readme.txt`;
  the rest is gitignored) is where a site's file belongs. The database URL (`IDNO_DATABASE_URL`,
  `KNOWN_DATABASE_URL`) is read by `ConnectionParameters::fromUrl()`, the one place: `sqlite` gives
  `database = sqlite` and `dbname` the URL's path less ONE leading slash (`sqlite:///data/idno.sqlite`
  is `data/idno.sqlite`, relative to the project; `sqlite:////var/lib/idno.sqlite` is
  `/var/lib/idno.sqlite`; `sqlite:///:memory:` is `:memory:`); every other scheme gives `database` the
  scheme and `dbname` the path's last segment, with `dbuser`, `dbpass`, `dbhost` and `dbport`. The
  upgrade's lock file is `<database file>.upgrade.lock`. Neither `data/` nor a file ending `.sqlite`,
  `.sqlite-wal`, `.sqlite-shm` or `.upgrade.lock` may be served: `.htaccess`,
  `warmup/webserver-configs/htaccess.dist`, `htaccess-2.4.dist` and `nginx.conf`,
  `docker/caddy/Caddyfile` and both routers refuse them, `data/.htaccess` denies all, and
  `Tests/Characterisation/DeniedPathsTest` pins every one. Every SQLite connection the storage uses MUST
  have `SqliteConnectionSetup` among its DBAL middlewares (the `database_connection` service of an
  SQLite site has it; a connection you build yourself needs
  `(new Configuration())->setMiddlewares([new SqliteConnectionSetup()])`, as
  `Tests\Storage\PrivateDatabase` does; the middleware refuses any connection that is not
  `Pdo\Sqlite`): on each new physical connection it sets `busy_timeout = 5000`,
  `journal_mode = WAL` and `foreign_keys = ON`. It registers nothing: the schema uses built-in
  collations and functions only, so the database file opens, checks (`PRAGMA integrity_check`),
  dumps and restores with the standard `sqlite3` tool. `new SqliteDialect()` takes nothing.
  - WAL needs shared memory between the processes using the file: never put the database on a
    network filesystem (NFS, SMB). A backup: a copy of the file with its `-wal`/`-shm` files while
    no writer is active, or `sqlite3`'s `.backup`.
  - Differences from MySQL: search never uses a full-text index (a term over 5 bytes matches any of
    its words as a substring, whatever `boolean_search` and `bypass_fulltext_search` say; no boolean
    operators, no parse errors); text compares with NOCASE, which ignores the case of ASCII letters
    only (`ÉTÉ` is not `été`, `café` is not `cafe`, `straße` is not `strasse`, `word ` is not
    `word`: MySQL and MariaDB equate each pair), and orders text folded to upper case (`_` after
    the letters, where MySQL sorts it before them);
    lengths are not enforced (an `_id` over the 36 characters of MySQL's `id` column is stored).
  - A write that cannot get the write lock within the busy timeout ("database is locked") is
    refused data: `save()` returns false (two processes writing at once both succeed: each waits for
    the other's lock, `SqliteConcurrencyTest::testConcurrentWritersDoNotFail`).
- The storage services, public, all built at runtime when first fetched: `Idno\Storage\RecordStore`
  (built by `Idno\Legacy\LegacyRecordStoreFactory`: a `SettingsRecordStore`, which serves the
  collection `config` from `idno_settings`, over a `JsonRecordStore`, which serves every other
  collection from its `idno_<collection>` table, both on the `database_connection` service with
  the dialect `DialectFactory` builds (the one mapping from the `database` setting to a dialect:
  `MySqlDialect` for a MySQL or MariaDB site, `SqliteDialect` for an SQLite site),
  `Idno\Legacy\LegacyRecordDefaults` (what the old backend's `saveRecord()` filled in), the
  container's `TypeMap` (`AttributeTypeMap`, the entities' aliases) and `SchemaCatalog` (public,
  shared with `IndexedFields`, which forgets it when it creates an index), the legacy quote
  normaliser, and the site's `boolean_search` / `bypass_fulltext_search`, read from the legacy config
  each time a search condition is built, as the legacy backend did (`JsonRecordStore` takes each as
  a bool or a closure); on a MongoDB or `other` site it throws a `\LogicException` without touching
  the connection or the catalog),
  `Idno\Storage\AccessContext` (`Idno\Legacy\LegacyAccessContext`: the legacy session's user (`currentUserId()`, the record id),
  admin status and read groups, and the `db()` service's ignore-access flag, read at each call;
  with no session object it is anonymous with read groups `['PUBLIC']`) and
  `Idno\Storage\EntityRepository` (autowired from those two and the logger). Like the logger, they
  need the legacy application: do not fetch them in a `bootLegacy: false` kernel or while the kernel
  boots (nothing does; the container compiles and the kernel boots on every database, a
  MongoDB one included). On an SQL site `Idno::site()->db()`, and so every legacy `Entity::get*()` finder, uses
  them (next bullet).
- The `db()` service (`Idno::site()->db()`, `Idno\Core\DataConcierge`), built by
  `LegacyServiceFactory::db()`: on a site whose
  `database` names a loadable backend class (a class a plugin supplies, in `Idno\Data\` or fully
  qualified), that class (`componentFactory()`, as before); on a MySQL
  (`mysql`, `beanstalk-mysql`, or a name that is no loadable class) or SQLite site
  `Idno\Legacy\RepositoryDataConcierge`, the adapter that serves the public API of the old SQL backend
  (since removed: same method names, parameters, defaults, return and failure values, as
  listed in `RepositoryDataConciergeTest::OLD_BACKEND_METHODS`, except `build_where_from_array()`,
  which nothing outside that backend called) from the
  storage layer: records through the `RecordStore` service, `getObjects()`/`countObjects()`/`getObject()`
  through the `EntityRepository` service; `rowToEntity()`, `saveObject()` and `getAnyObject()` are
  `DataConcierge`'s. It holds no SQL and never creates or changes the schema (the upgrade does):
  `getVersions()` is one object, label `schema`, whose value is `SchemaMigrator::latest()` (the
  newest schema migration executed, `'0'` when none; false, written to PHP's error log, when it
  cannot be read); `checkAndUpgradeSchema()` does nothing; `optimize()` (nothing calls it
  on a schedule and no page triggers it: `analyze table` on `idno_entities`,
  `idno_reader`, `idno_site`, `idno_settings` and `idno_sessions` on MySQL and MariaDB, which
  refreshes the index statistics without rebuilding the table or blocking writes (observed on both),
  never `optimize table`, which on InnoDB rebuilds the whole table, full-text index and generated
  columns included, and holds up writes meanwhile; `pragma optimize` on SQLite; false, as before;
  the statements are pinned by `Tests/Unit/Legacy/LegacySqlMaintenanceTest`), `exportRecords()` (a
  page of a collection's table as `insert into idno_<collection> (...) values (...);` lines,
  `config` from `idno_settings`, its own columns only, never a generated `ix_` column; '' past the
  end; false, logged, for a name that is no collection; such an export cannot be loaded into a 1.x
  database) and the connection check of `reconnectIfNeeded()` are in
  `Idno\Legacy\LegacySqlMaintenance`, all on the shared connection. `getClient()` is the native PDO
  of the `database_connection` service (asked of the connection on each call, never a kept copy: a
  `Pdo\Mysql` on MySQL, a `Pdo\Sqlite` on SQLite), and on MySQL and MariaDB `handleSession()` installs the same
  `PdoSessionHandler` with the same options on that PDO, on the table `idno_sessions` (an advisory
  lock per session), so a request opens ONE database connection. On SQLite it installs NOTHING and
  `sessionHandler()` throws a `\LogicException`: PdoSessionHandler refuses advisory locks there, and an
  unlocked handler lets parallel requests of one session overwrite each other, so an SQLite site's
  sessions are PHP files, which PHP locks (`Idno\Core\Session` falls back to them, whatever
  `sessions_database` and `sessions_storage` say; `idno_sessions` is unused on SQLite). The old
  backend's `session` table is not read: users log in again after the upgrade (on SQLite, once more,
  when a development site's sessions moved from rows to files). `/_test/session`
  (`Tests/Fixtures/SessionProbeController`, test environment only) answers `{"module": ...}`:
  `files` on SQLite, `user` on MySQL and MariaDB, pinned by
  `RepositoryDataConciergeTest::testAnSqliteSiteInstallsNoSessionHandler`.
  `handleSession()` installs the handler through `Idno\Security\NativeSession::useHandler()` (see "Security architecture" (docs/agents/security.md)), the instance `Idno\Core\Session` uses.
  `handleSession()` returns null, as the old backend's did, so `Idno\Core\Session` goes on to its
  `sessions_storage` step even when `sessions_database` (on by default) installed the handler.
  The old SQL backend classes (`Idno\Data\MySQL`, `Idno\Data\AbstractSQL`) have been removed.
  A site whose `sessions_storage` setting names `Idno\Data\MySQL` (in any case, with or without a
  leading backslash, as PHP matched the class name; it used to build a second connection whose
  handler replaced the adapter's) keeps its database sessions: `Idno\Core\Session` calls the
  adapter's `handleSession()` instead, so the same `idno_sessions` table and handler are used on the
  shared connection, with `sessions_database` on or off (pinned in
  `RepositoryDataConciergeTest::testASessionsStorageSettingNamingTheOldBackendKeepsDatabaseSessions`).
  Any other `sessions_storage` value behaves as before.
  `database` values naming the old class (`Idno\Data\MySQL`) or any other name that is no class
  mean MySQL, as they always did. The facts to keep:
  - Construction order: `Idno::init()` fetches `db()` early, before the logger, the session and the
    language exist. The adapter's constructor connects (as `MySQL::init()` did, at the same point
    of boot; it creates and changes no table); the record store, the repository and the logger are
    service closures fetched at first use (the store when the config is loaded, the repository when
    the first entity query runs). The legacy services are built in the same order as before
    (pinned in `RepositoryDataConciergeTest::testLegacyServicesAreBuiltInTheSameOrder`); do not
    give the adapter a collaborator that builds a later legacy service.
  - An unreachable database ends the request as `MySQL::init()` did: the driver's message is written
    to PHP's error log, then a redirect to `forward_on_empty` when it is set, otherwise status 500
    and `statics/db.php` (with the message and the connection string in debug mode); on the console
    the same page on stdout, exit 0 (pinned in `RepositoryDataConciergeTest`).
  - Which failures become a failure value: each method turns into its legacy failure value
    (`false`, `[]`) exactly the failures the old backend's own `try` covered: a failure of the
    database statement (a `Doctrine\DBAL\Exception` or a `\PDOException`, logged as before: the
    driver's PDOException message, as an error, through the site's logger), a search array
    `Criteria::fromLegacyArray()` cannot read (below), and a record `RecordIndex` cannot index
    (`saveRecord()`, below). Everything else PROPAGATES, as it did from the old backend, whose `try`
    held only its statements: an exception from the read-group lookup (the session and its
    `permission:read:ids` event), from hydration (`loadFromArray()`; an `\Error` while constructing or
    loading an entity is still logged and the record skipped, as `rowToEntity()` did), from
    `canRead()`, from an event listener or `RecordDefaults`, a `\LogicException`, a `\TypeError`. Never
    widen a `catch` in the adapter: an "empty" result from a broken listener makes callers act on
    nothing found (`Idno::site_details()` creates a new Site when it finds none). Pinned in
    `RepositoryDataConciergeTest` (`testAFailureThatIsNotTheDatabasesPropagates` and the tests after it).
  - After a lost connection (a worker that outlives `wait_timeout`, a server restart), the next
    query fails (logged, the failure value) and DBAL closes the connection; the query after that runs
    on a new connection, and `getClient()` returns its PDO (pinned on MySQL in
    `testGetClientFollowsTheConnectionAfterItIsLost`). NOT recovered: a PDO a caller kept from an
    earlier `getClient()`, and the session handler, which `handleSession()` built on the PDO of that
    moment (it is not rebuilt). `reconnectIfNeeded()` checks the connection and replaces it at once.
  - Two methods the old backend never had, on `DataConcierge` with a fallback for a backend a plugin supplies: `claimRecord($id, $collection = 'entities')` is `RecordStore::claim()` (true for the one caller that removed the record; a lock wait or deadlock is thrown, as `Idno\Exceptions\DatabaseBusyException`, never answered false; the fallback
    reads and then deletes, which is not exactly-once) and `atomically(callable $work)` runs `$work` in one transaction on the shared connection (undone when it throws, returns false or fails to commit; a savepoint inside another transaction; on SQLite the outermost one takes the write lock first and a lock that cannot be had in time is a `DatabaseBusyException`, and so is a lock wait or deadlock met by a record save inside the step (the container's `JsonRecordStore` is built to throw those there, where it otherwise answers false; `inAtomicStep()` says so); a commit that fails is rolled back on the native connection, because DBAL has already lowered its own count of open transactions; the fallback just runs it).
    Use them where a record may be used once and the use makes something else (an invitation and its account), never to wrap a long request.
  - Otherwise return values are the old backend's, with these deliberate differences, ALL of them
    (pinned in `RepositoryDataConciergeTest` and `EntityQueryContract`):
    - DIFFERENCE (unanswerable queries): a query the old backend sent to MySQL as invalid SQL, or that MySQL rejected for
      its operand, matches nothing, so `countRecords()`/`countObjects()` give 0 where they gave false
      (no caller can tell: `Entity::count()`/`countFromX()` are declared `int`);
    - DIFFERENCE (not logged): queries the store recognises as unanswerable (the rejected queries above, and
      any query or write on a collection that does not exist) are not logged; the old backend logged
      MySQL's error for each. `RecordStore` does not tell the adapter why it found nothing, and its
      interface stays free of logging policy;
    - DIFFERENCE (refused saves): `saveRecord()`/`saveObject()` return the id only when the record was stored. A
      save the database refuses (another record's uuid, on a new record or on a re-save; an `_id`
      longer than the 36 characters of MySQL's `id` column; on MySQL and MariaDB a document nested
      deeper than their JSON functions accept, 100 levels and 31, ...) returns false and stores nothing (an
      update leaves the previous version, and the other record is intact). The old backend returned
      the id of a save it had rolled back when a metadata row failed, so `Entity::save()` reported
      success and fired `saved`/`updated` (and federation) for a record that was not stored; now it
      returns false and fires neither. The old backend on MySQL also overwrote the OTHER record when
      an existing record was re-saved with its uuid; that is refused now on every database;
    - DIFFERENCE (empty `access`/`entity_subtype` conditions): see the `Criteria` merge below;
    - DIFFERENCE (an array that is not an operator map): a field value that is an array must be a map made only
      of the operators `$not`, `$in`, `$lt` and `$gt`, each with an operand it can use: `$in` an array of plain
      values (an empty one matches nothing), `$not` a plain value or a map holding only `$in` (an empty `$in`
      excludes nothing, so it adds no condition), `$lt` and `$gt` a plain value (`0`, `'0'` and `''` are compared
      like any other, never dropped). Anything else (a plain list, an empty array, an unknown operator alone or
      beside known ones, an array where a plain value belongs, `null` as an operand) makes the whole query unreadable, so it
      matches nothing (below). The old backend dropped such a value and ran the rest of the query, so a request
      that sent `code[]=x`, `code[$lt]=` or `code[$not]=0` for a value the code meant as text removed that condition
      from the lookup. The list form of `$or` (a list of conditions) still contributes no alternative. A viewer with
      no read group reads nothing (`EntityRepository`: an empty `$in` of read groups was a dropped condition);
    - DIFFERENCE (unloadable classes): `getObjects()` leaves out a record whose class cannot be loaded instead of
      returning `false` in its place (`getFromX()` already filtered those out; counts still include it);
    - DIFFERENCE (publish-status override): `getObjects()` hides unpublished entities by
      `EntityRepository`'s rule computed from the AccessContext; an entity class overriding
      `isHiddenByPublishStatus()` is no longer consulted (no core or bundled plugin class overrides it);
    - DIFFERENCE (string read group): a string `$readGroups` given to `getObjects()` is one read group;
      the old backend ran it into `foreach` and failed (found nothing);
    - DIFFERENCE (`created`): a record whose `created` is not a timestamp makes `saveRecord()` return
      false and log why (`RecordIndex` cannot index it); the old backend raised a `TypeError`;
    - DIFFERENCE (`getClient()`): it returns a `Pdo\Mysql` on MySQL and a `Pdo\Sqlite` on SQLite
      (subclasses of `PDO`), not a plain `PDO`; and after a lost connection it is the new connection's
      PDO (above), where the old backend's stayed dead until `reconnectIfNeeded()`;
    - DIFFERENCE (lost connection): record queries reconnect by themselves after the one that found
      the connection lost (above); the session handler does not;
    - DIFFERENCE (ignore-access): `getObjects()` reads the ignore-access flag once per call, when it
      builds the query; the old backend read it again for each row (the publish-status check).
    The tables of the schema migrations make these differences too, in what queries match (pinned by
    `RecordStoreContract`, `IndexedFieldsContract`, `SettingsRecordStoreContract` and, through `db()`,
    `RepositoryDataConciergeTest`):
    - DIFFERENCE (order of equal `created`): records with an equal `created` come back newest id first
      (`_id` descending), in pages too; the old backend left their order undefined;
    - DIFFERENCE (whole values): a document field's value is compared whole; the old backend compared
      only its first 255 bytes, so a longer value was found by its first 255 bytes and not by itself;
    - DIFFERENCE (nested values): an element of a list or object that is itself a list or object is
      not queryable; the old backend matched it against its JSON encoding. A field that holds a list
      or an object is still queryable by its scalar values (never its keys), as before;
    - DIFFERENCE (stored, not refused): four-byte characters (emoji) anywhere, and field names over
      64 characters, are stored and queryable; the old backend on MySQL refused such a save;
    - DIFFERENCE (identifier columns): on MySQL and MariaDB every text column of the schema compares
      with `utf8mb4_unicode_520_ci` (`MySqlDialect::COLLATION`), the collation the 1.x schema
      (2026111401) gave document values and the search text: it ignores case and accents, equates
      `ß` with `ss`, ignores trailing spaces, sorts `_` before the letters and gives every emoji a
      weight of its own (two values that differ in an emoji are different). What changed are the
      identifier columns `uuid`, `owner`, `type`, `publish_status` and `id`, which were `utf8`
      (utf8mb3) `general_ci` in 1.x: for example the uuids `…/straße` and `…/strasse` were two
      different values in 1.x and are the same value now (observed on MySQL 8.0 and MariaDB 10.6), so
      the second record is refused as a duplicate uuid. On SQLite text compares with NOCASE: ASCII
      case only (`ÉTÉ` is not `été`, `straße` is not `strasse`, accents and trailing spaces count);
    - DIFFERENCE (field names): a document field in a query is found by its exact name (`colour` does
      not find `Colour`); the old backend matched field names without regard to case;
    - DIFFERENCE (`site` rows): the `site` collection keeps exactly one row per record: `_id` is the
      primary key of every collection's table now. In `site`, whose `_id` was
      not unique in the old schema, a record re-saved with a new uuid keeps its one row (the old
      backend added a second row with the same `_id`), and one re-saved with another record's uuid is
      refused (the old backend overwrote that record's row);
    - DIFFERENCE (collection names): collection names ignore case on every database: a name is
      reduced to lower case, so `ENTITIES` is the collection `entities`; the old backend on MySQL
      (whose table names are case-sensitive on Linux) found no such collection;
    - (a rule of the store, as before) a type name with a leading backslash (`\IdnoPlugins\...`)
      matches nothing: types are compared as stored, never resolved from such a name;
    - DIFFERENCE (`created` literals): `created` is stored as a timestamp, and a datetime literal in
      a query is read in PHP's default time zone at the time of the query; the old backend compared it
      with the text formatted in the time zone of the save. A literal that is not a datetime makes the
      query match nothing on every database (the old backend's MySQL failed the query, which also
      matched nothing);
    - DIFFERENCE (floats): a float is compared as its JSON text: a float still finds itself, but the
      string `'0.3'` no longer finds `0.1 + 0.2` (stored as `0.30000000000000004`); on MySQL 8 (not
      MariaDB) a float that JSON writes in exponent form (`1.0e+25`) is not found by the same float,
      only by MySQL's own text of it (`9.999999999999999e24`);
    - DIFFERENCE (declared indexed fields): a field with a declared index (`#[IndexedField]`) matches
      scalar values only: a record whose field holds a list or an object is not found by a query on it
      (before its index exists it is; results are the same with and without the index only while every
      record holds single values in the field, which is what a declaration promises);
    - DIFFERENCE (`access`): the schema indexes `access` in every collection, so it too matches
      scalar values only (a record whose `access` is a list or an object is found by no query on
      `access`, so listings show it only to admins and with ignore-access), and on MySQL and MariaDB a record whose
      `access` is longer than 255 characters is refused (false), where the old backend stored it and
      compared its first 255 bytes;
    - DIFFERENCE (undeclared fields): a lookup on a document field that is NOT declared is served by
      no index (1.x had the metadata table for every field): it reads the documents of the matching
      types (measured at about 0.7 s per 100,000 entities on MySQL 8), so a field hot code looks up
      should be declared;
    - DIFFERENCE (settings): `config` holds one document (saving another `_id` replaces it), and a
      settings key ending in a space is refused (false, the previous document intact);
    - (unchanged, stated once) a whole float (`1.0`) reads back as the integer `1`, as before.
  - A search array `Criteria::fromLegacyArray()` rejects (an array operand, `'$not' => ['$in' =>
    []]`, a non-array `$in`, a field value that is a plain list, an empty array or has an operator it
    does not know, ...) matches nothing (`getRecords()` false, `getObjects()` `[]`, the counts
    false) and is logged as ONE warning naming the method and the query's shape: keys and operator
    names only, never values, control characters replaced, at most 200 bytes
    (`RepositoryDataConcierge::shape()`).
  - The schema catalog is read with ONE statement per request (`information_schema.columns` of the
    current database; `sqlite_master`), on the same connection: the schema gate reads it first, at
    boot, and the record store reuses it (the container's one `SchemaCatalog`); the old backend's
    `select * from versions` on every connection is gone. The gate adds ONE statement to every
    request on a migrated SQL site, whatever other tables it has (`legacy_` ones included):
    `SchemaMigrator::probe()`, `select version from idno_migrations union all select case when
    completed_at is null then '#incomplete' else '#complete' end from idno_upgrade_progress` (the
    second part only when the progress table exists). Only a database with the three 1.x `entities`
    tables and no complete upgrade on record costs more (the 1.x version is read), and so do the
    closed states that tell the owner to remove tables (the catalog read again once). Pinned by
    `UpgradeEndToEndTest::testTheHomepageStatementsArePinned` (the DBAL statements of a homepage
    request: the catalog, the probe, then the legacy application's, 10 on the fixture site (Idno 2026 draws one lookup fewer than the look it replaced did, the Twig shell one fewer again: the structured data partial no longer looks up an icon of the page's object that it never used, and the Twig entity templates one fewer again: two lookups of an entity by its uuid where there were three), the same
    after a completed upgrade, with its `legacy_` tables deleted, with 1.x tables recreated, with
    another application's `legacy_config`).
  New code never calls `db()`: inject `EntityRepository` (entities) or `RecordStore` (records).
- Querying entities in new code: inject `Idno\Storage\EntityRepository` and query with an
  `EntityQuery` (class names, a `Criteria`, limit, offset, collection, read groups); never call
  `Idno::site()->db()` and never write SQL against the table names. `find()`, `findOneById()`
  and `hydrate()` build legacy entities, so they need the legacy application (without it, hydration
  fails, is logged, and `find()` returns `[]`); only `count()` and the criteria it builds can be
  unit-tested without it, with `Idno\Storage\FixedAccessContext` (constructor-set user, admin flag,
  read groups, ignore-access; not a service) on an `InMemoryRecordStore`
  (`Tests/Unit/Storage/EntityRepositoryCriteriaTest`). The rules it applies are the old backend's
  `getObjects()` / `countObjects()` / `getObject()` (pinned by `EntityQueryContract` against both),
  with the two deliberate differences marked below:
  - types match the stored type exactly: a class matches the rows stored under its alias, its class
    name and the names it had before (`TypeMap::typesFor()`); a name with a leading backslash matches
    nothing, and a class never matches its subclasses; a leading `!` excludes; with one inclusion,
    exclusions are dropped;
  - unless the user is an admin, `access` must be one of the query's `readGroups` or, when it gives
    none, the user's (`PUBLIC`, `SITE` when logged on, the user's record id, their access groups). Access
    goes by the `access` value only: an owner does not find their own entity in a group they are not
    a member of;
  - the `Criteria` is merged OVER those conditions: a top-level condition on `access` or
    `entity_subtype` REPLACES the repository's, so it can widen what a user reads. Pass one only
    when your code has already decided what the user may see. DIFFERENCE (empty conditions): a `$not` of an
    empty `$in` excludes nothing, so it is no
    condition (any other value Criteria cannot use is refused: see the `db()` list above), so the viewer's read groups (or the types) stay; legacy drops the filter entirely;
  - `find()`: with ignore-access on there is no access condition; the page is cut in the database,
    then records whose class does not exist and unpublished entities the user may not see (only owner
    and admins see them) are dropped, so a page can come back short. The publish-status rule is
    computed from the AccessContext. DIFFERENCE (publish-status override): an entity class overriding
    `isHiddenByPublishStatus()` is not consulted, where legacy `getObjects()` consulted it. DIFFERENCE (unloadable classes): legacy `getObjects()` returns `false` in place of a record whose class does
    not exist; `find()` returns entities only;
  - `count()` applies the access condition but NOT the publish-status rule (drafts are counted), does
    NOT honour ignore-access, and counts records whose class does not exist (as `countObjects()`); it
    does honour `readGroups`;
  - `findOneById($id)` is `getObject()` (by record id only): the entity's own `canRead()` decides (it reads the legacy
    session, not the AccessContext, and ignores ignore-access); null where `getObject()` gives false;
  - `save()` / `delete()` only write to the store (`saveObject()` / `deleteRecord()`): events,
    permission checks and side effects stay in `Entity::save()` / `Entity::delete()`.
- What the home page lists is one interface, `Idno\Http\Controller\Home\HomeStream` (a public alias of `Idno\Legacy\LegacyHomeStream`). `Idno\Http\Controller\Home\HomePages`
  (a public service on `HomeStream`, `PageRenderer`, and the logger and the event trigger, which it takes as service closures and fetches only when it logs, so the service is built in a kernel with no legacy application) is the home page: `home($page, root: true)` (which first offers the root to the event `homepage/replace`: see "Replacing the home page" (docs/agents/pages/home-feeds-discovery.md), under "Site pages, routed pages and legacy pages" (docs/agents/routes-and-site-pages.md)) and `content($page, $types)` return its `Response`, and
  `receivesFor($route)` and `receiveWebmention($route, $arguments, $mention)` take a webmention of the site's root (`idno_home`) or a stream under `/content/` (`idno_content`; any other route is refused: HomePages is a `ReceivesWebmentions`, see "Webmention targets" (docs/agents/pages/webmention-and-websub.md)). `HomepageController` calls them, and so does the deprecated `Idno\Pages\Homepage` (and so a page that
  extends it): one implementation, which is also the feeds', the search's and the tags'. The stream holds what the legacy
  `Homepage::getContent()` asked the site, moved unchanged, so the database statements (and their order), the events and the template variables are what they
  were: `siteHasUsers()` (`User::get()`), `singleUserOwner()` (the one administrator of a `single_user` site, else null, with the warning logged when there is not
  exactly one), `isSingleUser()`, `firstAdministrator()` (`User::getOne(['admin' => true])`: what a webmention of the root is passed on to, which does not insist on
  exactly one), `types($friendly, $query, $requested)` (the friendly path's
  types, each part a category title or alias naming every class its content type lists (`ContentType::categoryTitleToClasses()`: `statusupdates` and `replies` are status updates, stored replies among them), `all` for every one (a name that no type has in the reader's language is looked up in a map of every type's names in every language, built from all the catalogues once and then kept in the cache pool under a key made of the types, their names and the catalogue files: `ContentType::namesInEveryLanguage()`, `Language::catalogueFingerprint()`; measured on the rig, an unknown `/content/<name>/` cost about 21 to 37 ms and 2 MB when it built the map and about 1 ms and 0.1 MB when it read it back); without a path and without a query the home page's types, `Config::getHomepageContentTypes()`: every registered type unless a listener of `homepage/types` narrows them (see "Which content types the home page lists" (docs/agents/pages/admin-pages.md)); without a path and with a query the request's `types` that are registered content types (any other class is dropped);
  empty, or naming only unregistered classes, is every registered content type; the friendly names come back as `array_filter()` left them, keys kept, because the page prints them as `content`),
  `page($types, $query, $offset)` (published posts only, by the viewer's read groups: `Entity::countFromX()` then `getFromX()` with `items_per_page`; `items` is
  what the finder returned, false included), `creatableTypes()` (the logged-in member's content types, each with `editUrl` set; false for a visitor), `titles()`,
  `siteAddress()` (the configured `url` as written: where the search page sends a query), `lastModified($timestamp)` (the page's `Last-Modified`, from its first item's `updated`, asked for with `PageContext::addHeader()`) 
  (a webmention to the home page of a single-user site is the profile's: `HomePages` hands it to the profile's receiver, `ProfileController::receiveWebmention()`, found among the services tagged `idno.webmention_receiver`). `$query` is `string|array|null` because a
  request can carry `q[]`, which the stores read as a query that matches nothing. `HomePages::serve()` (the one flow of the home page, the feed and the tag page) is the flow `Homepage::getContent()` had: on a site with no user
  every one of them answers the installation's "being set up" page (`InstallPage::pending()`: 503, `Retry-After: 300`, a Content-Security-Policy with a nonce of its own,
  and `no-store` asked with `PageContext::setCaching()`; nothing drawn in the shell), the single-user owner is set as the page's owner when it has none, then the types, the page, the
  creatable types and the titles are asked in that order, `Last-Modified` is the first item's, the body `pages/home` is drawn with `items`, `contentTypes`,
  `offset`, `count`, `subject` and `content`, and the shell with `title`, `description`, `content` and `body`. It reads `q`, `offset` and `types` through
  `PageContext::input()`. A new code path takes `HomeStream` by constructor injection; it is a legacy-backed service (it needs the legacy application) until the
  listing moves to `EntityRepository`. `Tests/Unit/Http/Controller/HomePagesTest` pins the flow on doubles; `Tests/Kernel/LegacyHomeStreamBehaviourTest` pins what the stream gives on a
  seeded site with private posts and a draft (each friendly path with and without a search; the pages of each viewer, visitor, member and administrator, at three offsets,
  without a search and with one that matches nothing (what a search matches is the database's); requested types with and without a search; drafts and private posts; titles; creatable types), and runs it on an empty site, a single-user
  site and a single-user site with no administrator.
- The legacy services (`db`, `config`, `template`, `session`, `events`, `queue`, ...) are
  public container services built at runtime, when first fetched, by
  `Idno\Legacy\LegacyServiceFactory` (one method per `Idno::site()` accessor). `Idno::init()`
  fetches them in its original order, so `Idno::site()->db()` and
  `$container->get(\Idno\Core\DataConcierge::class)` are the same object.
- **One event path.** The legacy event dispatcher (`Idno::site()->events()`, `Idno\Core\EventDispatcher`) dispatches on the
  kernel's own Symfony dispatcher, not a private one: `LegacyServiceFactory::events()` gives it `debug.event_dispatcher.inner` in
  debug mode (the kernel's `event_dispatcher` is then Symfony's `TraceableEventDispatcher`, which decorates that object) and
  `event_dispatcher` otherwise. The container's listeners (`#[AsEventListener]`, `kernel.event_listener` tags, subscribers) are
  added to that object by `RegisterListenersPass` (through the tracer, which hands them on), so a legacy `addListener()` listener
  and a container listener of a legacy event name are in one list, under the same name, and run by priority (higher first). At
  one priority the container's listeners run first (they were added when the container built the dispatcher; among them core's,
  then plugins' in the order of the plugins' names), then the legacy ones in the order `addListener()` was called. Legacy events
  never go through the tracer: tracing them kept tens of megabytes and made each event many times slower (debug mode is how the
  tests and many development sites run); the kernel's own events still go through it. `Idno\Core\EventDispatcher` constructed
  without an argument (tests) has a dispatcher of its own, as before. `addListener()`'s check that keeps a listener
  added under both names of a renamed event once compares with the listeners it added itself, never `getListeners()`, which on the
  shared object would build every container listener of the event. Because the legacy events share the object with the kernel's,
  no legacy event may have the name of an event a Symfony component dispatches: `Tests/Unit/Kernel/LegacyEventNamesTest` is the guard
  (it reads the names, string literals and class constants, given to `triggerEvent()` and `addListener()` in the working copy's
  `Idno/`, `IdnoPlugins/`, `ConsolePlugins/`, `Themes/` and `templates/`, untracked plugins included).
  `Event::forward()` and the redirect it made in `triggerEvent()` are gone. Pinned by `Tests/Kernel/EventBridgeTest` (the order,
  the response, a renamed event, the tracer) and `Tests/Core/WebSubCompatibilityTest`.
- **Renamed events.** `Idno\Kernel\RenamedEvents::NAMES` (earlier name => name now; `EventDispatcher::RENAMED` is the same list)
  holds the events that were renamed. `addListener()`, `removeListener()` and `triggerEvent()` use the name of today for either;
  `Idno\Kernel\Compiler\PluginListenerPass` gives a container listener tag (and a subscriber) of an earlier name the name of today,
  and keeps one method listening under both names once.
- New code should have services injected rather than calling `Idno::site()`.
- The site's HTTP clients (`symfony/http-client`; FrameworkBundle's own `http_client` is switched off in
  `config/packages/framework.php`, so there is exactly one set). Two public services, built at runtime
  when first fetched, from the boot configuration through `Idno\Http\Client\HttpClientFactory`, so
  no configuration value is compiled into the container (pinned by
  `Tests/Kernel/HttpClientServicesTest`); neither needs the legacy application:
  - `idno.http_client`, autowired as `Symfony\Contracts\HttpClient\HttpClientInterface`: for every
    request to a URL the site chose itself (the site's own configuration, a fixed API).
  - `idno.http_client.remote`, autowired as an argument named `$remoteClient` of that type: for every
    request to a URL a REMOTE PARTY supplied (a webmention source, an ActivityPub actor or inbox, a
    Micropub media URL, a feed or page a user typed). It is the site client in `NoPrivateNetworkHttpClient`,
    which refuses a host that resolves to a loopback, private, link-local or reserved address, on the
    first request and on every redirect hop (a `TransportException`). Do not use the site client for
    such a URL, and do not add a second SSRF check by hand around it. It is NOT a shared service: each
    fetch builds a new one over the shared site client (in the test container too), because the
    decorator keeps a DNS cache, and pins curl to the address it cached, for its whole life, which in a
    queue worker would be until the worker restarts. Fetch it at each use (`Webservice` and
    `ATProtoClient` do); do not keep it in a property.
  - The boot-configuration setting `http_allow_private` (a list, `http_allow_private[] = "192.168.1.0/24"`
    in `config.ini`, or one comma-separated string in `IDNO_HTTP_ALLOW_PRIVATE`; never read from the
    stored settings: `Idno\Core\Config` drops it) names the IP addresses and CIDR ranges (IPv4 or IPv6)
    the remote client may connect to although they are private, or is the single entry `*`, which
    makes `HttpClientFactory::createRemote()` return the site client itself: nothing is refused. It is
    the remedy for intranet, single-user, split-horizon-DNS and development installs that lose
    webmentions to their own posts, feeds, sharing and hub discovery under the refusal. It is built on
    `NoPrivateNetworkHttpClient`'s own allow-list argument (an address that is private is let through
    when it is in the list; a public one never needs it). An entry that is not an IP address, a CIDR
    range or `*` makes the boot throw a `\LogicException` naming the setting and the entry
    (`HttpClientFactory::assertBootConfig()`, called by `Kernel::boot()` beside `TrustedProxies::apply()`; a mistyped list never
    silently allows or refuses, and does not fail every later request instead); a prefix length of 0
    (`0.0.0.0/0`, `::/0`, each of which opens every private address of its family) is refused the same way,
    the message saying to use `*`, which is the one way to switch the refusal off. A proxy is recognised
    from `proxy_string` or, when that is empty, from the environment variables the HTTP client itself reads
    when it is given no `proxy` option (Symfony's `HttpClientTrait::getProxyUrl()`: the http proxy is
    `http_proxy`, else `HTTP_PROXY` on the CLI only, else `all_proxy`, else `ALL_PROXY`; the https proxy is
    `https_proxy`, else `HTTPS_PROXY`, else the http one; a variable that is set but empty is the proxy and
    hides the later ones; curl itself reads none, the client always sets `CURLOPT_PROXY`), both schemes,
    since the remote client fetches both (`HttpClientFactory::proxyAddressesFromEnvironment()` is pure, on
    an array; `createRemote()` takes the environment as its fourth argument, `$_SERVER` when null, so tests
    pass arrays; `no_proxy` needs no handling: an exempt host connects directly and reports its own
    address). Idno still passes a `proxy` option only when `proxy_string` is set, and `proxy_string` wins:
    the environment is then not consulted. The proxy's own addresses (its host if an IP address, else what
    it resolves to when the client is built; nothing when it does not resolve or cannot be read) are not
    refused as the address the client connected to:
    curl's connection is to the proxy, whose address the refusal's after-connect check (`primary_ip`)
    would otherwise block, so every remote request of a site behind a proxy would fail. That is done
    by `Idno\Http\Client\ProxyAddressMask`, a decorator under the refusal that hides a reported
    `primary_ip` equal to a proxy address, and NOT by the allow-list, which would also let a target at
    the proxy's address through (a proxy on `127.0.0.1` would admit `http://127.0.0.1/`). The TARGET's
    addresses are still checked before each request where the server can resolve them (a hostname the
    server cannot resolve is refused). Behind an HTTP proxy or a `socks5h` proxy the PROXY resolves the
    target's name for the real connection, so the server's own lookup is only a pre-check: the protection
    against a name that resolves differently for the proxy (DNS rebinding) does not apply there, and
    anything the proxy can reach, including services on the proxy host's own loopback, can be reached
    through a hostname; enforce egress rules at the proxy, and use `*` if the server cannot resolve
    external names at all. With a `socks5` proxy (names resolved by the server) or no proxy, the address
    checked is the address connected to. The unit tier never resolves a name: a test that makes a request
    to a hostname through the real private-network client gives it a `resolve` option. `createRemote($client, $config)` takes the boot configuration's values (as
    `create()` does; `remoteFromBootConfig()` is the container's factory); `options()` stays pure and
    ignores the setting.
  - Both send `User-Agent: Idno https://idno.co` and `Accept-Encoding: identity` (no compression: the
    client decodes a compressed body a chunk at a time, and a few kilobytes of gzip decode to megabytes in
    one chunk, which `BoundedBody` cannot bound: measured at 17 MB of PHP memory for a 40 MB body with the
    limit at 1 MB; naming an encoding also stops it decoding a body a server compresses anyway; pinned by
    `Tests/Characterisation/WebserviceCompressionTest` on `/_test/gzip`; the old client asked for none
    either), fail after `HttpClientFactory::IDLE_TIMEOUT` (10 s)
    without receiving anything or `MAX_DURATION` (60 s) in all, follow at most `MAX_REDIRECTS` (5), and
    verify certificates unless the boot configuration's `disable_ssl_verify` is set. `proxy_string`,
    `proxy_type` and `disable_ssl_verify` are read from the BOOT configuration only (`Idno\Core\Config`
    drops them from the stored settings): a `proxy_string` without a scheme gets one from `proxy_type`
    (`socks4://`, `socks5://`, `socks5h://` for `socks5-hostname`, else `http://`). The transport is
    curl when the extension is loaded (`HttpClient::create()`). `HttpClientFactory::options()` is the
    pure mapping, unit-tested with arrays.
  - A third client talks to the file store's object storage service (`HttpClientFactory::createForStorage()`, see "The file store" in docs/agents/storage.md): the same proxy and certificate settings, so `disable_ssl_verify` also turns certificate checking off for the storage traffic (signed requests and file bytes); no total-time limit, a 60 s idle timeout, a 3 s connect bound, no redirects; the retry of a request that never reached the service is for writes only. Its address is the administrator's, so it is neither the remote client nor refused private addresses. The SDK's own lookup of a server role's credentials (no `aws_key`) uses a plain client, not this one.
  - `Idno\Http\Client\BoundedBody::read($client, $response, $limit)` streams a body and cuts it at
    `$limit` bytes, cancelling the response once the limit is passed, whether or not the server declared
    a length; never more than one chunk beyond the limit is in memory.
  - In the test environment (`config/services_test.php`) both clients are wrapped in
    `Tests\Fixtures\LocalOnlyHttpClient`: a request goes out only to the site's own origin (host and
    port of the boot configuration's `url`, compared without the scheme; `localhost` and `127.0.0.1` are
    different hosts) or to a `host:port` listed in the environment variable `IDNO_TEST_HTTP_ALLOW`
    (comma-separated, read from the process's `$_SERVER` at each request, so it reaches the PHPUnit process and
    the subprocess servers a test starts, not the rig's web server); any other host throws a
    `TransportException` `No network in tests: <host>` (the host alone). The site's own server under the name `localhost` (same port) is admitted too and stands for ANOTHER site: the site sends its own pages no webmention, so a test that needs a linked page elsewhere names it so (`PrivateSiteTestCase::otherSiteUrl()`). So no test makes a real
    outbound request, and a test that needs another origin lists it. The wrapper adds
    `X-Idno-Test-Client: site` or `remote` to each request, and follows redirects itself (the inner client is sent `max_redirects` 0), checking every hop, so a redirect from an allowed origin to any other host is refused, so `/_test/echo` or a sink shows which client
    sent it. Only in the test wiring, the remote client's private-network refusal exempts the site's own
    origin (the rig's routes, on a loopback address, stand in for remote servers); an origin that only
    `IDNO_TEST_HTTP_ALLOW` lists still meets the refusal. The site's origin is the boot configuration's
    `url` in every process: the rig's web server and the PHPUnit process (`config.ini`: `http://127.0.0.1:8089/`),
    CI's servers and tests (`http://localhost/`), the console (the same `config.ini`), and a subprocess
    server a test starts on another port (its `IDNO_URL`). Neither the wrapper nor the exemption exists
    outside the test container: both are in `Tests/` and wired only in `config/services_test.php`.
    A test that needs the site to fetch a PAGE from a remote party (a webmention's source) with the real checks in front of the fetch stores the page with
    `PUT /_test/remote/<name>` (`Tests\Fixtures\RemoteDocumentController`; `?status=` and `?type=`; `GET /_test/remote-fetched` lists, and forgets, the names
    fetched) and names it `http://93.184.216.34/<name>`: a public address, which `UrlValidator::isSafeUrl()` accepts with no lookup, that
    `LocalOnlyHttpClient` answers from that route when the site's environment has `IDNO_TEST_REMOTE_STAND_IN=93.184.216.34:80` (a stand-in for another
    server: the request goes to the same path under `/_test/remote` of the site's own origin; read at each request like `IDNO_TEST_HTTP_ALLOW`).
    The recordings of the webmention endpoint (`Tests/Characterisation/WebmentionAnswersTest`) are made so. A stand-in fetch is answered by the SITE's client (the address is rewritten
    to the site's own origin, which the remote client's refusal exempts in the test wiring), so these tests prove the checks in front of the fetch, the parser and the page the mention
    is aimed at, and NOT the private-network refusal of the remote client: that is `RemoteFetchCallSitesTest`, `RemoteFetchRefusalTest` and `RemoteFetchTest`. The directory the
    stand-in writes in is mode 0700.
  - A plugin's test that needs a remote server to answer (the ActivityPub inbox fetching a sender's actor
    document for its key) installs mock clients with `Webservice::useClient()` and records what they were
    sent: `IdnoPlugins/ActivityPub/Tests/ServesTestActor` is the trait the inbox signature tests use. Tests
    that post to the rig itself from outside the site (a logged-in browser with a cookie file, a multipart
    upload) may use PHP's curl functions directly, as `InboxRequestTest` and `MicropubEndpointAuthTest` do.
- `Idno\Core\Webservice` (the legacy static client, ~40 call sites) sends its requests through those
  clients; no `curl_*` call is left in it. New code injects `HttpClientInterface` (`$remoteClient` for a
  URL a remote party supplied) instead of calling it. Pinned by `Tests/Kernel/WebserviceAdapterTest`
  (a `MockHttpClient` given through `Webservice::useClient()`) and, against the real routes,
  `Tests/Characterisation/WebserviceWireTest` and `OutboundFlowsTest`. What it does:
  - Every public static method keeps its name, parameters and defaults, and `send()` and its wrappers
    return `['header', 'content', 'response', 'effective_url', 'error']`. `safeSend($verb, $endpoint,
    $params = null, ?array $headers = null)` is `send()` on `idno.http_client.remote`, and `safeFileGetContents($url)` is `file_get_contents()` on
    it (the body, or false). `safeSendWithoutRedirects()` is `safeSend()` that follows no redirect: a redirect is the failed result (its status, a non-empty `error`), for a body that must reach the address it was sent to and no other (a WebSub subscription's `hub.secret`). The clients are
    fetched from the container at each call, never kept; `Webservice::useClient($client, $remote = null)`
    replaces them (a test's) and `useClient(null)` restores the container's. `webservice_exec()` and
    the cookie jar (the `cookie_jar` setting) are gone. `WebserviceFile::getCurlParameters()` still
    returns a `CURLFile`; `getDataPart()` is what the adapter uses.
  - `send()` never throws for a transport failure (a refused connection, a timeout, a certificate that
    does not verify, a host the remote client refuses): the result has `response` 0, empty `header` and
    `content`, `effective_url` the URL that was being requested and the failure's message in `error`;
    one error line is logged (`Webservice request failed: <reason>: <scheme>://<host><path>`: no query,
    no credentials, control characters replaced, each part at most 200 bytes, never a header or a body).
    `error` is empty when a response was received and kept whole; a response refused or cut for its size has its
    status AND a non-empty `error`. The log line holds a fixed reason or the exception's class, never its message
    (which can quote the address), and the URL as scheme, host and path (`[unparseable address]` if it has none).
    `$result['error']` is read only as a flag (empty or not) in the repository, by
    `file_get_contents()` and `safeFileGetContents()`; it is never logged or shown.
  - A request's URL is sent to the client with every byte outside ASCII percent-encoded after the authority (path,
    query, fragment: `wireUrl()`), because the client's own `parse_url()` would turn some of those bytes into an
    underscore. The scheme and the authority (user information, host, port) are left exactly as given, so an
    internationalised host (`bücher.example`) is turned into punycode by the client, never percent-encoded.
  - Redirects are followed BY THE ADAPTER, one request per hop, each sent with `max_redirects` 0, so
    that `header` holds the header block of every hop in order, `effective_url` is the last URL, and the
    remote client checks every hop's address. Five are followed; a sixth is the failed result with the
    sixth response's status and URL, a non-empty `error` and empty `header` and `content`. On 301, 302
    and 303 a POST becomes a GET with no body and no Content-Type of its own, and a PUT or DELETE keeps
    its method and the caller's Content-Type but sends no body; on 307 and 308 the same method, body and
    Content-Type are sent again. `Authorization`, `Cookie`, `Signature`, `X-Idno-Service-Signature` and
    `DPoP` headers are not sent to another origin.
    No Referer is sent on a redirect. `file_get_contents_ex()` is `get()`; after too many redirects it
    returns the failed result and `file_get_contents()` returns false (neither throws).
  - Size limit: `webservice_max_download` (default 10 MB, read from the legacy config at call time). A
    response that DECLARES a `Content-Length` over it is refused without reading the body (`response` is
    its status, `error` non-empty, `header` and `content` empty; a HEAD is never refused for its declared
    length, which describes a body it does not send, so a large file can be probed); a body with no declared
    length is read through `BoundedBody` and cut at the limit, with `error` non-empty and the cut `content`.
    Time limits and certificate verification come from the client, not per request.
  - Headers: a string key is a header name (`['Content-Type' => 'x']` is sent as `Content-Type: x`; it
    used to be dropped), an integer key is a full `Name: value` line, a line with no colon, and a header
    with an empty value (`Expect:`), are not sent. The `webservice:headers` event is asked as before and
    its headers merged after the caller's. A caller's Content-Type is used for every verb. With none of
    its own: POST is `application/x-www-form-urlencoded` for a string; PUT and DELETE claim a bare
    `multipart/form-data` when the request had no headers at all, else form-encoded; an array body is
    `multipart/form-data` with a boundary (`symfony/mime`'s `FormDataPart`; a `WebserviceFile` is a
    `DataPart`; nested arrays are `a[b]` fields). `put()` of an array sends only that body, `delete()`
    of an array sends the parameters in the query AND as a multipart body, `get()` and `head()` put them
    in the query. A body is built in memory (an upload is as large in memory as the file).
  - `getLastRequest()` is the request line and headers Idno sent for the last request, rebuilt (not curl's
    byte-exact copy), with the values of `Authorization`, `Proxy-Authorization`, `Cookie` and `Signature`
    replaced by `[redacted]`; `getLastResponse()` is the last body.
  - In the test environment the PHPUnit process and the rig's web server cannot reach a foreign host
    through `Webservice` (the clients are wrapped in `LocalOnlyHttpClient`): the ping to a hub (a site has none
    unless its owner sets the `hub` setting) after a publish is refused inside the site and logged. A test that needs
    another origin lists it in `IDNO_TEST_HTTP_ALLOW`.
- `IdnoPlugins\Atmosphere\ATProtoClient` (the AT Protocol OAuth and XRPC client; tests in
  `IdnoPlugins/Atmosphere/Tests/ATProtoClientTest.php` on a `MockHttpClient`) uses the HTTP client
  directly, not `Webservice`, because it needs exact control of methods, headers (DPoP proofs, `Authorization:
  DPoP ...`), raw bodies and response headers (`DPoP-Nonce`). It uses `idno.http_client.remote` for every
  request, fetched from the container at each request: the URLs it requests are `https://<handle>/.well-known/atproto-did`
  (member input), `https://plc.directory/<did>` and `https://<did:web domain>/.well-known/did.json` (a DID from
  DNS or from a remote document), `<pds>/.well-known/oauth-protected-resource` and `<pds>/xrpc/<method>`
  (the PDS a DID document names), `<issuer>/.well-known/oauth-authorization-server` and the pushed
  authorization request and token endpoints (from the metadata a remote server returned). Tests give it a
  client with `ATProtoClient::useClient()` and a DNS TXT lookup with `useTxtResolver()`; the public methods
  and the constructor are unchanged. Every request has a 30-second total limit (shorter than the client's
  60), a GET follows `HttpClientFactory::MAX_REDIRECTS` redirects and a POST none (a redirected POST is its
  3xx response, as it was under curl), and a response is read through `BoundedBody` up to 1 MiB and cut
  there (a cut document does not parse: the call fails as it does for any unparseable one). A GET that fails
  is `null` to the callers that tolerate it (identity and discovery methods throw a `\RuntimeException`);
  a request that fails in `authenticatedRequest()` (`xrpcGet()`) throws `\RuntimeException('HTTP GET failed:
  <scheme>://<host><path>')`, so `documentExists()` is false on a transport failure (the curl version ended
  in a `\TypeError` that no catch in the plugin handled). A POST that fails throws `\RuntimeException('HTTP
  POST failed: ...')`. Exception messages, which the plugin's pages and `Main.php` log and show, never hold a
  response body: an error document's `error_description`, `message` or `error` (control characters replaced,
  at most 200 bytes), else `HTTP <status>`; URLs in them are reduced to scheme, host and path. The class logs
  nothing itself.
- The compiled container lives in `<cache base>/<env>/<build>-<key>` (cache base:
  `IDNO_CACHE_DIR`, else `var/cache`, else a private per-project temp dir; build number from
  `version.idno`). The key (`Kernel::getCacheDir()`) hashes the code fingerprint together with
  the project directory's real path, because the compiled container holds that absolute path
  (it reads that install's `config.ini`): two installs sharing one `IDNO_CACHE_DIR` never share
  a container, even with identical files. The fingerprint itself
  (`Idno\Kernel\CodeFingerprint`) does not depend on where the project is. The container is
  rebuilt automatically when any of these change: `version.idno`, `Idno/Kernel.php`, any PHP file under
  `config/` (recursively, except the generated `reference.php`), any PHP file under the
  directories in `CodeFingerprint::SERVICE_DIRECTORIES`, the installed packages, the list of installed plugins, or any PHP
  file under an installed plugin's `Http/`, `Console/` or `Service/` (see "Plugin services" below). When you
  add a directory that the container scans for services OR that `config/routes.php` imports
  attribute routes from, add it to `CodeFingerprint::SERVICE_DIRECTORIES`. In debug mode the
  route cache is also revalidated against its source files on each request. Deleting
  everything under `var/cache/` is always safe. Known limits:
  - detection uses file path, size and modification time, not contents, so an edit that
    keeps both (same size within the same second, or a deploy that normalises mtimes) is
    not detected;
  - a class in a scanned directory that extends or uses a class, interface or trait OUTSIDE
    the scanned directories is not rebuilt when only that outside file changes, so new code
    in scanned directories should not inherit constructor signatures from legacy classes;
  - the fingerprint is computed from the files on disk, but the code that compiles the
    container comes from opcache. On a server with `opcache.validate_timestamps=0` a request
    between replacing the files and restarting PHP can compile old definitions into the new
    fingerprint's directory, which is then never revalidated. Restart PHP (or reset opcache)
    immediately after replacing files, and if the site reports a container error after a
    deploy, delete everything under `var/cache/` (see `docs/install/upgrade.md`).

  If in doubt, delete `var/cache/`.
- **Plugin services.** Every class under an installed plugin's `Http/`, `Console/` and
  `Service/` folders (`InstalledPlugins::SERVICE_DIRECTORIES`) is an autowired, autoconfigured service of the container, tagged
  `idno.plugin` with the plugin's name (`config/services.php`, after core's scan). Nothing else in a plugin is reflected: `Main.php`,
  entity classes, `Pages/`, `templates/` and the rest stay legacy code, loaded by the legacy loader. A class there that is not a
  service (a value object) is harmless while nothing uses it: Symfony removes an unused service, as it does in core.
  - **Which plugins.** `Idno\Kernel\InstalledPlugins::discover()` is the one list of the plugins on disk (installed, not enabled):
    a folder with a `Main.php`, named `[A-Za-z][A-Za-z0-9]*`, from the checkout's `IdnoPlugins/`, then the `IdnoPlugins/` of the
    server's `external_plugin_path` for names the checkout lacks, then the server's `directloadplugins` (`Name => folder`) for names
    neither has. Both settings are read from the boot configuration only (`BootConfig`), so the installer and upgrade kernels, which
    have no database, discover the same list, and nothing is read from the stored settings while the container is built. The legacy
    loader (`Idno\Core\Plugins::init()`) uses the same order and name rule: a direct-load folder never replaces a plugin the checkout
    or `external_plugin_path` has. `InstalledPlugins::consolePlugins()` lists `ConsolePlugins/<Name>/`. Building the container loads
    the `Http/`, `Console/` and `Service/` classes of EVERY installed plugin, enabled or not.
  - **Autoloading.** Composer maps `IdnoPlugins\` to the checkout only, and is asked first. `Idno\Kernel\PluginAutoloader::register()`,
    called at the start of `Kernel::boot()` (and again, idempotently, by `config/services.php`), maps `IdnoPlugins\<Name>\` to the
    folder of each `external` and `direct` plugin. It never maps a checkout plugin's name. A stray checkout folder
    `IdnoPlugins/<Name>/` without `Main.php` is not a plugin, but Composer still loads a class from it when the file exists there, ahead
    of an external plugin of the same name: do not leave such folders.
  - **The fingerprint.** `Kernel::getCacheDir()` passes the installed plugins to `CodeFingerprint::compute()`, which adds their
    names and origins, their `Main.php` and `plugin.ini`, and the path, size and modification time of every PHP file in their three
    folders (by absolute path for a plugin outside the checkout): adding, removing or editing a plugin's controller rebuilds the
    container on the next request. A change only to a plugin's other classes (`Lib/`, `Entities/`, its own `vendor/`) that a
    service extends or type-hints does not: delete `var/cache/` after such an update.
  - **A broken plugin is left out; the site builds.** The parameter `idno.broken_plugins` (plugin name => a reason written for the
    administrator) names each plugin left out. The guards:
    1. Before a plugin's services are loaded, `Idno\Kernel\PluginCodeCheck` loads every class of the three folders through the
       autoloaders (`class_exists()`, never `require`, so a second container build in one process declares nothing twice) and
       instantiates every attribute on the class, its methods, their parameters and its properties: a parse error, a missing parent
       or interface, a file that declares another class, an exception thrown by the file's own code, or an attribute with a wrong
       argument (which would otherwise fail the build in `AttributeAutoconfigurationPass`), or a `#[Route]` whose route Symfony could not
       compile, alone or joined to its class's prefix (`PluginRouteCheck`: compiling the site's routes would otherwise fail on every page), is a reason, and none of the plugin's
       services are loaded; an attribute whose class does not exist is skipped (nothing instantiates it). A file that failed once
       fails again for the rest of the process.
    2. Errors that stop PHP while a class is loaded cannot be caught: a method that does not match its parent's or its interface's
       declaration, extending a final class, an abstract or interface method left unimplemented, an untyped readonly property, a
       method or class declared twice, any other compile-time error. For these the check keeps a record,
       `<kernel cache dir>/plugin-check/<Name>` (the directory is made group-writable): under an exclusive `flock` it writes the
       attempt and the plugin-relative path of each file before loading it (`1 Http/X.php`), and empties and removes the record when
       the check ends. When PHP stops during the check, `PluginCodeCheck::stopped()` reads `error_get_last()`. It is a shutdown
       function, and on the web `Idno\Legacy\FatalErrorPage` (registered first by `index.php`, and ending the process with `exit`
       after drawing its page) calls it too, since a shutdown function's `exit` stops the ones after it. A fatal error in a file inside
       the plugin's folder marks the record `fatal Http/X.php`; one elsewhere (memory or time running out in core or vendor code)
       removes the record, so a slow or memory-starved build never switches off a working plugin. Memory or time running out inside
       the plugin's own file, and a stop with no fatal error (`exit` or `die` in a plugin's file), leave the record unmarked. A process killed outright (SIGKILL, the OOM killer, an FPM timeout or reload) runs no
       shutdown function and leaves the record unmarked too: the next build checks the plugin once more, writing `2 ...`, and only a
       second stop in a row sets it aside. The request (or command) that stops PHP fails; the next build that finds `fatal` or `2`
       does not load that plugin and names it with the file ("Loading Http/X.php stopped PHP ..."). The plugin is tried again when
       its controllers, services, commands, `Main.php` or `plugin.ini` change (they key the cache directory, so the next build uses a
       new directory with no record), when the cache is cleared, or when the record is deleted; a fix in a file outside those (a
       `Lib/` class a controller extends) needs the cache cleared. Concurrency: a second process that opens the record while a live
       process holds the lock waits for it; when it then gets the lock, it compares the inode of its handle with the file on disk,
       and a record its writer has removed meanwhile makes it start again with a fresh record, so a check still running is never
       counted as a stop. A record this process cannot open for writing (another system user's build wrote it) is read, and honoured
       when it sets the plugin aside; the check then runs without a record. This works with no database and no legacy application, on
       the web and on the console. It does not help when the record directory cannot be created or locked (the check then runs
       without it), on a file system without working `flock` (some network mounts), or for a fatal outside loading the class (a
       class whose methods fail when called fails at that call).
    3. Each plugin's `$services->load()` is inside `try`: what still throws is a reason.
    4. `Idno\Kernel\Compiler\PluginIsolationPass` (`TYPE_BEFORE_REMOVING`, priority 100: after autowiring has recorded its errors on the
       definitions, before Symfony's passes that collect listeners, commands and controllers at 0) marks a plugin broken when one of
       its services that would be used (public, carrying a tag a later pass collects, or needed by another service) has an error
       (`Definition::hasErrors()`: an argument that cannot be autowired, a parent class that does not exist) or needs a service id the
       container does not have (`#[Autowire(service: '...')]` naming a service this site lacks). It removes all of the plugin's
       definitions and the aliases to them and takes its controllers out of the controller-argument map. Symfony's collectors that run
       earlier (`TYPE_BEFORE_OPTIMIZATION`: Twig extensions and runtimes, argument value resolvers, Messenger handlers, locale-aware
       services, ...) have already put the plugin's services into core definitions: method calls that pass a removed service
       (`twig`'s `addExtension()`) are dropped, removed services are taken out of lists, iterators and locators, and a hidden
       definition Symfony generated around one (an id starting with a dot, such as `.debug.value_resolver.*`) is removed with it; a
       method call keeps its other arguments, and a list it passes keeps its other entries (Doctrine's one `setMiddlewares()` call).
       No plugin service decorates another by then: step 4a has left those plugins out before any decoration is applied.
       Then,
       until nothing changes, every other plugin whose services need a removed one is removed too ("Needs X, which could not be
       loaded."). Only a core service that takes a plugin's service directly (a constructor argument, a property, a factory or
       configurator) fails the build, with a message naming the plugin and saying to delete or move its folder.

    4a. `Idno\Kernel\Compiler\PluginContributionsPass` (`TYPE_BEFORE_OPTIMIZATION`, priority 50: after Symfony's autoconfiguration and
       `AutowireAsDecoratorPass` at 100, before every collector, the highest of which is `CachePoolPass` at 32) leaves out a plugin that
       would change the site while it is off. Only routes, listeners, commands and webmention receivers ask the plugin's on-switch;
       anything else Symfony collects is used whether the plugin is enabled or not. A plugin is broken when one of its services decorates
       another (`getDecoratedService()`: `#[AsDecorator]`; a `container.decorator` tag is refused as a tag) or carries a tag outside
       `PluginContributionsPass::ALLOWED_TAGS`. The reason names the decorated service or the tag, and the service. The pass clears
       the decoration of every service of that plugin and takes the refused tags off them, so no collector and no `DecoratorServicePass`
       ever sees them; the isolation pass then removes the plugin as any broken one. Its reasons are `%`-escaped, as `config/services.php`'s
       are (it runs before Symfony resolves the parameters). A webmention receiver of a plugin may be registered only under a page of
       the plugin's own (`IdnoPlugins\<Name>\`), since the site's pages ask for theirs by name whether or not the plugin is on; one under
       a core page's name leaves the plugin out. An alias a plugin's class asks for (`#[AsAlias]`, or an interface only one of its classes
       implements) to an id outside its own namespace would replace the site's service of that id: `config/services.php` undoes it after
       each folder has loaded (`Idno\Kernel\Compiler\PluginAliasGuard`, which also puts back the definition the alias dropped, a core service's or another plugin's, and is run after each folder's load, when the
       loader is told to forget its aliases, as it would set them again with every later `load()`; a pass could not) and leaves the plugin out. The tags, decided against the autoconfiguration of this kernel:

       | Tag | Comes from | Decision |
       |---|---|---|
       | `routing.controller`, `controller.service_arguments` | `#[Route]`, `#[AsController]`, `AbstractController` | allowed: routes are gated (`PluginRouteLoader`, `PluginRouteGate`) |
       | `kernel.event_listener`, `kernel.event_subscriber` | `#[AsEventListener]`, `EventSubscriberInterface` | allowed: `PluginListenerPass` |
       | `console.command`, `console.command.service_arguments` | `#[AsCommand]`, `Command` | allowed: `PluginCommandPass` |
       | `idno.webmention_receiver` | `ReceivesWebmentions` | allowed: asked only for a plugin route whose plugin is on |
       | `twig.extension`, `twig.attribute_extension`, `twig.runtime` | `ExtensionInterface`, `#[AsTwigFunction]`/`Filter`/`Test`, `RuntimeExtensionInterface` | allowed always: a function does nothing until a template calls it (documented for authors) |
       | `kernel.reset`, `container.excluded`, `container.service_subscriber`, `container.service_locator`, `container.reversible`, `container.preload`, `container.no_preload` | `ResetInterface`, enums and the like, `ServiceSubscriberInterface`, ... | allowed always: inert |
       | everything else, among them `controller.argument_value_resolver`, `controller.targeted_value_resolver`, `console.argument_value_resolver`, `security.voter`, `messenger.message_handler`, `messenger.transport_factory`, `monolog.processor`, `monolog.logger`, `kernel.cache_warmer`, `kernel.cache_clearer`, `kernel.locale_aware`, `data_collector`, `twig.loader`, `routing.loader`, `routing.route_loader`, `doctrine.middleware`, `mime.mime_type_guesser`, `config_cache.resource_checker`, `event_dispatcher.dispatcher`, `container.env_var_processor`, `container.env_var_loader`, `container.decorator`, `cache.pool`, the serializer, validator, property-info, form, asset and scheduler tags, and a plugin's own | autoconfiguration, `#[AutoconfigureTag]`, `#[Autoconfigure(tags: ...)]` | refused |

       The bundled plugins carry only `routing.controller`, `controller.service_arguments`, `idno.webmention_receiver` (StaticPages)
       and `twig.extension` (Styles).

    5. A plugin listener Symfony could not register (`#[AsEventListener]` naming a method its class does not have or that is not
       public, a listener with no event whose first parameter declares no class, a `kernel.event_subscriber` that does not implement
       `EventSubscriberInterface` or subscribes a method it does not have) is an error of its service: the isolation pass asks
       `PluginListenerPass::recordErrors()` first, which records it with `Definition::addError()`, and the plugin is left out as for
       any error. Without it Symfony fails the build, or every dispatch of the event, whether the plugin is enabled or not.

    6. A plugin class with `#[AsCommand]` that cannot be a command (it neither extends `Command` nor has an `__invoke()` method, a
       command name or alias is not a valid name or is missing) is an error of its service too:
       the isolation pass asks `PluginCommandPass::recordErrors()`, and the plugin is left out. Without it Symfony's
       `AddConsoleCommandPass` throws and the build, and so every request and command, fails.

    The reasons the isolation pass adds are stored as they are, while those `config/services.php` writes are `%`-escaped (`%%`):
    Symfony resolves the parameters written in the configuration before the pass runs and turns `%%` back into `%`, and does not
    resolve a parameter set after that, so both read the same from the compiled container. Escaping in the pass would show `%%`.

    What none of this catches: a controller action argument of a type no service has (that page fails when called); a collected tag
    whose own validation throws in a later pass; top-level code in a plugin's
    class file that needs a booted site (the container is shared by kernels that boot the legacy application and those that do not, so whichever builds first decides; such a file is marked broken
    when it throws); an `#[AsAlias]` on a plugin's class that names an id the site has already (the loader sets it while it loads
    the plugin, before any pass runs; an alias `config/services.php` sets after the plugins, or a bundle's, still wins); and a change in how Symfony records
    autowiring errors, which `Tests/Kernel/BrokenPluginTest` would show. Pinned
    by `Tests/Unit/Kernel/PluginCodeCheckTest`, `Tests/Unit/Kernel/PluginIsolationPassTest`, `Tests/Kernel/BrokenPluginTest` and
    `Tests/Kernel/PluginServicesTest`.
  - **A plugin's listeners.** `Idno\Kernel\Compiler\PluginListenerPass` (`TYPE_BEFORE_REMOVING`, priority 50: after the isolation
    pass, before `RegisterListenersPass` at 0) takes the `kernel.event_listener` and `kernel.event_subscriber` tags off every
    `idno.plugin` service and registers, for each listener they stand for, an `Idno\Kernel\PluginListener` (a hidden definition
    `.idno.plugin_listener.<service id>.<n>`) with the plugin's name, a lazy closure of the plugin's method (`Closure::fromCallable()`,
    lazy: the plugin's service is built only when called) and the gate (`Idno\Kernel\PluginGate`, its alias resolved: Symfony has
    resolved references to aliases already). `__invoke(object $event, string $name, EventDispatcherInterface $dispatcher)` calls
    through only while `PluginGate::isEnabled()` says the plugin is on, so a plugin that is off, broken, or cannot run yet (the
    installer, the upgrade, a closed schema gate: the gate says no while legacy neither boots nor has booted) hears nothing, on a
    legacy event or a kernel one. A plugin's listener of a kernel event is wrapped the same way, so in debug mode the profiler's
    event tracer shows it as `PluginListener::__invoke`. While the kernel boots the legacy application (`Kernel::legacyBooting()`,
    set around `LegacyBootstrap::boot()`), `LegacyPluginGate` answers for real from the moment the legacy loader has built the
    plugins: `Plugins::init()` hands itself to the site (`Idno::setPlugins()`) just before it triggers `plugins/loaded`. So a plugin
    hears `plugins/loaded`, `user/auth/request` (a plugin that signs a request in) and `upgrade`; before that point the answer is no,
    so a plugin hears nothing of what fires earlier. Most events do not fire there at all; two can, on demand: `language/translation/missing-string`
    (when `lang_debug` is on and a string has no translation) and `file/path/host` (when a file's address is built). A kernel built after another one in the same process (the tests do this; the
    site's entry points build one, and `cache:clear` reboots that one) does not boot the legacy application again: the legacy events
    keep the first kernel's dispatcher and gate, so the plugins' container listeners go quiet if that first kernel is shut down.
    Priorities are the plugin's. Pinned by `Tests/Kernel/PluginListenerGateTest`, `Tests/Unit/Kernel/PluginListenerPassTest`,
    `Tests/Queue/QueuedPluginEventTest` and `Tests/Kernel/BrokenPluginTest`.
  - **A plugin's commands.** `Idno\Kernel\Compiler\PluginCommandPass` (`TYPE_BEFORE_REMOVING`, priority 50, after the listener pass and
    before `AddConsoleCommandPass` at 0) takes the `console.command` tag off every `idno.plugin` service. It lets Symfony's own
    `AddConsoleCommandPass` prepare each one on a copy of that one definition (so a class that extends `Command`, an invokable class,
    the name, the aliases, the description and `hidden` are Symfony's rules, and nothing else changes), copies the result back, and
    keeps the commands apart: the parameter `idno.plugin_commands` (`name => plugin, id, description, aliases, hidden`; the
    description as written, with no `%%`) and the public service `Idno\Console\PluginCommandLoader` (a locator of the command services,
    the map and the gate; registered by the pass, so `Idno/Console/PluginCommandLoader.php` is excluded from the scan). A plugin's
    command is therefore not in Symfony's loader and not in `debug:container --tag=console.command`. `Idno\Console\Application`
    adds a `LazyCommand` for each command of a plugin that `PluginGate::isEnabled()` says is on, once the legacy application has
    booted (the gate says no before that), and never under a name or alias the application already has: a plugin cannot replace a
    core command. Two plugins may offer one name, installed or not: the parameter keeps every claim (in the order of the plugins' names)
    and `PluginCommandLoader` offers the first claimant that is ON, so an enabled plugin is never left out for a disabled one's name. A plugin that is
    off, broken, or not runnable yet (the schema gate is closed, the installer) has no command in `list`, and its name answers as an
    unknown command. The commands in `ConsolePlugins/<Name>/Console/` are not a plugin's: `config/services.php` scans the four bundled folders (BuildLanguage, Example, Export, GhostExport) untagged,
    so they are always offered (`CodeFingerprint` covers those folders); no other `ConsolePlugins/` folder is scanned, as a class there is
    not isolated and one that does not load would fail the build. A command that needs the legacy application while the schema
    gate is closed refuses to run (`Application::NEED_THE_LEGACY_APPLICATION`), and its constructor must not need it: take what the
    site provides as a closure (`#[AutowireServiceClosure]`) and translate through `Idno\Console\CommandTranslator`, which gives
    the text as written, in English, while the legacy application is not booted. Pinned by `Tests/Kernel/PluginCommandsTest`,
    `Tests/Kernel/ConsoleTest` and `Tests/Kernel/SchemaGateBootTest`.
  - **Reading the list of broken plugins.** Code that needs the list takes `Idno\Kernel\BrokenPlugins` (`all()`, `has()`; a public service, as
    the legacy loader `Idno\Core\Plugins::init()` fetches it to load none of them, and loads every plugin as before where the container is
    not set or lacks it), which reads
    the parameter from the compiled container when first asked. It does not take `%idno.broken_plugins%` as an argument: Symfony
    resolves a parameter placeholder in an argument before the isolation pass has written the final list, so such an argument holds
    the list as it was before the pass. `Idno\Legacy\LegacyPluginGate` (the `Idno\Kernel\PluginGate` that says whether a plugin is on)
    logs one warning line per broken plugin, with its reason, the first time it is asked after the container is built (once per cache
    directory: it creates `<kernel cache dir>/broken-plugins-logged`). A plugin's routes are read by `Idno\Http\PluginRouteLoader`, which
    skips a broken plugin; see "Adding a route" (docs/agents/routes-and-site-pages.md).
  - **Testing a site with plugins of its own.** A `PrivateSiteTestCase` that uses `Tests\Support\ExternalPlugins` passes
    `externalPluginPath()` as `IDNO_EXTERNAL_PLUGIN_PATH` in `siteEnvironment()`, writes plugins with `writePlugin()`, reads the
    site's container parameters with `siteParameter()` and calls `removeExternalPlugins()` in `tearDown()`: the site compiles a
    container of its own (another fingerprint), which that removes with the folder.
- PHPUnit and the test rig run the kernel with `APP_ENV=test` and `APP_DEBUG=1`; the
  default is `prod` without debug.
- Testing: in PHPUnit, `Tests/_bootstrap.php` (through `Idno/start.php`) has already
  booted the one kernel that owns the legacy application. To test a new controller
  in-process, either use `new \Idno\Kernel('test', true, bootLegacy: false)` and call
  `$kernel->handle(Request::create(...))` (fine as long as the controller does not need
  legacy services; a controller that takes `Psr\Log\LoggerInterface` does need them, since that
  logger is backed by the legacy application: construct it directly with a `Psr\Log\NullLogger`
  in a unit test instead: the level filter is the legacy `Idno\Core\Logging`'s), or test it black-box over HTTP. Do not boot a second kernel with
  legacy and expect its legacy services to be `Idno::site()`'s (see above). Legacy pages
  are tested black-box only, through the characterisation harness
  (`Tests/Characterisation/`, `$this->site()->request(...)` against the test rig).
- Logging goes through Monolog (`config/packages/monolog.php`), to PHP's error log
  (`error_log()`, as before Monolog; nothing is written under `var/`). Two handlers, neither
  of which registers a PHP error handler: `idno` writes each line of the `idno` channel
  verbatim. The site's log level and the line format (`Idno (<host>): <level> - <message>`)
  are still applied by `Idno\Core\Logging`, so `config/services.php` aliases
  `Psr\Log\LoggerInterface` to that service for application code. `symfony` writes every
  other channel (`request`, `console`, `php`, ...: Symfony's own services, which keep the
  `logger` / `monolog.logger.*` services they name) at `warning` and above, in Monolog's
  standard line format with channel and level; that includes the channel `upgrade`, on which
  `Idno\Upgrade\` code (the copier, the runner, the step endpoint) logs its failures, because it
  runs while the legacy logger does not exist. An ordinary legacy request logs nothing
  through it; an exception Symfony handles (before routing, or from a new-style controller)
  is one `request.CRITICAL` line (`request.ERROR` for an HTTP exception below 500), and a
  console command that fails is one `console.CRITICAL` line (on stderr when PHP's
  `error_log` setting is unset). A test that makes Symfony handle an exception should point
  `error_log` at a temporary file (`ini_set()`) to keep it out of the test output, as
  `Tests/Kernel/KernelExceptionTest` does. See Code Style.

### Key design patterns

- **Record identity**: `Idno\Identity` (`RecordResolver`, `SiteAddresses`, `PublicIds`) is hand-wired like `Idno\Translation`: it is not scanned, and takes no `Idno::site()`. `Idno\Legacy\LegacyRecordResolver` is the adapter (public service, aliased as `RecordResolver`; it reads the route table through `LegacyRouteLookup` and the records through `RecordStore`, and builds no page) and `LegacyIdentityAddresses` gives the current `SiteAddresses` from the boot configuration and the site's address. Legacy code asks `Entity::isLocalAddress()`, `getByURL()`, `getByShortURL()`, `File::getByURL()` or `User::getByProfileURL()`; none builds its own pattern from `config()->url`. See "Record identity" (docs/agents/security.md).
- **Entity system**: All content inherits from `Idno\Common\Entity` (→ `BaseObject`). Building an entity (and every hydration builds one) runs
  `registerEventHooks()`, which registers the `object/getbyurl` lookup ONCE for each class on each event dispatcher (`Tests/Common/EntityListenersTest`):
  a listener for each object kept every entity a process loaded alive and was run for every address looked up (a queue worker, an export or an
  import grew by hundreds of kilobytes a post). A hook added to a constructor path must do the same.
  Entities are stored as JSON text, one row each, in `idno_<collection>`
  (MySQL, MariaDB, SQLite; see "Database" (docs/agents/storage.md)). Key
  methods: `save()`, `delete()`, `getByID()`, `getActivityStreamsObjectType()`,
  `getFormattedContent()`.
- **Plugin system**: Plugins extend `Idno\Common\Plugin`, register legacy routes via
  `registerPages()`, and content types via `registerContentTypes()`. They hook
  into events (`saved`, `updated`, `deleted`, `syndicate`, etc.) with `Idno\Core\EventDispatcher::addListener()` in
  `registerEventHooks()`, or with `#[AsEventListener]` on a service: both on the kernel's dispatcher ("One event path" above).
- **Template system**: templates are Twig files (`.html.twig`, `.txt.twig`: all of core's and the bundled plugins' web and mail templates) or `.tpl.php` files (PHP: third-party templates, and the feed, JSON, Markdown, ActivityPub and KML types), found and drawn by
  `Idno\Templating` (one cascade, two engines) and called through `Idno\Core\DefaultTemplate` (`Idno::site()->template()`). See "Templates" (docs/agents/templates.md).
- **Async queue**: `Idno::site()->queue()` is `Idno\Legacy\MessengerEventQueue`. With
  `event_queue = 'AsynchronousQueue'` an event becomes a message on Symfony Messenger (`Idno\Queue\`,
  the table `idno_messages`) and the worker, `service-event-queue` (`Idno\Console\QueueWorkCommand`),
  runs it in its own process; otherwise it runs at once in the request. **Required for ActivityPub.**
  Code asks `queue()->isAsynchronous()`, never for a class. See "The queue of events" (docs/agents/queue.md).
- **Slugs in URLs**: `Entity::prepareSlug()` stores a slug percent-encoded (the title
  `Café notes` gives `caf%C3%A9-notes`), and `getURL()` prints it that way. A web server
  may hand the router the path as sent (percent-encoded, hex digits in either case) or
  decoded, so a route that takes a slug matches any one path segment without a dot
  (`([^/.]+)`: the slug part of `Entity::getPermalinkRoute()`, and `/pages/` in
  StaticPages), and `Entity::getBySlug()` looks the value up as given and then as
  `rawurlencode(rawurldecode($slug))`. A value that is not UTF-8, as given or once decoded
  (`%FF`), is looked up as nothing (false), because no slug is anything but UTF-8 and a
  database may refuse to compare other bytes; `%00` decodes to a valid string and is
  just another value that finds nothing. Don't write a slug route as a list of ASCII
  characters, and only ever pass the slug to the database as a query value.
  `Tests/Pages/NonAsciiPermalinkTest.php` and `Tests/Characterisation/SlugRoutingTest` check this
  over HTTP.
- **A post's address has ONE layout, `/YYYY/<slug>`** (the year is the post's `created`; a slug is unique across the site whatever the year, so the year is not
  part of the lookup: `Entity::getBySlug()` finds the post at any year, as before). There is no `permalink_structure` setting: `Entity::getPermalinkRoute()` is
  the fixed `/[0-9]{4}/([^/.]+)` and `Entity::getURL()` builds the address; `Config::getPermalinkStructure()` is deprecated and always answers `/:year/:slug`; a
  value an earlier site stored is ignored. What a post is known by elsewhere never depended on the layout: the entity's `uuid` is stored once at its first save
  (`<url>/view/<id>`), and it is the ActivityPub object's `id`, the RSS `guid` and the JSON Feed `id` (the `url` of those is `getURL()`). The two other layouts a
  site could choose, `/YYYY/MM/<slug>` and `/YYYY/MM/DD/<slug>`, are registered by core (`Idno::registerPages()`, after the permalink's key) for the placeholder
  `Idno\Legacy\Placeholder\PermalinkOtherLayout`, whose action `PermalinkController::otherLayout()` answers a GET or HEAD with a
  301 to the address `displayUrl()` builds from the post (never from the request), and a post that is not there and one the viewer may not read with the same 410 page;
  their `.md` and POST forms are not answered (404). The address of an ANNOTATION in those layouts (`/YYYY/MM/<slug>/annotations/<id>` and the one with the day) is answered the same way by
  `Idno\Legacy\Placeholder\AnnotationOtherLayout` and `AnnotationController::otherLayout()` (a 301 to `<the post's address>/annotations/<id>`, or to the list), because a site that chose a layout stored the
  annotations it made itself under the address the post had then (`Entity::addAnnotation()` keys such an annotation, and sets its `permalink`, with the post's full address). The annotation pages
  find an annotation by its own id whatever address it is stored under (`Annotations::keyOf()`: the post's address now first, else the stored key ending in `/annotations/<id>`), and the post prints
  such an annotation's address as the post has it now (`Entity::canonicalAnnotationAddress()` and `withCanonicalAnnotationAddresses()`, used by `getAnnotations()`, the JSON of the post and the annotation
  pages; the stored keys and permalinks are never rewritten, and `removeAnnotation()` also finds an annotation by the address it is shown at). `/:slug` alone was never offered and no longer routes. Content types and plugins still register their
  own permalink patterns for `Idno\Pages\Entity\View` when the site boots, which is why the permalink is routed by the legacy table and not by a `#[Route]`.
