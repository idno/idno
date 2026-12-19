# The schema gate, the upgrade and the MongoDB import

Reference for Idno's coding agents and contributors. The core rules are in `AGENTS.md`; read this file before you change code in this area, and update it in the same change when behaviour changes. Cross-references name the file that holds the section.

#### The schema gate and the upgrade

The legacy application must never boot on a database whose schema is not current (an empty one, a
pending migration, a 1.x database, a copy not complete). `Idno\Kernel::boot()` asks
`Idno\Upgrade\SchemaGate` first (on an installed site: see "Installation" (docs/agents/installation.md)), in a kernel that would boot the
legacy application; the gate keeps the status it computed for the life of its container (one per
request or console run). Everything in `Idno\Upgrade\` runs while the legacy application is not
booted: no `Idno::site()`, no `Idno\Legacy\`, no `Psr\Log\LoggerInterface` by its plain name (the
runner, the copier and the step endpoint log failures on the Monolog channel `upgrade`, wired by
name in `config/services.php`).

- `SchemaState::status()` (computed afresh at each call; the closures it is built with fetch the
  connection, the `SchemaCatalog`, the `SchemaMigrator` and the `LegacyDataCopier` only when needed),
  a `SchemaStatus`, in this order: `MongoRetired` when `ConnectionParameters::driverFamily()` is
  `mongo` (the `database` setting is `mongo`, `mongodb` or the class name `Idno\Data\Mongo`: Idno no longer runs on MongoDB);
  `NotApplicable` when it is neither that nor `mysql` nor `sqlite` (a backend class a plugin
  supplies); nothing is fetched and nothing connects for either;
  `Unreachable` when CONNECTING fails (`Connection::getServerVersion()`, which connects and reads
  the version the driver reports, without a statement, throws while the connection is not
  connected; a failure after connecting is thrown, never `Unreachable`); `UnsupportedServer` on MySQL below 8.0 or
  MariaDB below 10.6 (`ServerVersion::refusal()`, which reads both `10.6.28-MariaDB-…` and the
  `5.5.5-` prefixed form; a version it cannot read is not refused; SQLite's floor is the connection
  setup's); then the catalog's tables (its one statement, which the record store reuses); on a
  migrated database the probe (`SchemaMigrator::probe()`, the gate's one added statement: pending
  migrations, and whether an upgrade is on record, complete or not); on MySQL/MariaDB only, the 1.x
  part (below); then `Empty` without `idno_migrations`, `PendingMigrations` when the probe says so,
  else `Current`. An SQLite site never asks
  about 1.x tables. A failure after connecting (the catalog cannot be read) is thrown: the gate never
  opens on a database it could not check.
- The 1.x rule, in one place (`SchemaState::status()`, with `LegacyDataCopier::EVIDENCE_TABLES`,
  `isOneXDatabase()`): an upgrade on record and not complete (the probe found an incomplete progress
  row) → `Legacy`, always, whatever the tables look like: a 1.x table dropped by hand in the copy
  phase, one or every `legacy_` table dropped in the verify phase, all keep the gate closed, and the
  copier's impossible-state message names what is missing (for a document collection it requires
  `<c>`, `<c>_metadata` and `<c>_search` under the name the phase reads). Otherwise a database holds
  a 1.x Idno only when `entities`, `entities_metadata` AND `entities_search` all exist and no complete
  upgrade is on record: `Legacy`, or `LegacyTooOld` when `legacySchemaVersion()` is below 2020120301
  (Idno 1.6.4) or cannot be read (a `versions` table of another shape is "no version", never an
  exception). Everything else is not a 1.x database and asks nothing: a complete upgrade's `legacy_`
  tables, the same tables deleted by the admin, 1.x tables recreated after completion other than all
  three `entities` tables (an old process booting 1.x code after the rename runs every dated 1.x
  upgrade file and so re-creates `reader`, `versions`, `entities_search`, `entities_metadata`, `site`,
  `site_metadata` and `site_search`, but never `entities`; nothing reads them;
  `LegacyDataCopier::reappearedTables()` lists them, read-only, for the admin), another
  application's `entities`, `versions`, `config`,
  `session`, `site`, `reader`, `legacy_config`, .... One more case is closed: the three renamed tables
  `legacy_entities`, `legacy_entities_metadata` and `legacy_entities_search` with NO progress row at
  all (an operator dropped the new tables to start again without renaming the 1.x ones back; also on
  an empty database) → `RenamedWithoutRecord`: no step migrates, reconciles or copies anything (not
  even the baseline), the page and `idno:upgrade` (exit 1) say `PublicMessage::renamedWithoutRecord()`
  (rename them back to upgrade that site, or remove them to set up a new one), so an empty site is
  never set up beside the content. And one more: a COMPLETE upgrade on record and `entities`,
  `entities_metadata` AND `entities_search` present again (`LegacyDataCopier::isOneXBesideCompletedUpgrade()`,
  the ONE predicate, which `LegacyTables` also uses) → `OneXBesideCompletedUpgrade`. A booting 1.x
  process re-creates two of those three (`entities_metadata`, `entities_search`) but never `entities`,
  so all three mean an undo or a restored backup: opening the site on the earlier copy would silently
  drop what was written to 1.x since. That is why the rule needs ALL THREE: never loosen it to two
  (the predicate's docblock lists what an old process creates, file by file). It is handled exactly as
  `RenamedWithoutRecord` in every entry point (the page with no script and no form, the plain text,
  the step's JSON `error`, the runner's `step()`/`run()` returning before any lock, migration,
  reconcile or copy, `idno:upgrade` and `--status` exit 1, `Idno/start.php` and the console's closed
  line), with `PublicMessage::oneXBesideCompletedUpgrade()` (nothing was changed; to upgrade the 1.x
  site again remove the `idno_` tables first; to keep the upgraded site remove or rename the 1.x
  tables). The information is free: the catalog and the probe. Pinned in
  `SchemaStateTest` (`testAnUpgradeOnRecordAndNotCompleteIsAlwaysClosed`,
  `testACompleteUpgradeIsOpenWhateverItsLegacyTables`, `testForeignTablesNeverCloseTheGate`,
  `testTheOneXEntitiesTablesBesideACompletedUpgradeCloseTheGate`) and
  `UpgradeEndToEndTest`. The copier's own idea of "there is a 1.x database here"
  (`UpgradeProgress::$noLegacyDatabase`) uses the same evidence.
- The table list is read before the probe, and the catalog keeps it for the request, so a list
  read before another process's step renamed the 1.x tables can disagree with a probe that already
  says complete. Before `SchemaState::status()` reports `OneXBesideCompletedUpgrade` or
  `RenamedWithoutRecord` on a migrated database (the statuses that tell the owner to remove tables),
  it forgets the catalog, reads it again (one more statement, only then) and decides again with the
  same probe (pinned by
  `SchemaStateTest::testAStaleTableListIsReadAgainBeforeTellingTheOwnerToRemoveTables`).
- What each status means is decided in ONE place, by exhaustive `match`es (no `default`): on
  `SchemaStatus`, `closesTheGate()` (closed for `Empty`, `PendingMigrations`, `Legacy`,
  `LegacyTooOld`, `RenamedWithoutRecord`, `OneXBesideCompletedUpgrade`, `MongoRetired` and
  `UnsupportedServer`; open for `Current`, `Unreachable` and `NotApplicable`), `advancesBySteps()` (`Empty`,
  `PendingMigrations`, `Legacy`: the page has its script and form, the runner works) and
  `refusesTheUpgrade()` (`UnsupportedServer`, `LegacyTooOld`, `RenamedWithoutRecord`,
  `OneXBesideCompletedUpgrade`, `MongoRetired`: nothing is done until a person acts; no script and no form, the
  plain text `Idno cannot start: <why>`, `idno:upgrade` and `--status` exit 1); and the public
  message of a status is `PublicMessage::forStatus($status, $serverRefusal)` (the five refused states
  and `Unreachable`; none for the others). The page, the plain text, the runner and the command all
  use them; a new status must be decided there, and `Tests/Unit/Upgrade/SchemaStatusTest` lists every
  case, so adding one without deciding it fails.
- `Unreachable` is final for the request (and the process): `Idno\Storage\Platform\ConnectFailureIsFinal`,
  a DBAL middleware `BootConfigConnectionFactory` adds last to the site's connection, makes every
  later connect attempt of a connection whose FIRST attempt failed fail with that same failure,
  without a second attempt. So the legacy application, which boots on an unreachable database to
  show its own database error page (or redirect to `forward_on_empty`, or print it on the console)
  exactly as before, can never boot on a database the gate did not check because a second attempt
  succeeded ("Too many connections" during an upgrade), and a host that times out is waited for
  once. A connection that has once succeeded reconnects as before (a lost connection). For an upgrade
  step (`UpgradePage::isStepRequest()`, noted by `Kernel::handle()` before it boots) the kernel does
  not boot the legacy application while the database is unreachable, and the step answers `503`,
  JSON status `working`, `PublicMessage::unreachable()`, `Retry-After: 30`: never `current`. Pinned by
  `Tests/Unit/Storage/ConnectFailureIsFinalTest` and, over HTTP, by
  `UpgradeEndToEndTest::testAConnectionRefusedOnceNeverBootsTheSiteOnADatabaseThatIsNotCurrent` (empty,
  1.x and mid-copy databases; nothing written) and `testADownDatabaseIsConnectedToOncePerRequest`
  (exactly one attempt).
- With the gate closed: web requests get `UpgradeGateListener`'s answer (a `GET`/`HEAD` whose
  `Accept` includes `text/html`: the upgrade page, status 503, a `Content-Security-Policy` with a
  per-response nonce that allows only the page's own inline script and style, its requests to its
  own origin and its form's post; everything else: 503 `text/plain`, `Idno is upgrading its
  database.`, or for `LegacyTooOld`, `UnsupportedServer`, `RenamedWithoutRecord`,
  `OneXBesideCompletedUpgrade` and `MongoRetired` `Idno cannot start: <why>`; both with
  `Retry-After: 30` and `Cache-Control: no-store`; a `HEAD` gets the headers only), except a request
  the router will match to the step route: `UpgradePage::isStepRequest()`, a POST both as sent
  (`getRealMethod()`) and as Symfony reads it (`getMethod()`, which honours `X-HTTP-Method-Override`),
  to exactly `/_upgrade/step` (an override Symfony refuses, a trailing slash, any other method: the
  503). So no request reaches the router's fallback while the legacy application is not
  booted. `Idno/start.php` exits 1 with its line; the console runs without the legacy commands (see
  "Entry points"). The listener takes no logger (it is built for the first request event) and acts
  only when the gate was asked, so it does nothing in a `bootLegacy: false` kernel. The step URL
  comes from the request's base path (`UpgradePage::basePath()`: a site in a subdirectory posts
  `/blog/_upgrade/step`; a base path that starts with `//` or holds a backslash or a control character
  is replaced by the root), never from stored configuration.
