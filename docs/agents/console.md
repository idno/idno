# Console commands

Reference for Idno's coding agents and contributors. The core rules are in `AGENTS.md`; read this file before you change code in this area, and update it in the same change when behaviour changes. Cross-references name the file that holds the section.

### Console commands

The test rig's configuration enables `pedantic_mode`, which turns every reported PHP error into
an exception. On PHP versions that emit deprecations for legacy code, a plain `php bin/console`
there prints them, one becomes a warning ("headers already sent") and the console stops with
`Idno could not start: ...`. Run it as `composer console -- <command>` (or
`php -d error_reporting=22527 bin/console <command>`), for the same reason tests run through
`composer test`. Sites without `pedantic_mode` are not affected.

`composer console` stops a command after 300 seconds (Composer's process timeout). Start a long-running command, such as the queue worker (`service-event-queue`), with `php bin/console` (or `php -d error_reporting=22527 bin/console` on the rig), never through `composer console`.

The console's environment and debug flag come from the `APP_ENV` and `APP_DEBUG` environment
variables, through `Kernel::fromGlobals()`, e.g. `APP_ENV=test APP_DEBUG=1 php bin/console ...`.
Symfony's `--env`/`-e`, `--no-debug` and `--profile` options are listed by `--help` but have no
effect here. A legacy `ConsolePlugin` must not define options named `--env`/`-e`,
`--no-debug` or `--profile`: they are global options now.

`php bin/console list` shows Symfony's own commands (`cache:clear`, `debug:router`,
`debug:container`, ...) next to Idno's, in one application.

- **Adding a command (the new way)**: a class under `Idno/` that extends Symfony's
  `Command` and has the `#[Symfony\Component\Console\Attribute\AsCommand]` attribute,
  in a directory the container scans (`Idno/Console/` is the place; see
  `CodeFingerprint::SERVICE_DIRECTORIES`). It is autowired and autoconfigured, so it is
  tagged `console.command` and discovered automatically; take its dependencies in the
  constructor and put the work in `__invoke()` (or `execute()`). It must return an int.
  `Tests/Fixtures/ProbeCommand` (`idno:test:probe`, registered in `config/services_test.php`)
  is the test-environment-only example, pinned by `Tests/Kernel/ConsoleTest`; it is absent
  in `prod`. Console code may take a `Psr\Log\LoggerInterface` only when it never runs while
  the schema gate is closed: then the legacy application (which backs that logger) is not
  booted. Commands that must run then (`idno:upgrade`) take no logger and nothing of the legacy
  application.
- **`idno:install`** (`Idno\Console\InstallCommand`; the only Idno command that runs on a site with no
  configuration): the web installer's checks and result from a terminal. Every setting is an option
  (`--url`, `--site-title`, `--database`, `--sqlite-path`, `--db-name`, `--db-user`, `--db-host`,
  `--upload-path`, `--admin-name`, `--admin-handle`, `--admin-email`) or a line of `--manifest=<ini>`
  (`site_title`, `url`, `database`, `sqlite_path`, `mysql_name`, `mysql_user`, `mysql_pass`,
  `mysql_host`, `upload_path`, `admin_name`, `admin_handle`, `admin_email`); what is missing is asked
  for unless `--no-interaction`. A password is NEVER an option: the database's comes from the manifest,
  `--db-password-file` or a hidden prompt, the administrator's from `--admin-password-file`,
  `--admin-password-stdin` or a hidden prompt typed twice. It refuses (exit 1, nothing changed) when a
  configuration file exists or the environment names a database (the site is installed), a server check fails, `--url` is missing or not `http(s)://host[:port]/`
  with nothing after it (`SiteAddress::fromUrl()`; an http address on a host that is not local gets a
  note), the database is MongoDB, a value cannot be written, the database cannot be used, or it already holds an Idno
  site and `--use-existing` was not given (a 1.x site would be upgraded, and its old version could no longer use it); it writes
  `configuration/config.ini` with `ConfigFile::writeOnce()`, then runs `idno:upgrade` and (unless
  `--no-admin`, or the database already held a site) `idno:admin:create --password-stdin` in processes
  of their own (this one booted with no configuration), and prints who owns the files. Unlike the web
  installer it takes a path for the SQLite file and for uploads and an http address: whoever runs it
  has the server already.