- Errors shown to anyone are `Idno\Upgrade\PublicMessage`s only: the page and the step's JSON are
  served to anonymous visitors. A PublicMessage can only be made by its named constructors (fixed
  templates whose parameters are table names of `LEGACY_TABLES`, plain or `legacy_`, the fixed
  `idno_` names of `LegacyDataCopier::MUST_BE_EMPTY`, counts and version numbers). A failure that carries anything else (a record's uuid, document data, a driver or
  exception message, a file path, a connection detail) is shown as `PublicMessage::stopped()` ("The
  upgrade stopped. The details are in the server's error log, and php bin/console idno:upgrade
  --status shows them."); its detail is logged on the `upgrade` channel, stored apart (the copier's
  `idno_upgrade_progress.error_detail`, `UpgradeProgress::$errorDetail`, the runner's result
  `detail`) and shown by `idno:upgrade` only (a `Detail:` line). Pinned by
  `UpgradeEndToEndTest::testAFailuresDetailIsNeverPublic` (a verification mismatch, a driver error).
- `UpgradePage` (a static helper): one self-contained document (inline style and script with the
  nonce, no external request of any kind, no legacy template): one `h1`, a `role="status"`
  `aria-live` region, light and dark colours (`prefers-color-scheme`), fits 320 px; what is
  happening, that the page can be closed and opened again, that old Idno processes (a queue or cron
  service started before the files were replaced) must be stopped first because what they write is
  not carried over, that the old tables are kept (renamed `legacy_<name>`) and nothing in them is
  changed, and where to look if it stops (the stored public error is shown). Its script POSTs the step
  URL until `current` and reloads; on `error`, `too_old` or `unsupported` it stops and shows the
  message; on a network failure, a 503 answer or an answer that is not JSON it retries after 2 s,
  doubling to 60 s (or the answer's `Retry-After`, at most 60 s, when that is longer); after
  `UpgradePage::MAX_ANSWERS_NOT_JSON` (5) answers in a row that are not JSON (a PHP fatal error
  during a step returns an HTML page) it stops with `PublicMessage::stopped()`; a `working` answer's
  message (the rename waiting for the 1.x tables) is shown once `UpgradePage::NOTICE_AFTER` (3)
  answers in a row have carried it; never more than one request a second. The script's constants and
  messages are pinned by `UpgradePageTest::testTheScriptsLimitsAndMessages`; its behaviour in a
  browser is not run by the test suite. A `<noscript>` form posts `?html=1`. `LegacyTooOld`,
  `UnsupportedServer`, `RenamedWithoutRecord`, `OneXBesideCompletedUpgrade` and `MongoRetired` have no
  script and no form (the MongoDB page names `php bin/console idno:import:mongo`). Everything from the database or the request is
  escaped (HTML in the markup, JSON with HTML characters escaped in the script, `textContent` only).
  The 1.6.4 sentence is `PublicMessage::tooOld()` everywhere; the progress wording is
  `UpgradeProgress::countText()`/`line()` (`entities: 1500 of 12000 copied, 3 not carried over`) in the
  page, the runner and the command (the page's script repeats it).
- The indexed-fields marker. The newest pending migration is recorded only once the declared indexed
  fields exist. When `Version20261115000001` was the newest migration, that was it: a migration with no
  SQL that stands for "the declared indexed fields have been reconciled". Now that later migrations exist
  (the queue's table, `Version20261121000000`, is the newest), the held-back one is whichever migration is
  newest, and `Version20261115000001` is recorded with the baseline, before the indexes: what protects the
  gate is unchanged (the schema is not current, and the gate stays closed, until the newest migration is
  recorded, and that happens only after a reconcile pass found nothing left to create). A database that
  was current before the queue's table existed has every older migration and its indexes, so it is
  `PendingMigrations` and one step (or `idno:upgrade`) creates the table. A new core declaration ships
  with a new, empty migration, which is then the newest. The runner, whenever migrations are
  pending, runs every pending migration but the newest (`SchemaMigrator::migrate(exceptLast: true)`),
  reconciles the indexed fields (`IndexedFields::reconcileDirectoryUntil()`), and runs the newest only
  when a reconcile pass finds nothing left to create. A step killed anywhere before that (a
  `max_execution_time` kill in the middle of building indexes) leaves a migration pending, so the gate
  stays closed and the next step carries on. The marker concerns the CORE declarations (classes under
  `Idno/`) only: only a core reconcile failure holds it and keeps the gate closed, and a new CORE
  declaration ships with a new, empty migration (its own version): that is what makes existing sites
  reconcile it. Plugin declarations (bundled plugins included) never hold the marker and never close
  the site: web steps never read `IdnoPlugins/` (on a current site a web step never reconciles at
  all); `idno:upgrade` reconciles core first (a failure stops it), then the copy, and LAST of all,
  once the schema is current and any copy is complete, each enabled plugin on its own (a failure is a
  warning, the plugin is skipped). Last, so that the settings hold the site's plugin list (copied from
  1.x) and a plugin's unique index can never turn a copied 1.x row into a reject.
  `Idno\Upgrade\EnabledPlugins` decides which plugins are enabled without the legacy application, by
  `Idno\Core\Config`/`Plugins`' rule exactly: the boot configuration merged over the stored settings
  with `array_replace_recursive()` (a boot `plugins` list replaces the stored one index by index; an
  empty boot list leaves the stored one; `prerequisiteplugins`, `alwaysplugins` and
  `antiplugins` from the boot configuration only), prerequisites first, then plugins plus
  `alwaysplugins`, less `antiplugins`. The stored list is the `plugins` row of `idno_settings`, none when the table
  or row is not there; any other database error is a warning line for the plugin phase (no plugin
  indexes), never silently "no plugins".
- `UpgradeRunner::step($deadline)` (a public service, built when first fetched; the web step): the
  status (`UnsupportedServer`, `LegacyTooOld`, `RenamedWithoutRecord`, `OneXBesideCompletedUpgrade`,
  `MongoRetired`, `Unreachable` stop at once: `unsupported`, `too_old`, `error`, `error`, `error`,
  `error`, with
  `PublicMessage::forStatus()`; `Current` and `NotApplicable` are `current`, nothing done, no lock;
  one exhaustive `match`, `answer()`, used before and after the work); the `UpgradeLock`
  without waiting (not got: `working` with `locked`, nothing done; the copy's progress when it can be
  read, else none, never an error), held around everything that follows so that two processes never
  migrate or create indexes at once (`LegacyDataCopier::step()` works under a lock its caller holds
  and leaves it held); the pending migrations and the indexes as above, bounded: the deadline is
  checked after each index created (one index, its one or two DDL statements, is the unit: with a
  deadline already past a step creates exactly one index and reports `working`); for a 1.x database,
  once nothing is pending and the deadline has not passed (or the step did nothing else), one copier
  step until the deadline; then the status again: `current`, `working`, or `error`. A copier step
  whose rename waited for the 1.x tables and gave up (its progress carries the notice
  `PublicMessage::tablesInUse()`, see "Copying a 1.x database") is `working` with that notice as the
  message: never an error, nothing stored. An error the copier returns is never dropped, and `LegacyDataCopier::progress()` itself reports an impossible
  state the tables alone show (one no step could store: no progress row yet). It never throws: an
  exception is logged on `upgrade` (the copier logs its own) and reported as `error` with
  `PublicMessage::stopped()` and the private `detail`. The result is `array{status, progress:
  ?UpgradeProgress, message: ?string (public), detail: ?string (private), locked: bool}`.
- `UpgradeRunner::run()` (`idno:upgrade`; not bounded): steps until the status is not `working`; it
  re-checks the core declared indexes in its first step that gets the lock (a current database too),
  and, once the schema is current and any copy complete, reconciles the enabled plugins as its last
  part, under the lock (a plugin phase that cannot get the lock within the wait leaves the result
  `current`, with a warning). While another
  process holds the lock before that it prints `Waiting: another process is upgrading the database (…)` once and
  tries again every half second, and gives up after 60 seconds (`PublicMessage::lockHeld()`, exit 1).
  It also gives up after `STALLED_STEPS` (5) steps in a row that changed nothing (no count, cursor or
  phase moved, no line reported: no migration or index), whatever the status says
  (`PublicMessage::noProgress()`, exit 1). Steps whose rename waited for the 1.x tables are not
  counted as stalled: it prints `Waiting: <the notice>` once, steps again, and gives up after the same
  60 seconds with the notice as the error (exit 1; nothing is stored, and the next run carries on).
- `UpgradeController` (`POST /_upgrade/step`): see "Adding a route" (docs/agents/routes-and-site-pages.md) for its safety conditions. Its
  JSON: `status` (`current`, `working`, `too_old`, `unsupported`, `error`), `message`, `phase`,
  `collections` (an object, `{}` when empty; per collection `source`, `copied`, `rejected`, `done`)
  and `error` (the copier's public error); a `working` answer's `message` is the notice of a rename
  that waited (or, with 503, the unreachable message); HTTP 500 for `error`, 503 for an unreachable database,
  200 otherwise; never a document, a rejected row or private detail. Its time budget is
  `UpgradeRunner::STEP_SECONDS` (5); in the test environment only, `config/services_test.php` lets
  `IDNO_TEST_UPGRADE_STEP_SECONDS` shorten it (no request can).
- After a web install the browser is sent to `/`: that request gets the upgrade page
  (`Empty`), the steps set the database up, and the reload continues to the setup step (`/_setup/`, see "Installation" (docs/agents/installation.md)).
- Test hooks of the test environment (`config/services_test.php`, inert unless their environment
  variable is set): `IDNO_TEST_UPGRADE_STEP_SECONDS` (above) and `Tests\Fixtures\FailFirstConnection`
  (a `doctrine.middleware`: with `IDNO_TEST_FAIL_FIRST_CONNECTION=1` the first connection attempt
  fails, as a server refusing one connection would), `IDNO_TEST_MAIL_DELIVER` and `IDNO_TEST_MAIL_CAFILE`
  (deliver mail to a scripted SMTP server instead of recording it: see "Mail" (docs/agents/mail.md)).
- Tests: `Tests/Unit/Upgrade/` (`SchemaStateTest` with the evidence rule, the version rule and the
  MongoDB case, `SchemaStatusTest` (every status decided), `UpgradeRunnerTest` on SQLite files,
  `UpgradeGateListenerTest`, `UpgradeControllerTest`, `UpgradePageTest`,
  `UpgradeCommandUnreachableTest`), `Tests/Unit/Storage/ConnectFailureIsFinalTest`, `Tests/Kernel/SchemaGateBootTest`
  (`Idno/start.php` and the console, closed, open and for a MongoDB site, in subprocesses) and
  `Tests/Upgrade/UpgradeEndToEndTest`: `php -S` on a free port (never 8089) in a subprocess with
  `PHP_CLI_SERVER_WORKERS=2`, through a router of the test's own that passes `IDNO_DBNAME`, `IDNO_URL`,
  `IDNO_PROXY_STRING`, `IDNO_DATABASE`, `IDNO_DBHOST` and `IDNO_DBPORT` into `$_SERVER` and runs
  `Tests/rig/router.php`, with the rig server's credentials against a private database only, on a
  `LegacyFixture` database (`insertSite()` writes a configuration, a `site` record, a user and a post)
  or an empty one; it stops the server (a bounded wait, then SIGKILL) and drops the database in
  `tearDown()`. Serialisation is proven by a step made while the test holds the lock (it copies
  nothing); two steps sent together are checked only for copying every row once. Run it on MySQL and
  MariaDB after changing the gate, the runner or the copier.

#### Copying a 1.x database

A 1.x site's data is in its 1.x tables (per collection `entities`, `reader`, `site`, `config`: the
tables `<c>`, `<c>_metadata`, `<c>_search`; and `versions`, `session`).
`Idno\Upgrade\LegacyDataCopier` (MySQL and MariaDB only: no 1.x site runs on SQLite) copies them
into the new schema's tables, which must exist first (the schema migrations and the indexes the
classes under `Idno/` declare: it creates no table). `UpgradeRunner` calls it, after the migrations
and the field indexes (see "The schema gate and the upgrade"). It is a public container service
(its `Dialect` and connection built when it is fetched, without connecting; the schema gate fetches
it at boot only on a MySQL or MariaDB database that has 1.x or `legacy_` tables). Its helpers, built with
new: `LegacySource` (every statement that reads a 1.x table), `RowWriter` (writes `idno_<c>` and the
rejects, verifies), `ConfigCopier` (the settings) and `DocumentCheck` (what a row's contents allow).

It never writes a row of a 1.x table (no UPDATE, DELETE or marker column); its only change to them
is ONE `RENAME TABLE`, and, only on a server that refuses it, the drop of some foreign keys first
(next paragraph). `testTheOneXTablesAreNeverWritten` compares `CHECKSUM TABLE` of every 1.x
table before the first step with every `legacy_` table after completion.

The phases (each resumable at any point; the state is in `idno_upgrade_progress`, one row per
collection: `source_rows`, `source_existed`, `copied`, `rejected`, `position` (the copy cursor),
`verify_cursor`, `convert_cursor`, `error` (a `PublicMessage`'s text), `error_detail` (the private detail of a
failure: an exception's class and message; null for an impossible state), `completed_at`):

0. **Start** (a 1.x database and no progress row at all): the copy starts only when it can finish.
   A `legacy_<name>` beside its `<name>` (the rename could never be made) stops it with
   `PublicMessage::renameBlocked()`, and so does any row in a table of
   `LegacyDataCopier::MUST_BE_EMPTY` (`idno_entities`, `idno_reader`, `idno_site`, `idno_settings`,
   `idno_upgrade_rejects`, `idno_upgrade_unresolved`; one `select 1 ... limit 1` each, never a count) with
   `PublicMessage::newTablesNotEmpty()` naming them: rows there are an earlier upgrade's (one of its
   `idno_` tables missed when they were removed by hand) or a site in use (a 1.x backup restored into
   a used 2.x site's database: `idno_site`/`idno_settings` hold rows as soon as it has been used), and
   a copy beside them would reject every 1.x row sharing an `_id` or uuid with one of them and keep the
   older one (and the verify pass would count leftover rejects as accounted for). Nothing is written
   (no progress row), so every step says it again; `progress()` finds it from the tables too; never
   complete; `idno:upgrade` exits 1. A copy that has begun (progress rows) is never checked again for
   this: its own rows are in those tables.
1. **Copy**: per collection, a keyset pass by `uuid` over `<c>`, in batches; then the config.
2. **Rename**: when every keyset pass has reached its end, the progress rows are marked ready
   (`verify_cursor` set, one transaction), then ONE `RENAME TABLE` moves every table of
   `LEGACY_TABLES` that exists to `legacy_<name>`. From then on no process of the old version can
   write the source. A `legacy_<name>` that exists beside its `<name>` blocks it (checked again here:
   one may appear after the start): nothing is renamed,
   and the error names both and says that someone who knows what the `legacy_` table holds must check
   it and move or remove it (it does not claim the rows were copied). The rename waits for the tables
   at most `RENAME_WAIT_SECONDS` (2): the session's `lock_wait_timeout` is set for that statement
   only and restored afterwards, also on failure (the server's default is a year). Anything holding a
   metadata lock on a 1.x table (a backup's `mysqldump --single-transaction`, an old process's open
   transaction or slow query) makes it give up with error 1205 on MySQL 8 and MariaDB 10.6 alike
   (DBAL's `LockWaitTimeoutException`; observed on both): not an error. Nothing is renamed or stored,
   the step returns its progress with the notice `PublicMessage::tablesInUse()` (the old tables are
   in use by something else, such as a backup or an old Idno process; the upgrade goes on when that
   has finished), and the next step, the progress rows still marked ready, tries again. Pinned by
   `LegacyDataCopierTest::testARenameThatWaitsForTheOneXTablesGivesUpAndTheNextStepRenames` and
   `UpgradeEndToEndTest::testTablesInUseHoldUpTheRenameWithoutStoppingTheUpgrade`.
   **MySQL 8.4 and later** (`restrict_fk_on_non_standard_key`, on by default; 8.0 and MariaDB
   have no such rule): a real 1.x schema's `site` and `config` index their `_id` column without a
   unique key, and `site_metadata`, `site_search`, `config_metadata` and `config_search` have
   foreign keys to it (`sm_id_id`, `ss_id_id`, `cm_id_id`, `cs_id_id`). 8.4 refuses to rename such a
   table (error 6125, "Missing unique key for constraint", from the rename of the parent, and
   the same when the keys are checked off with `foreign_key_checks = 0`, or the child is
   renamed first). The database user of a managed service may not be allowed to set
   `restrict_fk_on_non_standard_key`, so the upgrade does not ask. `LegacySource::rename()` makes the
   rename; on error 6125 only, it drops, one `ALTER TABLE ... DROP FOREIGN KEY` each, the foreign
   keys among the renamed tables whose referenced columns no unique index covers
   (`refusedForeignKeys()`, read from `information_schema`), logs them on the `upgrade` channel, and
   makes the rename again. No row and no index is touched; keys to a unique column
   (`entities`, `reader`) and every key on a server that accepts them stay. A step that stops
   between the drops and the rename leaves the 1.x tables under their names, and the next step's
   rename is refused again, drops the keys that are left and renames: it resumes, and after the
   rename nothing is asked again. Nothing assumes a key exists: the keys are read from
   `information_schema` when the server refuses, so a key to a unique column (new installs make
   `site._id` and `config._id` unique) stays, a key that is gone (dropped by hand or stripped by a
   host) is simply not there to drop, and any mix of the eight works. Pinned by
   `LegacyDataCopierTest::testAOneXSiteIsUpgradedWhateverStateItsForeignKeysAreIn`,
   `testTheForeignKeysOfTheOldTablesAreKeptWhereTheServerAcceptsThem` and
   `testAnInterruptedRemovalOfTheOldForeignKeysIsFinishedByTheNextStep`; `LegacyFixture` asks its
   own session to allow such keys while it builds the 1.x schema (8.4 refuses to create them) and
   puts the setting back before the code under test runs. Run these on `mysql:8.4`
   (`docs/agents/testing.md`).
3. **Verify**: a second keyset pass by `uuid` over the now immutable `legacy_<c>`, `VERIFY_BATCH`
   (2,000) uuids at a time, with its own cursor: the uuids that are neither in `idno_<c>` nor among the
   collection's rejects, by EXACT bytes, are copied or rejected by the same code as phase 1 (at most
   `BATCH` per batch). Rows written behind the copy cursor, during the rename, or lost from the new
   table are caught here. The config is computed again from `legacy_config` when its rows are not the
   ones phase 1 used.
4. **Convert**: a stored reference to another record is a public id (`uuid`) in a 1.x record, and is a
   record id (`_id`) from here on (`Idno\Upgrade\References\`; the code runs without the legacy
   application and takes no `Idno::site()`). It starts when the verify pass has ended, one collection at a
   time in the order `config`, `reader`, `site`, `entities`, with its own cursor, `convert_cursor` (NULL: not
   started; `''`: the start; `>uuid` while in progress; `=`: done; on `entities` a letter before the `>`
   says what the files of the batches before were: `n` none looked for yet, `w` looked for and none found,
   `f` some found). A batch is one transaction, and a batch of `entities` reads at most `BATCH` rows and
   the memory budget's worth (never a table). A site whose upgrade already completed is never converted.
   What is converted, in `ReferenceFields::all()` (one entry each: class, field, shape, new key, kind of
   record the value must name):

   | field | shape | becomes | old key | not matched |
   |---|---|---|---|---|
   | `owner` (every class but User and RemoteUser, and the records 1.9 keeps for the site itself: closed-account marks, reserved handles, moderation records, whose owner is an address of the site) | scalar | the member's id (and the `owner` column, by `RecordIndex::owner()`, the code the save path uses) | the same key | kept, listed |
   | `access` | scalar | the member's or group's id; `PUBLIC`, `SITE` and the words 1.9 stored on the records it keeps for the site itself (`ACCOUNT_RECORD`, `MODERATION`) stay | the same key | kept, listed |
   | `read`, `write`, `admin` of an access group | list | ids, in order | the same key | the entry kept, listed |
   | `following` of a member | map | the keys by id, same order and shape (the 2014 list of public ids has its values converted) | the same key | the entry kept under its public id, listed |
   | `invited_by` of an invitation | scalar | the member's id | the same key | kept, listed |
   | `object_context_uuid` of a Like | scalar | `object_context_id` (a post, a member or an annotated page) | removed: the 1.x table holds it, and a reader prefers the new key | kept, listed |
   | `user_uuid` of an ActivityPub follower, of an IndiePub issued token | scalar | `user_id` | removed, as above | kept, listed |
   | `account_uuid` of a reserved handle | scalar | `account_id` | removed, as above | kept, NOT listed: the account was deleted, which is what a reserved handle is for |
   | `annotations[*].owner_url` of a comment the site made (`made_here`, or, on an older record, a `permalink` equal to its key), where the address is a member's profile address (`/profile/<handle>`) under the site's address or a previous one, `http` or `https` | map | `owner_id` (the member's id); the stored `owner_url` and `owner_image` are removed, `owner_name`, the key and `permalink` stay | the same key | kept as it was, listed under `annotations.owner_url`: the handle names no open account, more than one (case-folded) or an account made after the comment, or the address is not a profile address. The host is compared as written (case-sensitively, `www.` is not folded) and nothing is guessed; a comment with no time is matched as if it were made after the account |
   | `banned_by` of a member | scalar | the id of the administrator who banned the member | the same key | kept, NOT listed: the administrator may have been deleted since |
   | `pubsub_secrets` of a member (keys only) | map | the keys, the public ids of the members followed, become ids; every value (the secret) is kept as it was | the same key | the entry kept under its public id, listed (the key, never the secret) |
   | the closed accounts: the setting `closed_accounts`, the 1.9 marks (records of `Idno\Entities\ClosedAccount`, `account_uuid`), and the members whose own `account_closed` is set (`ClosedAccounts`) | | `closed_account_ids` gains the id of each, and `closed_accounts` the public id, BEFORE any owner is rewritten, so a closed account's posts (also those of an account whose deletion was still running) are never readable in between; nothing is removed from either | `closed_accounts` is kept: closing and reopening an account rebuild the ids from it. The marks are LEFT AS THEY WERE (nothing reads them: their class is not part of this code) | a public id that names no member is listed |
   | `pubsub_pending` of a member | serialized | cleared: a wait for a hub expires in a day | removed | |
   | a stored file's `attached_entity` | | `attached_entity_id`, the id of the post that attaches it, written in the file's `.data` through `FileStore::updateMetadata()` | KEPT (the way back to 1.x reads it) | see below |

   **A record of a class this code does not have is kept as it is.** The upgrade converts `owner` and `access` on every record (they are what every record has) and the fields above on the classes they name; a record of any other class (a plugin that is not part of this code, or one a site no longer has) is never dropped and keeps any other field byte for byte; its `owner` and `access` ARE converted, and are listed when they name no record (except the records 1.9 keeps for the site itself, whose owner is an address of the site). Its fields that name members or posts by public id are NOT converted. The marks of 1.9's closed accounts are such records: nothing reads them, and the stored sets above hold what they meant. A deletion that was still running carries on: the member keeps `account_removing_until` and `account_removing_by` (same names), the queued `account/remove` event is moved to `account_id` by the queue drain, and the account is in the closed sets meanwhile.

   **The Moderation plugin's records** (`ModerationCase`, `Report`, `LogEntry`; `ReferenceFields::CASE`, `REPORT`, `LOG_ENTRY`) keep their 1.9 field names and now hold record ids. Their `owner` is `<site>moderation` and their `access` `MODERATION` on a site that was upgraded (not converted, not listed: they belong to the site); new records have the word `MODERATION` as owner.

   | field | shape | becomes | when it names nothing |
   |---|---|---|---|
   | case `target_uuid` | scalar, kind `any` | the id of the post, or of the member (a profile case) | kept, NOT listed: the post or member may be deleted since |
   | case `subject_uuid`, `resolved_by` | scalar | the member's id | the same |
   | case `notes[*].by` | list of maps (`LIST_OF_MAPS`, `sub: by`) | the administrator's id; the rest of the note stays | the same |
   | report `reporter_uuid`; log entry `actor_uuid`, `subject_uuid` | scalar | the member's id | the same |
   | case `target_local` | derived (`ModerationCases`) | a comment was named by its address on the post; it is now named by its id (the end of `.../annotations/<id>`). A value that is already an id stays | not a comment's address: kept |
   | case `kept_comment.local` | not converted | the key the removed comment was stored under, as it was (an address on an upgraded post): a restore puts the comment back under it, so the site still counts it as its own | |
   | case `target_key` | derived | `sha1(type "\n" id "\n" comment id)`, made again only when `target_uuid` was converted | kept with an unconverted target |
   | case `reviewed_mailed` | derived | the keys were `sha1(reporter's public id)`; they are now `sha1(reporter's record id)`. A hash is compared with the hash of every member's public id (`MemberDirectory::idOfPublicIdHash()`, read once a run, for a case that has the field) | a hash that is no member's (a reporter who was deleted) is kept as it was |
   | case `kept_comment.annotation` | the comment's author | `owner_id` of the member, as the comments of a post are (`AnnotationAuthors`) | kept as it was |

   A 1.9 comment whose author the upgrade could not match to one member keeps its `owner_url` and is listed as unresolved. The Moderation plugin then treats it as a comment from another site: a new report of it has no member to name and Ban is not offered for it; an administrator can still dismiss or remove it.

   `snapshot.url`, `snapshot.author_url` and `subject_url` are what was shown when the thing was reported: they stay as they were. `IdnoPlugins\Portfolios\Portfolio` `items` (a list of posts, in order) is converted to the posts' record ids like any other list of references (`ReferenceFields::PORTFOLIO`, quiet: a value that names no post, such as a post that was deleted, is left as it was and not listed; the portfolio's page lists nothing for it). A portfolio's `owner` is converted with the other owners. Video and Atmosphere hold no reference to a local record (Atmosphere's are `at://` addresses and an id already). The ban fields (`banned`, `ban_reason`, `ban_hides_profile`) are 1.x's and are kept as they are; `banned_by` is converted to the administrator's record id like the other references (the table above). A member banned on a 1.x site stays banned after `idno:upgrade`: every rule of "Bans and takedowns" in `docs/agents/security.md` applies to them, and a ban is lifted by `User::unban()`.

   A comment's author is matched by `ReferenceMap::memberIdForProfileUrl()` (both factories: `lookUp()` for the SQL copy and `lookUpInStore()` for the import; `DocumentReferences::convert()` takes the `SiteAddresses`, built without the legacy application by `KnownAddresses` from the boot `url`, `previous_addresses` and the stored `url` setting): the address must be EXACTLY `<an address of the site, http or https>profile/<handle>` and the handle (`MemberDirectory`, read once a run from the members) must be one account's, compared case-folded, open (not in `closed_account_ids`) and made before the comment. Only a record that has comments pays for the directory.

   A value matches a record only when its `uuid` is EXACTLY the value (the database joins on `uuid`, 100
   values a statement, and PHP then accepts the row only when the bytes are equal: a value that differs
   in case, in scheme or in a trailing slash is not a match, and neither is one that names two records).
   The record must also be of the kind the field names (an owner is a member, an access is a member or a
   group, a follower's member is a member; a like's target may be any record, and the post that attaches a file is not checked). A value that matches no record, or one
   of the wrong kind, is left exactly as it was and written to `idno_upgrade_unresolved` (`collection`,
   `record_id`, `field`, `value`: a row for each field and value of a record, once); nothing is deleted or
   guessed. `LegacyTables::unresolvedCount()` and `unresolved($limit)` give the count and the first rows,
   with every control character replaced and the length bounded; the console (`idno:upgrade`, `--status`)
   prints the count and the first twenty, the legacy tables page the count and the first hundred, escaped.

   Files: the stored files are in the upload directory, in the folder `file_path_host` names, else the
   host of the site's `url` (`UploadedFiles`; the boot configuration's value, then the stored setting, then
   the `url`s). The pass over `entities` looks, for each post that names attachments (`attachments[]._id`,
   and for a Photo its `thumbs_*[].id` and `thumbnail*_id`), for those files. A file that is not there is
   counted, not an error (files get lost); a file that already names another post is left and listed. When
   the pass ends and the folder held NONE of the files the posts name, the conversion stops with
   `PublicMessage::uploadsNotFound()` (set `file_path_host` or `IDNO_FILE_PATH_HOST`, check `uploadpath`)
   and writes nothing to the files; the next step reads the pass again, which writes nothing more to the
   records it already converted. The same stop is made BEFORE the phase starts (`LegacyDataCopier::filesRefused()`):
   a sample of `SAMPLE` (50) posts that attach files (25 from each end of the `uuid` keyset, one `like` over
   `idno_entities.data` each) is read, and when none of their files is in the folder nothing is converted at all
   (the convert cursors stay unset). The way through is deliberate and means "do not refuse", not "do not
   convert": `idno:upgrade --without-files` (`LegacyDataCopier::withoutFiles()`) skips both stops, marks every
   file that IS in the folder as usual, and adds the number of files that are not to the setting
   `files_not_converted` (`ReferenceConverter::UNCONVERTED`) in the same transaction as the records, so the
   count is exact however often the phase is interrupted. A file that carries no mark (a released 1.x file has
   none until it is converted) is served to anyone who has its address, so the texts say so: a file put in the
   folder later is public until `idno:upgrade --convert-files` has run. That command
   (`LegacyDataCopier::convertFiles()`, only on a completed upgrade, under the upgrade lock) runs the `entities`
   pass again for the files alone (no record is written: `ReferenceConverter::writeRecords(false)`, so a save
   made meanwhile is never overwritten), marks the files now found, and sets `files_not_converted` to the files
   still missing; it can be repeated, and answers with the upload-folder stop when posts attach files and none
   is found. A file whose own `attached_entity` names another post that exists is left to that post
   (`FileMetadataConverter::ELSEWHERE`). `idno:upgrade` and `--status` print the count while it is not zero. The
   web upgrade page has no such choice: the folder is chosen by configuration. The first time a file is found in a folder the configuration did not
   name, the folder is stored as the `file_path_host` setting. At most `FILE_OPERATIONS` (100) files are
   read or written in a batch, so a step stays inside the web request's time.

   The conversion is idempotent: a document with nothing to change is not written, and a second full run
   writes nothing (`ConversionTally::writes()` is the count the test reads). A written row is read back
   and its hash compared. `UpgradeRunner` prints each pass's counts.

   What reads the queue's events written before the upgrade is `Idno\Queue\LegacyQueueDrain` (see
   `queue.md`): the same conversion, by the exact public id.

   Pinned by `Tests/Unit/Upgrade/DocumentReferencesTest`, `AttachedFilesTest` and
   `Tests/Upgrade/ReferenceConversionTest`, which proves the data by what is stored, and the site's
   behaviour (an owner edits, a member of a group reads, a visitor does not, a closed account's posts stay
   hidden, the file of a members-only post is closed to a visitor).
5. **Complete**: `completed_at` is written for every collection. `UpgradeProgress::complete` is true
   exactly then.

What it guarantees:

- `step($deadline)` (`microtime(true)`) takes `Idno\Upgrade\UpgradeLock` without waiting (another
  process holding it: `progress()` is returned and nothing is done), works until the deadline or
  completion, always finishes the batch it started, and checks the deadline only between batches:
  with a deadline already past it does exactly one unit of work (a batch, the config, the rename or
  the completion). `progress()` gives an `Idno\Upgrade\UpgradeProgress`: per collection source (the
  count when the upgrade began), copied, rejected, done; `complete`; `error`; and `phase`
  (`NOT_STARTED`, `COPYING`, `VERIFYING`, `CONVERTING`, `COMPLETE`; "stopped" is `error !== null`), and
  `noLegacyDatabase`: no table of `LEGACY_TABLES` under either name and no upgrade begun, in which case
  `step()` writes nothing at all (not even a progress row; `idno_settings` untouched); and `notice`,
  set only on the progress `step()` returns when its rename waited and gave up.
  `legacySchemaVersion()` is the `schema` row of `versions`, or of `legacy_versions` after the rename,
  or null. `completion()` is null when no upgrade has begun (no progress row), false while one runs,
  true once complete: ONE statement on `idno_upgrade_progress` (which must exist), for the schema gate. `step()` leaves the lock as it found it: when its caller already holds the lock, it works
  under it and does not release it.
- Bounded: no statement in a step reads a whole 1.x table, except one `COUNT(*)` per collection when
  its progress row is made (`source_rows`, display only). Every other read of a 1.x table is a LIMIT on
  a range of its `uuid` primary key, or a list of primary-key values; the config table is read with
  `LIMIT 1001` (a site keeps its configuration in one row; more than 1,000 rows stops the upgrade with
  a message). `testNoStatementReadsAOneXTableUnbounded` checks every statement of a whole upgrade.
- Batches: at most `BATCH` (500) rows and about `BATCH_BYTES` (8 MiB) of contents and search text,
  less when `memory_limit` leaves less than six times that free; a single row too large for the
  memory left stops the upgrade with a message (raise `memory_limit`). Each batch is ONE transaction:
  it locks the collection's progress row (`FOR UPDATE`, reading its cursor from the database), checks
  that its connection still holds the lock (`IS_USED_LOCK() = CONNECTION_ID()`: a named lock belongs to
  a session, and a reconnected session holds nothing), inserts the rows, verifies them, writes the
  rejects and moves the counts and the cursor. Every value is bound; a row too large for one statement
  (`max_allowed_packet`) has its search text written by a second statement, and a document too large
  on its own stops the upgrade with a message saying to raise the setting.
- Collations: a 1.x table may be `utf8`/`utf8mb3` `general_ci` as shipped, or converted to `utf8mb4`
  in any collation. Every comparison of a 1.x column with a bound value converts the value to the
  column's own character set and collation (`convert(? using <charset>) collate <collation>`, read from
  `information_schema`), so the primary key's range is used; no 1.x column is ever compared with a
  column of another table. Whether a row is accounted for is decided in PHP by the exact bytes of its
  uuid. `testOneXTablesConvertedToUtf8mb4AreCopied` runs the whole copy on converted tables.
- A copied row: `id` = `_id`, `uuid`, `type` = `TypeMap::typeFor(entity_subtype)`, `owner`,
  `publish_status` from the 1.x columns; `created` the document's top-level `created` when it is a
  timestamp by `RecordIndex::created()`'s rule (what a save would write), otherwise the 1.x column's
  instant (read without decoding the whole document); `data` = `contents` byte for byte; `search` the
  `_search` row's text, or ''.
- Verification: each inserted row's columns and the SHA-256 of its `data` and `search`, read back from
  the database, must equal the source's; any difference rolls the batch back, is stored (public error
  `PublicMessage::stopped()`, the message naming the record as `error_detail`), logged and thrown
  (`\UnexpectedValueException`). Every exception a step throws is stored the same way.
- Rejects (`idno_upgrade_rejects`, indexed on `(collection, legacy_uuid)`, with the row's exact
  `contents` bytes and a reason of at most 255 characters): contents not valid UTF-8, not JSON,
  nested deeper than PHP's 512 levels, not an object or array, or a row the database refuses
  (`Dialect::isRefusedData()`, except lock waits and deadlocks, which are thrown and retried by the
  next step): a document its JSON functions refuse (too deep: MySQL allows 100 nested objects or arrays, MariaDB 31), a
  value a generated column cannot hold, an `_id` that is that of a copied row, or a `uuid` equal to a
  copied row's under the new collation (`utf8mb4_unicode_520_ci`: `…/straße` and `…/strasse` were
  different in 1.x). Of two such rows the one copied first is kept: in the copy pass the first in the
  1.x table's `uuid` order (`utf8_general_ci` sorts `ß` as `s`, so `…/straße` before `…/strasse`); a row
  written behind the cursor is reached by the verify pass and is the reject. A batch that hits a
  refusal is redone row by row under savepoints: the good rows are copied, exactly the refused ones
  are rejects. Nothing that is not JSON the engine accepts is ever left in `data` (a `JSON_VALID()`
  check after the insert is defence in depth: with the core indexed fields the generated columns
  refuse such documents first).
- `config` (`ConfigCopier`): one transaction recomputes `idno_settings` and the config rejects: the
  newest row (the 1.x `created` column, then the greatest uuid) whose contents are a document
  `SettingsRecordStore::rowsOf()` can hold becomes the settings (written directly, no defaults, but for `Idno\Upgrade\RetiredHub::without()`, which empties a `hub` that is the address 1.x filled in for every site, and for two additions: `Idno\Upgrade\HomepageTypesPlugin::added()` appends `HomepageTypes`
  to the stored `plugins` when `default_feed_content` is a non-empty list, then `Idno\Upgrade\LegacyPagesPlugin::added()` appends `LegacyPages` for every site. Both go through
  `Idno\Upgrade\StoredPlugins::with()`, given the boot configuration, so the site runs every plugin it ran before: a site with no stored list (or an empty one), which ran on the
  defaults (`Idno\Core\Config::INITIAL_PLUGINS`, the boot `initial_plugins` and `default_plugins`), gets the defaults written with the plugin, and the plugin is put past the end
  of a boot `plugins` list, which `Config::loadIniFiles()` lays over the stored list entry by entry (the places in between hold the boot list's own names; `Tests/Unit/Upgrade/StoredPluginsTest`). (`LegacyPages` is the plugin that serves a 1.x plugin's
  `Idno\Common\Page` classes: a site from 1.x keeps its plugins' pages; the one place core names that plugin; settings enter the new schema only here and in the
  MongoDB import, never on a later `idno:upgrade`, so an administrator who switches it off keeps it off: `UpgradeEndToEndTest::testAPluginTheAdministratorSwitchedOffAfterTheUpgradeStaysOff`), and the read-back and the verify pass's recompute hold the document with them; the choice's entries are copied as they are: a slug saved from a page in another language is read through the content types' names in every language when the home page is drawn (`ContentType::categoryTitleToClasses()`), because the content types are not known while the upgrade runs, and the form's next save stores the English slug); the
  other valid rows are rejects `superseded configuration`, an invalid one gets its reason
  (`cannot be the settings: ...`). With none usable the settings stay empty. The settings are each
  key's value re-encoded by `json_encode()`, as a save writes them; the 1.x row stays in `legacy_config`.
- Impossible states stop the upgrade with a stored error that says what was found, and nothing else is
  written, in this step and every later one, and it is never `complete`: in the verify phase (marked
  ready and the renamed `entities` tables there: only the rename makes them, since a `legacy_` table
  beside its 1.x one blocks marking ready) tables under 1.x names again, created by an old process
  after the rename (`PublicMessage::recreatedAfterRename()`: the `legacy_` tables are the site's
  original data and must be kept; stop the process; remove the newly created old-name tables; checked
  before the two rules after it, which would otherwise read it as a rename still to do or a database
  renamed by halves); some 1.x tables renamed and some not; tables renamed before the copy was marked
  ready; or a source the upgrade began with that is
  no longer there under the name the phase reads (`<c>` while copying or before the rename,
  `legacy_<c>` while verifying, `config`/`legacy_config` included). A collection's progress row records
  whether its 1.x table existed when the row was made (`source_existed`): a collection this site never
  had (no `reader` tables, say) is copied as empty and needs no table later; one whose table existed
  and then vanished is the impossible state, and so is one whose table did NOT exist and whose
  `legacy_<c>` exists in the verify pass (it appeared during the upgrade, created by an old-version
  process, and was renamed with the others, but the verify pass never reads it: its rows would be
  lost); that is checked when a step starts in the verify phase and right after the rename. The
  error is a `PublicMessage` naming only tables of `LEGACY_TABLES`. When there is no progress row to
  store it in (the tables were renamed before any step), `progress()` finds it from the tables alone
  and reports it, and `step()` returns it: an impossible state is never silent. `ConfigCopier` never
  deletes the settings unless it has a readable config table and has read it (it throws without one).
- Not detected: a 1.x row CHANGED after it was copied (its uuid is accounted for). Whoever runs the
  upgrade must stop every process of the old version first.
- `UpgradeLock`: on MySQL and MariaDB the named lock `idno_upgrade_` + the first 16 hex digits of the
  SHA-1 of the database name (`GET_LOCK(name, 0)`); `acquire()` never takes it on a session that holds
  it and `release()` releases until the session holds it no more (GET_LOCK is re-entrant); on SQLite an
  exclusive non-blocking `flock()` on `<database file>.upgrade.lock` (an in-memory database always gets
  it). `holds()` asks the server.
- Tests: `Tests\Upgrade\LegacyFixture` makes a private 1.x database (`create($purpose, $schema,
  $collation)`: the fixture schema `Tests/Upgrade/fixtures/mysql-schema-2020120301.sql`, with
  `2026111401` also `mysql-upgrade-2026111401.sql`, with a collation every table converted to utf8mb4),
  `insert()` writes a record laid out as 1.x `saveRecord()` did, `insertMany()` many small ones, and
  `prepareNewSchema()` prepares it as the upgrade will (the migrations, then
  `IndexedFields::reconcileDirectory()` of `Idno/`). `Tests/Upgrade/LegacyDataCopierTest` runs on
  MySQL and MariaDB and skips on an SQLite rig; run it on both servers
  (`IDNO_RIG_MYSQL_IMAGE=mariadb:10.6 composer test:up:mysql`) after changing the copier.
  `Tests/Unit/Upgrade/` pins the SQLite lock and `DocumentCheck`.

#### The legacy tables

A completed upgrade leaves the 1.x tables renamed `legacy_<name>` (the whole old database), the
rejects (`idno_upgrade_rejects`, with each row's contents) and the progress rows. Nothing deletes
them automatically. `Idno\Upgrade\LegacyTables` (a public container service: the admin menu's template helper
fetches it with `Idno::container()->get()`; built from the `BootConfig` and service closures of the
connection, the `SchemaCatalog`, the `LegacyDataCopier` and the `Dialect`, fetched only when needed,
and nothing at all on a site whose database is not SQL, where every list is empty and `drop()` is 0):

- `names()`: the `legacy_` + `LEGACY_TABLES` tables that exist, from the catalog (no statement beyond
  the catalog's one, which the gate has read); `present()`: the same with APPROXIMATE row counts (on
  MySQL/MariaDB the engine's estimate, `information_schema.tables.table_rows`, ONE statement for all;
  `COUNT(*)` each on SQLite, where there are none in practice), shown as approximate by the page and
  the console; `oneXBesideCompletedUpgrade()`: the gate's predicate on the catalog and
  `completion()`; `deletable()`: complete and not that (the one decision whether the page shows its delete form); `lastDropped()`: what the last `drop()`
  removed;
  `rejects($limit = 100, $offset = 0)`: `n`, `collection`, `legacy_uuid`, `reason` (never `contents`),
  ordered by `n`, limit 1 to `MAX_LIMIT` (1,000); `rejectCount()`; `reappeared()`: 1.x-named tables an
  old process recreated after completion (`LegacyDataCopier::reappearedTables()`, MySQL/MariaDB only,
  asked only when the catalog lists a 1.x name); `isComplete()`: `LegacyDataCopier::completion()`.
  `unresolvedCount()` and `unresolved($limit)`: the references the conversion left as they were
  (`idno_upgrade_unresolved`, see phase 4), never deleted.
- `worthShowing()` (the admin menu entry): no statement when legacy tables exist; else ONE
  (a probe of `idno_upgrade_rejects` and `idno_upgrade_unresolved`); and only when the catalog lists a 1.x table name,
  what `reappeared()` costs (three).
- `drop()`: forgets the catalog; refuses with a `\LogicException` whose message is
  `PublicMessage::oneXBesideCompletedUpgrade()` when the 1.x `entities` tables are back beside the
  complete upgrade (`idno:upgrade --drop-legacy` runs while the gate is closed, so the guard is in
  `drop()` itself); with no legacy table returns 0; otherwise refuses with a `\LogicException`
  (nothing dropped) unless the upgrade is complete; then drops exactly the
  `legacy_` + `LEGACY_TABLES` tables, the `_metadata`/`_search` tables first (their foreign keys
  reference `<c>`), ONE `DROP TABLE IF EXISTS` each, foreign-key checks left on (the same on MySQL 8
  and MariaDB 10.6); forgets the catalog again and returns how many it removed (tables that existed
  when it started). A failure part-way is thrown and leaves the rest; the next `drop()` finishes,
  except when a table outside the fourteen has a foreign key into a legacy table (a 1.x plugin's table
  that referenced `entities` followed the rename): that refusal (MySQL 3730, MariaDB 1451/1217, DBAL's
  `ForeignKeyConstraintViolationException`) is thrown as `Idno\Upgrade\LegacyTableReferenced`, naming
  the table and the referencing `<table>.<constraint>`s; the page logs it and tells the admin a table
  outside the fourteen refers to a legacy table and must be dealt with first; the console prints it. Never dropped: the rejects, the progress rows, the
  reappeared tables, any other `legacy_` table (`legacy_other`).
- `/admin/legacytables` (`Idno\Http\Controller\LegacyTablesController`, `idno_admin_legacytables` for the GET and `idno_admin_legacytables_delete` for the POST,
  both `settingsPage: true` under the class's `ROLE_ADMIN`; the form token is the lifecycle's, checked before the gate; the page class `Idno\Pages\Admin\LegacyTables` is deleted; the controller, `Idno\Http\Controller\LegacyTablesController`, holds the logic and takes
  `Idno\Upgrade\LegacyTables` as a service closure, `SessionMessages`, `SiteAddresses`, `TemplateTranslation` and the logger as a closure; templates
  `templates/default/admin/legacytables.html.twig`, `templates/classic/admin/legacytables.tpl.php` and the shared `admin/legacytables/body`, which escapes every value from the database): GET (admins)
  changes nothing and lists the tables with their approximate counts (with the 1.x `entities` tables back beside the upgrade: no delete form, and the gate's message instead; the gate is closed then,
  so the page is reached only in a process whose legacy application booted anyway), the rejects (`PAGE_SIZE` 100 a page; `?offset=` is read as text and is the first page unless it is a whole number
  before the last reject), the reappeared tables with what they are, or an empty state. POST: only `confirm` exactly `delete` (read as text: a list is not it) acts, and then the first rule that applies
  decides: the 1.x `entities` tables back beside the upgrade, no legacy tables, an upgrade that is not complete, or `drop()`; every outcome is a session message (what was deleted, or why nothing was) and
  a redirect to the page. The admin menu entry (both menus: `templates/default/admin/menu.html.twig` through the function `legacy_tables_in_menu()`, `templates/classic/admin/menu.tpl.php` through the same
  helper) is `LegacyTemplateHelpers::legacyTablesInMenu()`, which holds the rule and its once-per-request memo: false without a statement unless a signed-in administrator is viewing (the admin shell also draws
  the menu on the 403 page of an `/admin` URL); else `LegacyTables::worthShowing()`, and a failure is logged and means no entry. On an SQLite site (or one whose database is not SQL) the route exists, the entry
  never appears, and the page shows the empty state. Held by `AdminLegacyTablesTest`, the golden `admin-legacytables`, and the settings-pages matrix.
- `idno:upgrade --drop-legacy` (no migration, no copy, no index: only this): the 1.x `entities`
  tables back beside the completed upgrade → the gate's message on stderr, exit 1 (with or without
  `--yes`); nothing there → `Nothing
  to delete: there are no legacy tables.`, exit 0; upgrade not complete → a line on stderr, exit 1;
  without `--yes` → the tables with `about <n> rows` on stdout, `Nothing was deleted. ...` on stderr,
  exit 1; with `--yes` → `Deleted <n> legacy tables: ...` and how many rejects are kept, exit 0 (a
  failure: stderr, exit 1). `--yes` without `--drop-legacy`, or `--drop-legacy` with `--status`, does
  nothing and exits 1.
- Tests: `Tests/Upgrade/LegacyTablesTest` (a completed `LegacyFixture` upgrade, MySQL and MariaDB;
  skips on SQLite), `Tests/Unit/Upgrade/LegacyTablesTest` (a site whose database is not SQL: nothing fetched; SQLite: empty,
  statement costs, the drop rules), `Tests/Characterisation/AdminLegacyTablesTest` (the rig site: who
  gets the page, its empty state, no menu entry, POSTs without a token or the confirmation; it logs in
  over HTTP), `UpgradeEndToEndTest::testTheAdminReviewsAndDeletesTheLegacyTables` (an upgraded site
  in the Idno 2026 look: the entry, the list, escaping, the delete) and
  `testTheConsoleDeletesTheLegacyTablesOnlyWhenToldTo`, `Tests/Kernel/UpgradeCommandTest`; the guard
  beside a restored 1.x site in `LegacyTablesTest::testDropRefusesWhenTheOneXEntitiesTablesAreBackBesideACompletedUpgrade`
  and, through every entry point and the console's `--drop-legacy`,
  `UpgradeEndToEndTest::testTheOneXEntitiesTablesBackBesideACompletedUpgradeCloseTheSite`; the foreign
  key from another table in `LegacyTablesTest::testADropBlockedByAForeignKeyFromAnotherTableIsExplained`.

#### Importing a MongoDB site

`php bin/console idno:import:mongo` (`Idno\Console\ImportMongoCommand`) runs `Idno\Upgrade\Mongo\MongoImporter`
from a MongoDB database (`MongoSource`) into a NEW, EMPTY SQL database, and copies the GridFS files
into a `FileStore`. It reads MongoDB with the `mongodb` extension ALONE (`ExtMongoSource` on
`MongoDB\Driver\Manager`): nothing of it may use the `mongodb/mongodb` library (`MongoDB\Client`,
`MongoDB\Collection`, `MongoDB\GridFS`), which a site moving off MongoDB need not have (the library is not a dependency of Idno at all). A
site configured for MongoDB never boots the legacy application (the schema gate holds it closed:
`SchemaStatus::MongoRetired`), and this command is how it leaves MongoDB: it runs with the gate closed,
without the line the console prints for other commands, as `idno:upgrade` does. It runs whether or
not the legacy application booted. Everything in `Idno/Upgrade/Mongo/` is built with new
(excluded from the container scan).

- The importer, in order: (1) the target must hold no table at all (`SchemaCatalog::tables()` is
  `[]`), else a `\RuntimeException` and nothing written; the source's collections are listed before
  anything is written (an unreachable MongoDB stops it there); (2) every migration but the newest
  (`SchemaMigrator::migrate(exceptLast: true)`), then the core declared indexes
  (`IndexedFields::reconcileDirectory()` of `Idno/`); (3) `entities`, `reader`, `site`, each in `_id`
  order, in transactions of 200: keys unescaped exactly as the old backend's `unsanitizeFields()` read them
  (`MongoDocument::unescapeKeys()`: sequential replacements, `%25` → `%` first, then `%24` → `$`, then
  `%2E` → `.`, so `a%252Eb` reads `a.b`; a key that changes moves after the others, as
  `unsanitizeFields()` left it; two keys becoming one is a reject), a non-empty `_id` and
  uuid required, saved through a `JsonRecordStore` with `ImportRecordDefaults` (fills in nothing:
  asking it for an id or a uuid is a `\LogicException`; `siteid` null), `AttributeTypeMap` and the
  site's quote normaliser (`Idno\Storage\QuoteNormaliser::normalise()`, a static pure function that
  needs no legacy application; `Language::uncurlQuotes()` delegates to it), so
  the search text is what the site's store writes; then read back and compared (`===`) with the
  document as the store writes it (`siteid` null and `owner` '' when empty): a difference is a
  `\RuntimeException`. A reject (`idno_upgrade_rejects`: `collection`, `legacy_uuid` (at most 255
  characters), `legacy_id` (36), `reason` (`RowWriter::reason()`), `contents` = the document's
  canonical Extended JSON): no plain form (`a value of type <class> cannot be imported`), no `_id`, no
  uuid, no JSON form, an `_id` or a uuid another imported record holds under the database's collation
  (found before the save, so a record is never replaced; of two, the smaller `_id` is kept), a record
  `RecordIndex` cannot index or the store refuses (too deep for the server's JSON functions, an
  `access` over 255 characters, ...). Each reject is logged (warning) and reported; (4) `config`: at most
  1000 documents; the one the backend loaded, as MongoDB answers the backend's own query
  (`MongoSource::loadedConfigurationId()`: `ExtMongoSource` runs `getAnyRecord('config')`'s
  `find({}, sort created -1, limit 1)`), becomes `idno_settings` (written as
  `SettingsRecordStore::rowsOf()` lays it out, no defaults but for `RetiredHub::without()`, `HomepageTypesPlugin::added()`, which appends `HomepageTypes` to the stored `plugins` for a non-empty `default_feed_content`, and `LegacyPagesPlugin::added()`, which appends `LegacyPages` for every site (both by `StoredPlugins::with()`, as for the copy); read back through a `SettingsRecordStore`, compared with the document including those additions);
  every other one is the reject `superseded configuration`; when that one cannot be the settings (no
  plain form, `rowsOf()` refuses it) the import STOPS saying why, never falling back to another; (5) files in `_id` order: `FileStore::storeAs()`
  under the file's own id, streamed through `ChunkStream` (one piece in memory), then checked: the bytes
  read equal the recorded length, the stored size, the md5 when GridFS recorded one, the SHA-256 of
  the stored bytes against the bytes read, the metadata (a file that fails is deleted from the store
  before the import stops); a file there already with the same length,
  metadata and bytes (md5, or SHA-256 against the source) is skipped; one with the same length and
  other bytes and no md5 stops the import (its source stream is spent); (6) the references, below;
  (7) counts: every collection's
  rows and rejects in the target must equal what was imported and rejected, and what was read must
  equal the source's count when the collection was begun (a site still writing stops it); (8) LAST the
  newest migration. Holding it back makes the target not "current" for the importer's own completion
  check and for `idno:upgrade --status`; it does NOT keep a site closed: a site whose config.ini named
  an unfinished or failed target would run that migration from its upgrade page and open on partial
  data. The protection is that config.ini names MongoDB until the command has exited 0; after a failure
  that touched the target (`MongoImporter::touchedTarget()`) the command prints on stderr, after the
  error, `ImportMongoCommand::INCOMPLETE` (the target is incomplete, must not be used, drop it and start
  again on a new, empty database). The import never cleans up a failed run: whoever runs it drops the
  target by hand (the database, or the SQLite file with its `-wal` and `-shm` files). Other collections are returned as `notImported` (names only).
- The importer reads the settings (`config`) BEFORE the records, and, when the source has any GridFS file, checks that the folder
  they go into can be named (`requireFilesFolder()`, the command's closure) before any record or file is imported: the message is the
  closure's own. A source with no files needs no folder: a post's attached files are then counted as missing. A file already in the
  store from an earlier run is compared with the source's with the marks the reference pass writes set aside (`attached_entity_id`, and
  `attached_entity` when the source's file has none); when it is the same file it is skipped and its metadata is put back to the source's
  (`FileStore::replaceMetadata()`), so the marks are decided afresh by this run's pass, and a repeat import (after a failed pass or into a
  new database) ends as one run.
- The second pass (`Idno\Upgrade\Mongo\ImportedReferences`, step 6) gives the imported site the shape an upgraded 1.x
  site has (see "The conversion of stored references" above): every reference between records becomes a
  record id, with the SAME field list (`ReferenceFields`, `DocumentReferences::convert()`: nothing is
  forked), and the files the posts attach are marked. The first pass is unchanged (save, read back,
  compare with the source): conversion is a pass of its own so that comparison stays exact. It uses the
  `RecordStore` and the connection only, so it runs on SQLite as on MySQL and MariaDB. In order: (a)
  `closed_account_ids` gains the id of each closed account (the setting `closed_accounts`, the 1.9 marks and the members' own `account_closed`, `ClosedAccounts`) and `closed_accounts` its public id, BEFORE any owner is
  rewritten (an address that names no member is listed; the marks are left as they were, as in the upgrade); (b)
  for `entities`, `reader` and `site`, each in the source's `_id` order (the source is read again, a page
  at a time, and only the ids are used: no collection is held in memory), a record is loaded by id from
  the store, converted over a `ReferenceMap::lookUpInStore()` map, saved only when something changed (so
  `created` and `updated` stay as they were, and so does the `created` column of a record that has no `created`: the save derives it from the time of the save, and the pass puts it back), read back and compared, in transactions of 200;
  `pubsub_pending` is cleared; (c) for a record of `entities`, each file it attaches (`AttachedFiles`) is
  marked through `FileMetadataConverter::outcome()` with `$markPublicId`: `attached_entity_id`, the post's
  id, and `attached_entity`, its public id, when the file has none (a MongoDB 1.x file has no mark: the
  reader and the way back read the address). A file whose own `attached_entity` names another post that
  exists is left to that post, a file already marked for another post is left and listed, and a file the
  store does not hold is counted, not an error (`ConversionTally`). A value that names no record, one of the
  wrong kind, or one that is not exactly a record's public id or id (a capital, a scheme, a trailing slash)
  is left exactly as it was and written to `idno_upgrade_unresolved`.
  `ReferenceMap::lookUpInStore()` asks `RecordStore::findByUuid('entities', ...)` and then `findById()`, one query
  per value, so `StoreLookups` keeps the answers for the run (the "names no record" ones too; a
  record's id, public id and class never change during the pass): at most 5,000 of them (a value is at
  most 255 bytes), all forgotten when it is full, and refilled by what is asked next. A match counts
  only when its `uuid` (or `_id`) has the same bytes as the value, whatever the column's collation;
  a record's class (`entity_subtype`) decides its kind, as the `type` column does for the upgrade.
  `UnresolvedReferences` lists a value once: the database finds the rows of the record and field that compare equal, and PHP
  accepts a row only when its value is `===` (MySQL and MariaDB's columns ignore case, accents and trailing spaces; SQLite's is exact); the table is made by the baseline
  migration on SQLite too. The pass is idempotent: a second run writes nothing (the test
  reads `ConversionTally::writes()`), so it is safe to run again; but a pass that failed or was
  interrupted leaves a target the import never marked complete, so the import is started again on a new,
  empty database, like any failure. `ImportMongoCommand` hands the importer the files' directory (when the
  command's own configuration does not name one): it is written as the setting `file_path_host` when the
  imported settings name none, and only when a file used the directory. The result carries `references`
  (records rewritten, files marked, files not in GridFS, files claimed, the number left unresolved and
  the first twenty, control characters replaced and values bounded: `UnresolvedReferences::first()`), which
  the command prints as `idno:upgrade` does.