- **`idno:admin:create`** (`Idno\Console\AdminCreateCommand`): the site's first administrator, through
  `Idno\Install\FirstAdministrator` (`--handle`, `--email`, `--name`, `--site-title`,
  `--password-file`, `--password-stdin`, or prompts). It needs the tables (it says to run `idno:upgrade`
  while the gate is closed), refuses once the site has an administrator, and removes the setup marker.
- **`idno:translations:check [locale] [--complete]`** (`Idno\Console\TranslationsCheckCommand`) checks the shipped catalogues (the core's and the bundled plugins') with `ShippedCatalogues::problems()`, prints each problem on a line of its own and exits 1 if there is one; `--complete` also requires every string to be translated and none fuzzy. **`idno:translations:mark-reviewed <locale> [--machine]`** (`TranslationsMarkReviewedCommand`) sets `X-Idno-Review` to `reviewed` (or `machine`) in every catalogue of the locale. **`idno:translations:sheet-export <locale> <file> [--context] [--force]`** and **`idno:translations:sheet-import <locale> <file>`** (`TranslationsSheetExportCommand`, `TranslationsSheetImportCommand`) write a language's review sheet and read a returned one back (`Idno\Translation\ReviewSheet`, `SheetCsv`; "Translation" in docs/agents/templates.md); the import exits 1 when it refuses any row and never changes the review mark. All of them read and write files only (they are in `RUN_BEFORE_INSTALLATION`, so they run on a site that is not installed, and while the schema gate is closed). See "Translation" (docs/agents/templates.md).
- **`idno:identifiers:convert-field <class> <field> [--refers-to=member|member-or-group|post|any] [--keys] [--dry-run]`** (`Idno\Console\ConvertFieldCommand`): for a third-party plugin's own stored references (the core's and the bundled plugins' are the upgrade's: `ReferenceFields`). It takes the record store and the resolver as service closures (the gate may be closed when the console lists commands) and is in `Application::NEED_THE_LEGACY_APPLICATION`. It reads the records of exactly that class (`entity_subtype`) `ConvertFieldCommand::BATCH` (200) at a time by `RecordStore::find()` (newest first, then `id`: a total order that saving does not change: a record whose document has no `created` has its `created` column put back after the save, through the `database_connection` closure) and converts the field with `Idno\Identity\ReferenceFieldConverter` (a scalar, a list, or with `--keys` a map's keys; the shapes and the three outcomes are its own, pure). A value is looked up as `StoreLookups` does (exactly the public id, else exactly the id: the stored `uuid` has to equal the value byte for byte), then through `RecordResolver::resolve()` (an address on the site's addresses, current or `previous_addresses`; the address of a file is left and listed). The class of the record found decides the kind (`ReferenceMap::of()->idOf($value, $kind)`, the upgrade's own rule), so a value naming a record of another kind is listed, never converted; the default kind is `member`. An id of the right kind is counted as already converted and left. A write re-reads the record, leaves it (and says so) when the field is no longer what was read, saves it whole through `RecordStore::save()` (no events, no `canEdit()`, `updated` untouched, the indexed columns follow), and reads it back. Up to `LISTED` (50) values left are printed (`UnresolvedReferences::printable()`, plain output, no formatter), then `and N more`. The page loop ends on an empty page and advances by `BATCH` rows (a row whose document does not decode is not in the page), and a record that was not written (changed meanwhile, or refused) is in no total. With no record found it says the class is matched exactly. Arguments are refused with exit 2: not an entity class, a class under `Idno\Entities\` or `Idno\Core\` (it would print what core's fields hold), a field name that is not `[A-Za-z_][A-Za-z0-9_-]*`, `_id`, `uuid`, `owner`, `access`, `entity_subtype`, `siteid`, `created`, `updated`, a field `ReferenceFields::forClass()` lists for the class, an unknown `--refers-to`. Exit 0 when the run finished (values left are a report, not a failure), 1 when a write failed or a record changed meanwhile. Its text is English, like the other `Idno/Console/` commands. Read of the public id is the edge: its entry in `Tests/Kernel/IdentityReferenceGuardTest`. Pinned by `Tests/Console/ConvertFieldCommandTest` (the rig's site, in process). Documented for plugin authors in `docs/developers/plugins/upgrading.md`.
- **`idno:files:move --to=<uploadpath> [--dry-run] [--delete-source --yes]`** (`Idno\Console\FilesMoveCommand`): copies the site's uploaded files from the store the site uses (`uploadpath`: a directory or `s3://bucket/prefix/`) to another one, under the same paths in the same folder (`Config::getFileBaseDirName()`), and verifies each object it writes; what is walked, how "already there" is told, the verification and the cost are in "The file store" (docs/agents/storage.md). It is in `Application::NEED_THE_LEGACY_APPLICATION` (the folder and the log are the legacy application's; the constructor takes the store, the configuration and the logger as service closures, and `BootConfig`). It never changes a setting: at the end of a clean run it prints the `config.ini` lines to set (`uploadpath`, and for S3 the `aws_region`, `aws_endpoint`, `aws_path_style`, `aws_acl` of the target, never a key or secret: it says whether `aws_key` and `aws_secret` stay or are the ones given in `IDNO_TARGET_AWS_*`), that `file_path_host` stays, and the order that is safe on a live site: copy while the site runs, stop the site (the web server answering 503, or PHP stopped: there is no maintenance mode), run it again until it exits 0, change `config.ini`, start the site, check the Diagnostics page and a few files, and only then delete the old folder by hand (`--delete-source --yes` on that last run, with the site stopped, is the alternative). `--to` is an absolute directory or `s3://bucket/prefix/`; an object-storage target uses the site's `aws_*` boot settings, or the environment variables `IDNO_TARGET_AWS_KEY`, `_SECRET`, `_ENDPOINT`, `_REGION`, `_PATH_STYLE`, `_ACL` (read by the command with `getenv()`, never an option: a secret on the command line shows in process lists and shell history). When any of KEY, SECRET or ENDPOINT is set, NONE of the site's `aws_*` settings is carried over (the site's key is never sent to another service, another service's address is never used with the site's key) and the target's are those variables alone; otherwise REGION, PATH_STYLE and ACL replace the site's one by one; the settings are checked by `FilesystemFactory::s3Options()` (endpoint rule, key with secret, ACL), and a refusal names settings and variables, never a value; variables set with a directory target are refused. (`IDNO_` variables also become settings of the console process, here `target_aws_key` and so on, which `SettingsRedactor` hides by name; nothing stores them.) It works both ways (disk to S3, S3 to disk, S3 to S3, disk to disk). It refuses (exit 2, nothing done) a target that is the source, inside it or holding it (`FilesPlace`: real paths with links followed; bucket, prefix and service), no `--to`, a relative path, a `--yes` without `--delete-source`, a `--delete-source` without `--yes` (as `idno:upgrade --drop-legacy` needs `--yes`; with `--dry-run` it is accepted and removes nothing). `--delete-source` removes each verified file from the SOURCE, which the site is still using: the output says to keep the site stopped until `config.ini` is changed. Exit 0: everything done is verified (and a dry run counted); 1: an object failed, did not read back the same, a removal failed, a file was kept on the source because it changed (run again: the `config.ini` steps are not printed), the run looked at no object (probably the wrong folder), the target turned out to be the very store the site uses under another name (found by the marker the command writes before its first removal, see storage.md), the source could not be listed or opened, or the run stopped after five failures in a row; 2: arguments refused. A dry run writes nothing at all, including the site's own record of its files folder (`file_path_host` and the cache item of "no files found": it reads the folder with `Config::getFileBaseDirNameWithoutSettling()`). Reading from object storage needs temporary disk space as large as the largest file (storage.md). The source being unreachable is exit 1 with the service's HTTP status and error code (a message of a service is never printed: `FilesMover::describe()`). Progress is one line per 100 objects, `-v` a line per object (paths made printable), the end a summary, the first 20 odd objects named, the other folders of the upload directory named as not touched, and one line in the site's log. Its text is English. Pinned by `Tests/Console/FilesMoveCommandTest` (the command built by hand over directories, plus the console application on the rig's own store) and the engine's `Tests/Unit/Storage/Files/FilesMoverTest`.
- **`idno:photos:repair-attachments [--dry-run]`** (`Idno\Console\RepairPhotoAttachmentsCommand`): for a site imported from MongoDB whose older photo posts hold `attachments: [ {} ]` (a 1.x release of 2017 saved them so; the picture is still in the store, named by nothing). The rule is `Idno\Upgrade\References\EmptiedAttachments` (pure; `Tests/Unit/Upgrade/EmptiedAttachmentsTest`): a file id from GridFS is an ObjectId (second, process, counter), and an upload stored the picture, its thumbnails, then the post, so the picture is the nearest file the same process made at most 2 seconds before the post's earliest thumbnail, or, for a post that names no thumbnail, the only file made at most 5 seconds before the post's own id. The command passes the rule only files that are in the store, are pictures by their bytes (`finfo`; a picture stored as `application/octet-stream` gets its real type), are not named `thumb…`, carry no `attached_entity_id` or `attached_entity`, and whose id is written in no record of `entities`, `reader` or `site`; a picture is given to one post only. It writes the attachment as an upload does (`_id`, `mime-type`, `length`, `filename`), straight to the record store (no `canEdit()`, no events, `updated` kept), marks the file with its post (`FileMetadataConverter`), leaves and lists a post the rule names nothing for, and changes nothing on a second run. It works only on 24-hex file ids: a 1.x SQL site's files have no time in their ids.
- **`idno:setup:link`** (`Idno\Console\SetupLinkCommand`): makes a new setup token (the marker is
  rewritten: an earlier link and the installer's cookie stop working) and prints `<url>/_setup/<token>`,
  the link to the "Create your account" step, which works once; refuses once the site has an administrator.
- **`idno:upgrade`** (`Idno\Console\UpgradeCommand`): creates or upgrades the database of an
  SQL site (MySQL, MariaDB or SQLite) in one run, `UpgradeRunner::run()` (see "The schema gate and
  the upgrade"): the pending schema migrations, the indexes the core entity classes (`Idno/`)
  declare (re-checked on a current database too, so a newly declared field gets its index), the
  copy of a 1.x database if there is one, and LAST, once the schema is current, the declared indexes
  of each ENABLED plugin (`Idno\Upgrade\EnabledPlugins`). A plugin whose
  indexes cannot be created (an invalid declaration, a unique index over duplicate values, any DDL
  error) is skipped with one `Warning:` line and one log line on `upgrade`; the run goes on and exits
  0 if nothing else failed; so does a run that cannot get the lock for that last part within the wait
  (one `Warning:` line, one log line: run it again). A plugin directory that is there but not enabled is never read. It prints each migration it ran (`Ran the migration <version>.`), each index it
  created (`Created the index <collection>.<field>.`), each declaration that differs from its
  existing index, during a copy one line per collection whose count moved after each step
  (`entities: 1500 of 12000 copied`) and `The 1.x data is copied.`, or `Nothing to do: the schema is
  up to date.`; it exits 0 once the schema is current, and 1 with the public message on stderr (and
  the private detail on a `Detail:` line, the one place it is shown) for a 1.x database too old to
  copy, an unsupported database server, a lock held for over 60 seconds by another process, 1.x
  tables still in use by something else after the same 60 seconds, steps that change nothing, or an
  error. An unreachable database opens the gate, so the console boots the legacy application, whose
  database adapter prints its database error page on stdout and ends the process with exit 0, as for
  every command: `idno:upgrade` and `--status` are never reached then, and print no trace (pinned in
  a subprocess, on a closed port or an SQLite file in a missing directory, by
  `UpgradeCommandTest::testWithTheDatabaseDownTheLegacyErrorPageEndsTheRun`). Where the command is
  reached with the database unreachable (in-process), both print `PublicMessage::unreachable()` on
  stderr and exit 1 (`Tests/Unit/Upgrade/UpgradeCommandUnreachableTest`). `--status`
  prints `Schema status: <status>` (the `SchemaStatus` value), the pending migrations (`Pending
  migration: <version>`, or `No migration is pending.`) and, for a 1.x database, the copy's phase,
  counts, stored error and its detail, and changes nothing. It exits 1, with the public message on
  stderr (`PublicMessage::forStatus()`), for the statuses that refuse the upgrade
  (`SchemaStatus::refusesTheUpgrade()`: an unsupported database server, a 1.x database too old to
  upgrade, renamed 1.x tables with no upgrade on record, the 1.x tables beside a completed upgrade,
  a site configured for MongoDB) and for an unreachable database (exit 0 for every other status). It runs whether or not the legacy application booted
  (with the gate closed it does not), so it takes no logger and nothing from the legacy application.
  It reports the migrations THIS run executed (`SchemaMigrator::migrate()` returns them), never one
  another process ran meanwhile; while another process holds the `UpgradeLock` it says so once and
  waits half a second between attempts, for at most 60 seconds. On a site with no configuration it prints the one "not installed" line
  and exits 1 before anything connects. On a site configured for MongoDB every form of the command
  but `--status` (a run, `--drop-legacy`) prints `PublicMessage::mongoRetired()` on stderr and exits 1
  before fetching anything (the command takes the runner, the migrator and the copier as service
  closures, because building them fetches a connection that site has none of); `--status` prints
  `Schema status: mongodb retired` and the message and exits 1. On a site whose database is a backend
  class a plugin supplies it fails (building the runner fetches the connection, which throws) and exits 1. The rig and CI run it before the first
  request (when it fails, `up.sh` says so on stderr and exits non-zero without starting the web
  server). Pinned by `Tests/Kernel/UpgradeCommandTest` (subprocesses on a private empty database)
  and `Tests/Upgrade/UpgradeEndToEndTest` (a 1.x database). `--drop-legacy` (with `--yes`) deletes
  the `legacy_` tables of a completed upgrade and does nothing else (see "The legacy tables" (docs/agents/upgrade.md)).
- **`idno:import:mongo`** (`Idno\Console\ImportMongoCommand`): moves a MongoDB site into a new,
  empty MySQL, MariaDB or SQLite database and its GridFS files into the upload directory
  (`--target=<database URL>` or the environment variable `IMPORT_TARGET_URL`, `--upload-path`,
  `--file-host`, `--source-uri`, `--source-db`); see "Importing a MongoDB site" (docs/agents/upgrade.md). Like `idno:upgrade` it
  takes nothing from the legacy application (its logger is the `upgrade` channel, wired by name in
  `config/services.php` with `%kernel.project_dir%`) and builds its target connection
  (`ConnectionFactory::forConfig()`), stores and file store itself.
- **A plugin's commands**: a class under the plugin's `Console/` folder (`Http/` and `Service/` work as well) with `#[AsCommand]`,
  extending `Command` or invokable (Symfony 8's invokable commands), is an autowired service tagged `idno.plugin`, like the rest of
  the plugin's services. `PluginCommandPass` keeps it out of Symfony's command loader and `Idno\Console\PluginCommandLoader` gives
  `Application` a lazy command for it only while `PluginGate::isEnabled()` is true for the plugin, once the legacy application has
  booted (see "Plugin services" in docs/agents/kernel-and-services.md). A plugin that is off, broken or not runnable yet (a closed
  schema gate, no site) has no command in `list`, and its names answer as unknown commands (exit 1). A command never replaces a
  command the application already has, and when two plugins offer one name the first (by plugin name) of those that are on has it, and nobody is left out for it (the claims are all kept in `idno.plugin_commands`, and `PluginCommandLoader` settles it at run time). A command left out because its name is taken (by the application, another plugin or another command of the same plugin) is logged as a warning, once for each run of the console, that names the command and who has the name (cleaned with `LogText::clean()`); the loader takes the site's logger, which exists because the console offers plugin commands only once the legacy application has booted. A class with
  `#[AsCommand]` that cannot be a command, or a malformed name, leaves its plugin out instead of failing the console. The command's
  constructor can take any service, including those that need the legacy application, but while the schema gate is closed the
  console still builds every command (to list it), so take such a service as a closure
  (`#[AutowireServiceClosure(Template::class)]`) and translate through `Idno\Console\CommandTranslator` (English when the site is not
  there). `Tests/Kernel/PluginCommandsTest` shows a plugin with a command that extends `Command` and an invokable one.
- **The bundled console plugins** are always-on commands of the container: `ConsolePlugins/<Name>/Console/<Name>Command.php`
  (`final`, `#[AsCommand]`, descriptions set in `configure()` through `CommandTranslator`), scanned by `config/services.php`
  (only these four folders: a class that does not load in any other `ConsolePlugins/` folder must not fail the container build, and
  third-party console plugins are the old-style ones below) and not tagged `idno.plugin`, so they have no on/off switch. `example <text>` echoes the text. `build-lang [core|all|plugin:Name|theme:Name]`
  writes the `.pot` files of the project (`%kernel.project_dir%`) next to the code they come from and merges each shipped template into the catalogues of its locales (see "Translation" in docs/agents/templates.md). `export` and `ghost-export` read every
  post of every content type and its author with the entity classes (`ghost-export` reads with access ignored and then chooses what it writes, see below; `export` takes what the command line is allowed to see), so the output holds members' content and their email addresses. `export` writes one JSON
  document to standard output (raw: a post's text is never read as console formatting) and nothing else. `ghost-export [directory] [--force] [--include-private]`
  writes only public posts (a post that is not public, and every post of a closed account, is left out and counted in a line at the end; `--include-private` writes the non-public ones as drafts with visibility `members`; an unpublished post is always `draft`) and writes `export-1.json`, `export-2.json`, ... (500 posts each, the last file holding what is left) and prints each path. The directory
  defaults to `var/export/` of the project (made with mode 0700; `var/` is denied over HTTP), files are mode 0600, a named directory
  must exist, and it refuses (exit 1) to run when the directory already holds `export-*.json` files unless `--force`. It says so when
  there is nothing to export. `Tests/Kernel/BundledConsoleCommandsTest` runs both. `export`, `ghost-export` and `build-lang` are in `Application::NEED_THE_LEGACY_APPLICATION`: with the schema gate closed
  they refuse with exit 1 (the message says to run `idno:upgrade`) and do nothing, as `messenger:failed:retry` does.
- **Old-style console plugins still work (deprecated)**: `Idno\Common\ConsolePlugin` subclasses
  (`getCommand()`, `getDescription()`, `getParameters()`, `execute()`) are found by
  `Idno\Console\Application` once the kernel (and so the legacy application) has booted,
  in this order: `ConsolePlugins/<Name>/Main.php` and `ConsolePlugins/<Name>.php`, then, for each installed plugin that
  is ON (`PluginGate`; from the checkout, `external_plugin_path` or `directloadplugins`), `IdnoPlugins/<Name>/ConsoleMain.php` and
  `IdnoPlugins/<Name>/Console/*.php`. The class is checked (`class_exists()`, `is_subclass_of(ConsolePlugin::class)`, not
  abstract, not a `Command`, no `#[AsCommand]`) before it is built, so the scan never runs the constructor of a helper class
  or of a command the container offers; a plugin that is off has no class loaded. A legacy `execute()` that returns nothing exits 0.
  Do not add new ones; add a command class. The built-in `version` command is also registered there.
- `Idno\Console\Application` takes the kernel, so it is excluded from the container's
  service scan in `config/services.php` (as is `Idno/Console/functions.php`, which defines
  the global `application()` function that legacy console plugins call; it returns the
  application, which is also the global `$console`).
- In-process tests must not boot a second legacy kernel to run commands: build the
  application from `Idno::container()->get('kernel')` and use `ApplicationTester`. No test
  may use the network: the `version` command checks GitHub for a newer build, so run it only in
  a subprocess with `IDNO_PROXY_STRING=127.0.0.1:9` (see `ConsoleCompatibilityTest`). PHPUnit's
  bootstrap boots the web path and does not define `IDNO_CONSOLE`, so test anything that
  depends on the console path in a subprocess.