- `ExtMongoSource::count()` (and `fileCount()`, `fs.files`) is exact: an `aggregate` with `$count`,
  which reads the documents, not the `count` command without a query, which answers from collection
  metadata that is wrong after an unclean shutdown of the server (the importer's check that "a site is
  still writing" would then stop every run). The source server must be MongoDB 3.6 or later (what the
  `mongodb` extension talks to); an older server's data is dumped and restored into a newer `mongod`
  first.
- `ExtMongoSource` reads documents and files a page at a time (constructor `$pageSize`, default 100:
  `_id` greater than the last read, sorted, limited, each page read whole), never through one
  long-lived cursor (it would idle on the server past its cursor timeout while a page is imported);
  documents whose `_id` is not an ObjectId come first, paged by skip. No message tells the user to
  change MongoDB (their only copy): a broken GridFS file (`ExtMongoSource::problem()`) says what is
  wrong, that nothing in MongoDB was changed, and to back it up (`mongodump`) before removing or
  repairing the file.
  `ObjectId` → its 24 hex digits, `UTCDateTime` → epoch seconds (int, rounded down),
  `Int64` → int; any other BSON object makes the document a reject (`document` null, `reason`). A
  file's metadata is `MongoDocument::fileMetadata()` (what `MongoDBFileSystem::findOne()` put in
  `$file->metadata`: keys unescaped, the `metadata` sub-document but `_id`, then every top-level field
  but `_id`/`metadata` over it, `filename` reduced to its base name; a `UTCDateTime` as its string);
  its stream yields the chunks in order of `n` (whatever order they are stored in), one fetched at a
  time (`batchSize` 1); a missing or duplicated chunk throws from the read (a missing last chunk shows
  as short bytes). A file whose `_id` is not an ObjectId, or whose metadata holds another BSON
  type, stops the import (the site could never serve it).
- The command: refuses (exit 1, before connecting) without the extension, a target, a source (the
  site's `dbstring`/`dbname`/`dbuser`/`dbpass`/`dbauthsrc` when its database is MongoDB, else
  `--source-uri` and `--source-db`) or an upload path (`--upload-path`, else `uploadpath`). A target
  URL is `mysql://` (or `mariadb://`) with a host and a database name, or `sqlite:///relative` /
  `sqlite:////absolute` (read with `ConnectionParameters::fromUrl()`; user and password
  percent-decoded); anything else is refused. A user and no password asks for it, hidden, on an
  interactive terminal. The files' directory: `--file-host`; else the boot `file_path_host`; else the
  imported configuration's `file_path_host`; else the host of the boot `url`, else of the imported
  `url`, with `www.` removed as `Config::pathHost()` removes it; with none, a `\RuntimeException` at the
  first file (no file written). Passwords (the target's, and the source's from the configuration or
  the URI) are never printed: a failure to connect to the target is a fixed line and the exception's
  class; so is any failure to parse the source's URI or to connect to or read from MongoDB (any
  `MongoDB\Driver\Exception\Exception`: the driver quotes the whole URI in some messages), with the
  detail on the `upgrade` log only, passwords replaced; every other message is printed and logged
  with each password replaced. The source's passwords come from `ImportMongoCommand::uriPasswords()`,
  a pattern on the user-info part (`parse_url()` fails on malformed URIs), raw and percent-decoded. On success it
  prints the counts, the collections not imported, the `config.ini` lines (`database`, `dbname`,
  `dbhost`, `dbport` when given, `dbuser`, `dbpass = "<the password you gave>"`, `filesystem = "local"`,
  `uploadpath`, and `file_path_host` when `--file-host` was given) and `Now run php bin/console
  idno:upgrade`; exit 0. For an SQLite target it then prints `Idno\Install\DatabaseChoice::sqliteOwnershipNotes()`.
- Tests: `Tests/Unit/Upgrade/Mongo/` (`MongoDocumentTest`; `MongoImporterTest`, the importer's contract
  `Tests/Import/Contract/MongoImporterContract` on an SQLite file with an `ArrayMongoSource`, plus a 64
  MiB file imported under `memory_limit=32M` in a subprocess, `import_large_file.php`, on the local
  Flysystem adapter), `Tests/Unit/Storage/ConnectionFactoryTest`, `Tests/Import/MongoImporterMySqlTest`
  (the same contract on a private MySQL or MariaDB database; skips on SQLite) and
  `Tests/Import/MongoImportEndToEndTest` (and the contract's reference cases, which prove by what is stored: records, settings, files' metadata, the list, and a walk that finds no stored public id of a local record unless it is on purpose; `Tests/Unit/Upgrade/ReferenceMapStoreTest`, `UnresolvedReferencesTest`): the site captured from the 1.x MongoDB backend before it was
  removed (`Tests/Import/fixtures/mongo-site.ndjson`, every document as canonical Extended JSON, and
  `expected.php`, what the backend returned; they cannot be regenerated, because the backend and the
  script that captured them are gone: edit them by hand, or add documents with the driver in the
  test, as it does) loaded into a
  private MongoDB database, the command run in a subprocess configured for MongoDB, the records and
  files compared, the imported site served (`php -S`, after `idno:upgrade`); on top of the fixture it
  adds with the driver documents holding a Binary, a Decimal128 and a Regex (rejects), dates before and
  after 1970, an Int64, `{"0":..,"1":..}` and `{}`, files with chunks out of order and of length 0, and
  per case a file with a missing middle chunk, a duplicated chunk or a missing last chunk (each stops
  the command, leaves nothing of the file, and the target pending); it also checks pages of two and the
  configuration MongoDB's own query names. It needs the extension and
  `IDNO_TEST_MONGO_URL` (skips without the variable, fails with it and no extension).
  `composer test:mongo-import` (`Tests/rig/mongo-import.sh`) runs it in Docker: a `mongo:6` container
  with a throwaway password (no port published on the host: the containers share a network of their
  own) and a PHP 8.4 image with the extension (`Tests/rig/mongo-import.Dockerfile`) built around a COPY
  of the checkout (never the checkout itself, and without `.git`, `vendor/`, `.env` or the whole
  `configuration/` directory, so no local configuration or secret is baked into the kept image: the rig
  it starts writes the copy's own `configuration/config.ini`), and runs `Tests/Import` TWICE inside the
  PHP container (`Tests/rig/mongo-import-container.sh`): on the SQLite rig, then against a `mysql:8.0`
  container on the same network, set up as CI's MySQL job sets its database up (the container has no
  Docker, so the rig's MySQL mode cannot be used): `Tests/build/config_mysql.ini` as
  `configuration/config.ini` (user root, host the container's name), `idno:upgrade`, `php -S
  localhost:80` with `Tests/build/router.php`, bare PHPUnit (deprecations excluded); the test's target
  is then a private database of that server. Each run must RUN `MongoImportEndToEndTest`
  (`Tests/rig/mongo-import-check.php` reads PHPUnit's JUnit log and fails on a skip), so BSON-derived
  values reach MySQL's JSON functions too. It removes the
  containers, their volumes and the network whatever happens (also when interrupted), and the previous
  image when a build replaces it. The container (and the CI job `mongo-import`) have the `mongodb`
  extension and no `mongodb/mongodb` library: the import's subprocess, configured for MongoDB, boots
  the kernel with the gate closed and needs the extension only.

- A SITE ALREADY ON A BUCKET. `UploadedFiles` takes an optional `S3Client` (tests) and `isObjectStorage()`: the files are read and marked where they are (the same `<prefix>/<host>/a/b/c/d/<id>.file|.data` layout; nothing is copied or moved), including a site whose bucket is set by the old `IDNO_AWS_S3_*` or `CLOUDCUBE_*` names (`LegacyConfigLoader`). Before the files are converted `UploadedFiles::problem()` runs the `FilesCheck`; when the store has a problem and posts attach files, the upgrade stops with `PublicMessage::uploadsUnreachable()` and the reason on the `Detail:` line (the reason, not "files not found in the folder"), `--without-files` stays the way through, and `--convert-files` prints it and fails. `StoredStorageCredentials` removes `aws_key` and `aws_secret` from the stored settings (never printed); the report names it only when a value was removed and the boot configuration does not supply them, then telling the upgrader to set `aws_key` and `aws_secret` there. Tests: `Tests/Unit/Upgrade/FilesInABucketTest` (over `FakeS3`), `Tests/Upgrade/ReferenceConversionTest::testA1xSiteWithItsFilesInABucketUpgradesWithItsFilesInPlace` and its two neighbours (MySQL and MariaDB).
