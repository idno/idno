# Storage: database, schema, record stores, settings and files

Reference for Idno's coding agents and contributors. The core rules are in `AGENTS.md`; read this file before you change code in this area, and update it in the same change when behaviour changes. Cross-references name the file that holds the section.

### Database

- **MongoDB** is no longer a database Idno runs on (the backend, `Idno\Data\Mongo`, and its GridFS file
  system were removed). A site whose `database` is `mongo`, `mongodb` or `Idno\Data\Mongo` is held closed by the schema
  gate (`SchemaStatus::MongoRetired`) with a message that names `php bin/console idno:import:mongo`,
  which moves it to MySQL, MariaDB or SQLite (see "Importing a MongoDB site" (docs/agents/upgrade.md)). The installers refuse
  `mongo` and `mongodb` (`Idno\Install\DatabaseChoice::type()` throws a `ConfigurationException` saying MongoDB
  is no longer supported and the choices are MySQL or SQLite); any other unknown value still means
  MySQL. A `database` value naming a backend class a plugin supplies (`other`) boots as before.
- **MySQL 8.0 and MariaDB 10.6** (or later) — store each document as JSON text in the tables of the
  schema migrations (below), through `Idno\Storage\JsonRecordStore` and `SettingsRecordStore` on the
  DBAL connection; `db()` is `Idno\Legacy\RepositoryDataConcierge` over them (see the `db()` bullet
  under "Kernel and services" (docs/agents/kernel-and-services.md)). The hand-written SQL backend that preceded it has been removed;
  `docs/developers/plugins/upgrading.md` tells plugin authors what replaces it and what behaves differently.
- **SQLite** — the same stores with `SqliteDialect`; `database = sqlite` (with `dbname` the file's
  path) gives `db()` the same adapter. A supported production database for a small site on one server
  with a local disk (the default test rig runs on it; the installers can set up an SQLite site).
  See the SQLite bullet under "Kernel and services" (docs/agents/kernel-and-services.md).
  Known limit: an older SQLite (3.45, which Ubuntu 24.04 ships, is one) cannot name a field whose name holds a double quote in a JSON
  path, so a search by such a field finds nothing there. No field of core or a bundled plugin has such a name
  (`RecordStoreContract::expectAQuoteInAFieldNameToBeFound()`).
- The schema is created by the upgrade (see "The schema gate and the upgrade" (docs/agents/upgrade.md) below): the first
  page load of a new installation, or of a site whose files were replaced, shows the upgrade page,
  whose steps create the tables (and copy a 1.x database); `php bin/console idno:upgrade` does the
  same in one run. The 1.x tables (`entities`, `entities_metadata`, `entities_search`, `config`,
  `session`, `versions`, ...) are no longer read or written by the site: `Idno\Upgrade\LegacyDataCopier`
  copies them into the new tables (see "Copying a 1.x database" (docs/agents/upgrade.md) below) and renames them
  `legacy_<name>`, which stay until the site's admin deletes them (see "The legacy tables" (docs/agents/upgrade.md) below).
- Configured via `config.ini` (`database` / `dbname` / `dbhost` / etc.)

#### The schema (migrations)

The site's tables are created by schema migrations, which the upgrade runs (the upgrade page's
steps or `idno:upgrade`; the rig and CI run the command before the first request).

- `doctrine/migrations` is used as a library only (no bundle, no console command, no configuration
  file): `Idno\Storage\SchemaMigrator` (a container service; it takes only the DBAL `Connection` and
  queries nothing when constructed; the schema gate fetches it at boot on an SQL site, for
  `probe()`) builds a
  `DependencyFactory` on that connection with the migrations namespace `Idno\Storage\Migrations`,
  the directory `Idno/Storage/Migrations/` and the metadata table `idno_migrations` (created by
  `migrate()`). `pending()` lists the versions not yet executed (`'20261115000000'`, the numeric
  part of the class name; asking creates nothing), `probe($progressTable)` is what the schema gate
  asks: ONE statement (`select version from idno_migrations`, compared with the `Version*.php` files
  of `Idno/Storage/Migrations/`, `union all` one marker per row of the upgrade's progress table when
  it is given) saying whether a migration is pending and whether an upgrade is on record, complete or
  not; the table must exist: the gate asks only when the catalog lists it; `hasPending()` is its
  `pending` alone (`pending() !== []`), `migrate()` executes them and returns the versions it executed (a no-op, `[]`, when none is
  pending), `latest()` is the newest executed version, `'0'` when none. It writes no output.
- Migration classes (`Idno/Storage/Migrations/Version<YYYYMMDDhhmmss>.php`) are not services
  (excluded in `config/services.php`). Each holds literal SQL per platform (MySQL/MariaDB and
  SQLite; any other platform aborts) and never changes once released: a schema change is a new
  migration. (2.0 is not released yet. The baseline was last edited in place to add `ix_access`
  (below), and then to add the upgrade's `convert_cursor` and `idno_upgrade_unresolved`; a development database created from an earlier build must be recreated, `composer
  test:down` then `test:up...` for the rig, or it keeps its slower index on `access`, lacks the upgrade's conversion columns and table, and, when an
  upgrade of 1.x is tried on it, stops with a message naming the missing table.) On MySQL and MariaDB a migration is not transactional (DDL commits implicitly), so a
  run can be interrupted after some statements with no version recorded: every statement must be
  safe to repeat (`CREATE TABLE IF NOT EXISTS`, and on SQLite `CREATE INDEX IF NOT EXISTS`), so that
  the next run completes the schema (pinned by `testAnInterruptedBaselineCanBeRunAgain` on SQLite
  and MySQL).
- A migration that must ALTER a table that already holds rows (a new column or index on
  `idno_entities`, say) has no recipe yet, and needs a design of its own before it is written. Two
  constraints are known. MySQL has no `ADD COLUMN IF NOT EXISTS` or `ADD INDEX IF NOT EXISTS`
  (MariaDB has both), so to be safe to repeat such a migration must read the catalog first
  (`information_schema.columns` / `.statistics`, or `SchemaCatalog`) and skip what exists, as
  `IndexedFields` does for the declared indexes. And an ALTER of a large table can take far longer
  than a web step's budget (`UpgradeRunner::STEP_SECONDS`, 5 s) and longer than PHP's
  `max_execution_time`; the migrations run inside one step, so such a migration cannot simply be
  added to the list (the declared indexes are created one per step for this reason).
- The baseline, `Version20261115000000` (irreversible), creates: `idno_entities`, `idno_reader`,
  `idno_site` (one row per document: `id`, `uuid` (unique), `type`, `owner`, `created` (epoch
  seconds, `BIGINT`), `publish_status`, `data` (the document's JSON text, `LONGTEXT` `utf8mb4_bin`),
  `search` (full-text indexed on MySQL/MariaDB), `ix_access` (below); keys `type_created`,
  `owner_created`, `created`, `ix_access`);
  `idno_settings` (`name` and `value` `utf8mb4_bin`, `position` INT: one row per settings key, in
  order; served as the collection `config` by `SettingsRecordStore`, below); `idno_sessions` (the `session` table's columns, `session_id` `utf8mb4_bin`);
  `idno_upgrade_progress`, `idno_upgrade_rejects` and `idno_upgrade_unresolved` (the upgrade's bookkeeping: see "Copying a 1.x
  database"; the rejects are indexed on `(collection, legacy_uuid)`, the references the conversion left as they were
  on `(record_id, field)`; the progress rows have the cursors `position`, `verify_cursor` and `convert_cursor`). On MySQL/MariaDB
  every table is InnoDB, `utf8mb4`, and every text column names its collation:
  `utf8mb4_unicode_520_ci` (`MySqlDialect::COLLATION`) except the `utf8mb4_bin` ones above.
  The second migration, `Version20261115000001`, has no SQL: it is the indexed-fields marker (see
  "The schema gate and the upgrade"); `SchemaMigrator::migrate(exceptLast: true)` leaves the newest
  pending migration for the upgrade to record once the declared indexes exist. The third migration,
  `Version20261121000000`, creates `idno_messages`, the queue's table (see "The queue of events" (docs/agents/queue.md)), and is
  now that newest migration. The one exception is `idno_migrations`,
  which doctrine/migrations creates itself with the database's default charset and collation; it
  holds only migration class names and timings. On SQLite the same tables, with
  `COLLATE NOCASE` on `id`, `uuid`, `type`, `owner` and `publish_status`, `INTEGER` for `created`,
  index names prefixed with the table's (`idno_entities_type_created`), no full-text index, and no
  custom collation or function, so the file opens with standard SQLite tools.
- `access` is indexed by the baseline itself, in all three collection tables, because every entity
  query filters on it (`EntityRepository` adds `access in (<read groups>)` for everyone but an
  admin). On MySQL and MariaDB: `ix_access`, a STORED generated column, `VARCHAR(255)`
  `utf8mb4_unicode_520_ci`, whose value is the indexed value of the document's `access` (the same
  rule as a declared indexed field's: the scalar's query value, NULL when the field is absent or
  holds a list or an object; the expression is written out in the migration, with JSON_VALUE() on
  MariaDB), and the index `ix_access (type, ix_access)` on the whole column. On SQLite: the index
  `idno_<collection>_ix_access` on `type` and the same value (`COLLATE NOCASE`). Both carry the
  names a declared indexed field's column and index have, so `SchemaCatalog::indexedFields()` lists
  `access` for every collection from the first migration on and `JsonRecordStore` compares
  `t.ix_access` (the indexed expression on SQLite) with no code of its own for it; no class
  declares `access`, and a class that does creates nothing and reports no conflict. Why this shape
  and not a declared index (a VIRTUAL `LONGTEXT` column with a 255-character prefix index): a
  prefix index cannot answer a query by itself, so the count every listing page makes (types and
  read groups) read every matching row and parsed its document; the whole value with the type in
  one index answers it from the index alone, and a STORED value is read from the row, without
  parsing JSON, when the rows come from another index (an owner's posts, a deep page). The type
  is the index's first column on purpose: with `access` first, MariaDB 10.6 chose this index and
  a filesort for every listing page from about the fiftieth on (0.27 s at 100,000 entities, where
  reading `created` backwards takes a few milliseconds); do not reorder it, and do not add a second
  index that starts with `ix_access` (the index is named `ix_access` so that a class declaring
  `access` finds it and creates none). Measured at 100,000 entities, before and after: a visitor's
  homepage count 0.97 s to 0.015 s on MySQL 8 and 0.62 s to 0.010 s on MariaDB 10.6; one owner's
  count 0.23 s to 0.07 s and 0.61 s to 0.06 s; page 500 of the listing 1.05 s to 0.005 s and
  0.040 s to 0.009 s. Pinned by
  `SchemaMigratorMySqlTest` / `SchemaMigratorTest` (the shape),
  `IndexedFieldsContract::testTheSchemasAccessIndexMatchesAsADeclaredFieldDoes` (every operator
  matches as on a declared field holding the same values, on all three engines) and
  `IndexedFieldsMySqlTest::testACountByTypesAndAccessIsAnsweredFromTheIndex` (EXPLAIN: the key
  `ix_access`, `Using index`). The column holds 255 characters, as `uuid` and `owner` do (an
  access value is `PUBLIC`, `SITE` or the record id of a user or an access group): on MySQL and
  MariaDB a record whose `access` is longer is refused data (error 1406: `save()` returns false,
  the copy of a 1.x database makes the row a reject), never cut; SQLite enforces no lengths and
  stores it. That relies on the server's strict `sql_mode` (the default of MySQL 8 and MariaDB
  10.6), as the lengths of `id`, `uuid` and `owner` do.
- `Idno\Storage\SchemaCatalog` (a container service on the `Connection`; queries nothing when
  constructed; the schema gate reads it at boot on an SQL site, and the record store reuses what it
  read): `tables()` (lower case, sorted; SQLite's internal tables left out), `hasTable()`
  (ignores case), `indexedFields($collection)` (the fields with an index on `idno_<collection>`:
  on MySQL/MariaDB a generated column `ix_<field>`, on SQLite an index `idno_<collection>_ix_<field>`;
  field names `[a-z0-9_]{1,48}`, returned without the prefix). It reads everything with ONE
  statement at the first question (`information_schema.columns` of the current database;
  `sqlite_master`) and keeps it until `forget()`: call that after DDL.
- `Idno\Storage\JsonRecordStore` is the `RecordStore` on these tables (see "The JSON record store"
  below); the container's `RecordStore` is a `SettingsRecordStore` over one.
- Tests: `Tests\Storage\PrivateDatabase` makes databases of a test's own, migrated unless
  `migrate: false` (an empty database). `sqliteMemory()` (an in-memory database with
  `SqliteConnectionSetup`) and `sqliteFile($path)` (a database file at a path in a temporary
  directory the test makes and removes) need nothing but PHP and work in the unit tier;
  `mysql($purpose)` creates `<site dbname>_<purpose>` on the rig's MySQL or
  MariaDB server (dropping a leftover first; the site's dbname must match `^[A-Za-z0-9_]+$`) and
  returns a new connection to it (never the site's), dropping it again if the migrations fail, and
  skipping the test on an SQLite site; `drop()` removes either (call it in `tearDown()`;
  it refuses to drop the site's own database). `recordStore($connection)` builds the store the site
  builds on such a database, `dialect($connection)` the dialect of its platform. A test never writes
  to the rig site's tables directly. `Tests/Unit/Storage/SchemaMigratorTest` (SQLite) and
  `Tests/Storage/SchemaMigratorMySqlTest` (MySQL and MariaDB) pin the baseline and the catalog.

#### The JSON record store

Entity type aliases. A record's `type` column holds a short, stable alias (`status`, `article`,
`user`), not the entity's PHP class name, so stored data does not depend on class names; the
document itself keeps the class name in `entity_subtype`, and hydration reads that. Every
concrete entity class under `Idno/` and `IdnoPlugins/` declares its alias with one attribute line
directly above the class: `#[\Idno\Storage\Attribute\AsEntity('status')]`, with
`collection: 'reader'` or `collection: 'site'` where its static `$retrieve_collection` is not
`entities` (`Tests/Kernel/EntityAliasesTest` fails for a concrete entity class with no alias, a
duplicate alias or a collection that differs from the static). `Idno\Common\Entity` itself, abstract,
is `entity` (the default subtype); no other abstract class has one. To give a new entity class an
alias: add the attribute, choosing the snake-case form of the class name for a core class
(`notification`) or `<plugin>_<class>` for a plugin's. Aliases are stored permanently: never
change one. When a class is renamed or moved, keep its alias and list its former class names in
`legacy: [...]`, so a query by class still finds rows stored under them (`TypeMap::typesFor()` is the
alias, the class name and those names). The attribute is NOT inherited: a subclass is stored under
its own alias or, with none, under its class name. `AttributeTypeMap` loads each class once per
instance and never throws: a string that is no class, a class that cannot be loaded or one with no
attribute keeps its name.

`Idno\Storage\JsonRecordStore` (built with new: the connection, a `Dialect`, `RecordDefaults`, a
`TypeMap`, the `SchemaCatalog` of the same connection, the quote normaliser and the two search
settings) keeps collection `c` in the table `idno_<c>` (the name reduced to `[a-zA-Z0-9_]` and
lower-cased) when the catalog lists that table and `c` is not in `JsonRecordStore::SYSTEM_TABLES`
(`settings`, `sessions`, `migrations`, `messages`, `upgrade_progress`, `upgrade_rejects`, `upgrade_unresolved`); any other name is no
collection, and no statement is sent for it. The catalog is read once: code that creates a table
afterwards calls `SchemaCatalog::forget()`.

- `save()` is ONE upsert on `id` (`Dialect::upsertById()`), preceded by one check: a document nested
  deeper (in objects and arrays, the document itself the first) than the server's JSON functions
  accept (`Dialect::jsonDepthLimit()`: MySQL 8 100, MariaDB 10.6 31, observed; none on SQLite, whose
  1000 is beyond `json_encode()`'s 512) is refused data, false, before anything is written: a table
  without generated columns would store it, under any `sql_mode`, and every query on a document
  field of the collection would then fail with error 3157/4040 (pinned by
  `JsonMySqlRecordStoreTest::testADocumentTooDeepForTheServerIsRefusedAndQueriesStillWork`). `data` is `json_encode($record)` with
  the old store's flags (none), so a document copied byte for byte from a 1.x `contents` reads the same;
  `type` is `TypeMap::typeFor()` of `entity_subtype` (default `Idno\Common\Entity`), `created` the
  timestamp (`RecordIndex::created()`), `search` `RecordIndex::searchText()`. A record is read back
  as `json_decode($data, true)`, never rebuilt from the columns. On MySQL/MariaDB every update of
  the upsert is guarded by `id = values(id)`, because `on duplicate key update` would otherwise update
  the row of another record that holds the uuid; when the statement affects no row, the store checks
  that the record is there (an identical re-save) or returns false (another record's uuid). Do not
  give the connection `PDO::MYSQL_ATTR_FOUND_ROWS`: it changes what "no row" means. Code relies on this: a
  save of a new record with a fixed uuid succeeds for one writer only, however many race (IndiePub's
  `RedeemedCode` makes an authorization code single-use that way; `IndieAuthCodeAndTokenTest` runs on both engines).
- Queries: `uuid`, `_id` (column `id`), `entity_subtype` (column `type`, each operand expanded
  through `TypeMap::typesFor()`, except a name with a leading backslash, compared as it is, which
  matches nothing, as before; `=` and `$not` become `in` and `not in`), `owner`,
  `publish_status` and `created` are compared with their columns; a `created` operand is read by
  `MySqlSemantics::epoch()` in the PHP default time zone of the query, and one with a fraction is
  never sent (MySQL and MariaDB compare an integer column with a fractional operand inexactly): it
  equals no record, `$lt` 10.5 is `<= 10`, `$gt` 10.5 is `> 10`. Any
  other field is compared with its query values (`RecordIndex::queryValues()`), computed in SQL from
  `data` by `Dialect::fieldCondition()`; the field's JSON path (`$.` and the name as `json_encode()`
  writes it, so that it matches the document's keys byte for byte on MariaDB) is a bound parameter.
  MySQL/MariaDB: a semi-join of the table with `JSON_TABLE` (not `EXISTS`: MySQL 8.0 evaluates a
  `JSON_TABLE` in an `EXISTS` subquery without its outer row), text from `LONGTEXT CHARACTER SET
  utf8mb4` columns (MariaDB's `JSON_UNQUOTE()` returns utf8mb3), compared `collate
  utf8mb4_unicode_520_ci` (`MySqlDialect::COLLATION`, the collation of the table's text columns). SQLite: `json_each()` and `->` (built-ins only), `collate nocase`, and
  `upper(...) collate binary` for `$lt`/`$gt`. Order: `created` desc, `id` desc.
- Search: the old store's rules on the `search` column (MySQL/MariaDB: the full-text index with the site's
  `boolean_search` and `bypass_fulltext_search`; SQLite: `like` for terms of up to 5 bytes, `instr()`
  for each word of a longer one, built-ins only, ASCII case only).
- Errors: the `RecordStore` interface's contract (`Tests/Unit/Storage/JsonRecordStoreFailureTest`
  pins the throwing side, the schema catalog's read included).
- Differences from the old store: listed for `db()` callers under the `db()` bullet ("The tables of
  the schema migrations make these differences too"); the contract pins each as the one behaviour of
  every binding, except where the bindings still differ, through a hook of `RecordStoreContract`:
  `expectNonAsciiCaseToBeIgnored` (false on SQLite), `expectAccentsToBeIgnored` and
  `expectTrailingSpacesToBeIgnored` (false in memory and on SQLite), `expectExpansionsToBeEqual`
  (false on SQLite), `expectTextToSortFoldedToUpperCase` (true in memory and on SQLite),
  `expectCreatedToBeComparedInTheTimeZoneOfItsSave`
  (true in memory, which keeps `created` as the text formatted at save time; false for this store),
  `expectFloatsInExponentFormToMatchTheirJsonText` (false on MySQL, true on MariaDB, SQLite and in
  memory), `expectLongSearchTermToMatchSubstring` and `expectBooleanModeSearch` (no full-text index
  in memory or on SQLite). A field with a declared index (#[IndexedField], below) matches scalar
  values only (no hook: pinned by
  `IndexedFieldsContract::testAListValueIsNoLongerMatchedOnceTheFieldIsIndexed`).

#### The file store

`Idno\Storage\Files\FileStore` keeps uploaded files on a Flysystem filesystem (`league/flysystem`;
the S3 adapter is `league/flysystem-async-aws-s3`; `league/flysystem-memory` is a dev dependency for
tests). It is built with new (the `Files/` directory is excluded from the container scan), with a
`FilesystemOperator` and the base directory name or a closure that returns it, asked at each call.

- Layout, unchanged since 1.x: a file with id `<id>` is `<directory>/<id[0]>/<id[1]>/<id[2]>/<id[3]>/<id>.file`
  (the bytes) with `<same>/<id>.data` beside it (the metadata, `json_encode($metadata)`, no flags).
  `FileStore::path($id)` is the `.file` path. A file exists when BOTH are there and the `.data` decodes to an array (`{}` and `[]` are metadata with nothing in it): the
  metadata says who may read the bytes, so a `.file` with no `.data`, or with one that is empty, cut off or not an array, is NO file (`find()` is null, `has()` false, `updateMetadata()` false), never one served as if it had
  `[]`; and a `.data` with no `.file` is no file either. A `.data` that is there and cannot be read is an error (`FileStoreException`), never "no file"; one that is there and is not metadata is no file and is logged once per file and request, as a warning with the id only (the store takes an optional closure that returns the logger, `LegacyFileStoreFactory` gives it the site's).
- What a file costs on object storage (the filesystem is `S3Filesystem`, an `ObjectReader`: `stat()` is one HEAD for size and date, `readIfExists()` one GET that tells a missing object by its 404, `readRange()` one ranged GET): `find()` is
  two requests (`GET .data`, `HEAD .file`; a missing file is one), a whole file after it is one more (`readStream()`), a range after it is one (`readRange($id, $from, $to)`, exactly those bytes, sending nothing before or after), and a 304
  or a HEAD is the two of `find()`. A range is checked: a service that ignores `Range` and sends the whole object (a 200 with no `Content-Range`) has its first `$from` bytes read and dropped, so the stream starts at `$from` whatever the service did (slow, never wrong); a `Content-Range` that starts anywhere else is an error. As on disk, the stream is not cut at `$to`: the reader takes the length. A local directory (and any filesystem that is not an `ObjectReader`) uses Flysystem's own calls and, for a range, `fseek()` (a stream that cannot seek is read up to the position). Nothing is cached
  between requests: `find()` is asked at each request, so a file's access is judged on current data. `readStream()` and `readRange()` read whoever asks; `find()` is where a file is judged.
- A store that cannot be read is not a missing file. `FlysystemFileSystem::findOneOrThrow()` lets the store's exception through (`findOne()` is it with the exception logged and false returned, and is what every other caller uses: none of them takes
  false for "gone, remove its record" (deletes skip a file they cannot find; `LegacyPostWriter` leaves a file unattached), so an outage deletes nothing: a delete the store refuses leaves both objects, and `FileStore::delete()` and `FlysystemFile::delete()` say so by throwing and by answering false; a post deleted while the store is down is gone and its files stay in the store, named by no post). `LegacyStoredFiles::lookUp()` asks the throwing way and answers `FileOutcome::Unavailable`
  after logging one line (the exception classes, never a message: it holds the service's address); the file page answers it with a 503 page and `Cache-Control: private, no-store`.
- Writes: `storeAs()` writes the bytes first and the metadata last, so a file appears when its metadata does. States a reader can meet: bytes only (between the writes, or a crash there) and metadata only (a delete that stopped half way) are both
  no file; a failed second write deletes both objects (best effort), so a failed store leaves nothing of the id, a replacement that fails included; a retry writes both again and succeeds (a PUT or a local write replaces what is there). On
  object storage (an `ObjectReader`; a local write is never copied) a stream that cannot seek is first copied to `php://temp` (2 MiB in memory, then a temporary file), because the S3 client reads a body twice (to sign it and to send it).
  Seeking is tried, not read from the stream's `seekable` flag: a stream from a wrapper written in PHP (the MongoDB import's `ChunkStream`) says it can seek until a seek fails. On S3 a write is one `PutObject` of the stream, in
  chunks (memory is bounded; the Flysystem adapter uploads in several parts only with `SimpleS3Client`, which is not installed, so there is no multipart upload, and a file over 5 GB cannot be stored there); `NoAclS3Client::putObject()` is
  that single write, so the no-ACL rule covers every write.
- An id is exactly 32 hex digits (a local file) or exactly 24 (a GridFS file), nothing after them (`/^[a-f0-9]{24}(?:[a-f0-9]{8})?\z/i`: a trailing newline is not an id). It is validated before any path is built
  from it: `find()`, `has()`, `updateMetadata()` and `delete()` treat anything else as no file,
  `storeAs()` and `path()` throw `\InvalidArgumentException`, `readStream()` throws `FileStoreException`.
  `store()` makes a new id, `bin2hex(random_bytes(16))`. Files are streamed in and out, never read whole.
- `updateMetadata()` merges with `array_merge`, returns false when the file is not there and true,
  writing nothing, when the merge changes nothing. Failures of the filesystem are thrown as
  `FileStoreException` (previous: Flysystem's).
- `FilesystemFactory::fromConfig(BootConfig::all())`: an `uploadpath` of `s3://<bucket>/<prefix>/` is the S3 adapter, any
  other non-empty path the local adapter rooted there (files 0644, directories 0755; the root is
  created when something is first written, not when the adapter is built, so a root that cannot be
  made fails that write and never building the service), none throws a `\LogicException`. Tests give it an `S3Client` on a Symfony `MockHttpClient`, never the network.
- The S3 settings are BOOT settings only (`config.ini`, `config.json`, environment; never stored, never a form; `Config::load()`/`save()` drop them from the stored record, `ArchiveExporter::SERVER_SETTINGS` hides them):
  `aws_region`, `aws_bucket` (set by the `IDNO_AWS_S3_*` variables; the bucket the adapter uses is the one in `uploadpath`), `aws_key`, `aws_secret` (redacted by name; never logged, never in an exception message), `aws_endpoint`, `aws_path_style`, `aws_acl`. Environment: `IDNO_AWS_ENDPOINT`, `IDNO_AWS_PATH_STYLE`, `IDNO_AWS_ACL`
  (and `IDNO_AWS_S3_ENDPOINT|PATH_STYLE|ACL` in the `IDNO_AWS_S3_*` group); the old `IDNO_AWS_S3_*` and `CLOUDCUBE_*` names keep working. `FilesystemFactory::s3Options()` validates and maps them; it throws `TechnicalException` (the message names the setting, never a value):
  - `aws_endpoint` (a service other than AWS) is `https://host[:port]` with no user name, password, path, query or fragment; plain `http://` only when the host is `localhost`, a loopback or private IP address, or a name that resolves to nothing else (a service on the same machine or network). Only the administrator's boot configuration reaches it.
  - `aws_path_style` puts the bucket in the path (`https://host/bucket/key`); services reached by an address with no wildcard name need it.
  - `aws_key` and `aws_secret` are set together or not at all; with no pair, AWS itself uses the SDK's default credential chain, but a custom endpoint has none, so it refuses to build.
  - ACL: by default NO ACL is sent. The adapter sends `ACL: private` with every write; a bucket with ACLs disabled (AWS's default since 2023) and some compatible services refuse it. `NoAclS3Client` removes it from `putObject` and `copyObject`, and `NoAclS3Adapter` answers `visibility()` with private and makes `setVisibility()` do nothing, so Flysystem's visibility calls neither throw nor ask the service. The bucket must not be public: the site never serves from it, only through the file page. `aws_acl = private` sends the old header; `none` (or empty: config.ini reads `none` as empty) is the default; any other value (a public ACL included) throws.
  - The client's HTTP client is `HttpClientFactory::createForStorage()`: the site's proxy (with its credentials) and certificate verification (`options()`, not a second copy), with no total-time limit (`max_duration` 0, so a large file is not cut off), a 60 s idle timeout, a connect bound of 3 s (`max_connect_duration`: name lookup and connection only, so a transfer that is under way is never cut by it) and no redirects, wrapped in the SDK's own retry strategy, which tries the service's busy answers (429, 5xx and the like) again, up to three times with 1, 2 and 4 s of waiting, and tries a request that never reached the service again only when it writes (PUT, POST, DELETE): a read made while a visitor waits is not repeated. Worst case to the 503 for one file: about 3 s when the service cannot be reached (a blackholed address, a dead route), up to 60 s when it takes the connection and then says nothing; a visitor's request is never held for minutes. It is a third HTTP client, not the remote client: the address is the administrator's, so a private address needs no `http_allow_private`; and because it shares the site's certificate setting, `disable_ssl_verify` also disables certificate checking for S3 traffic. With no key pair the SDK's lookup of a server role's credentials (instance, container, web identity) uses a plain client of its own (`fromConfig()`'s `$credentialsHttp`), never the proxy: the role's address is link-local. A plain-http endpoint name that cannot be resolved is refused with its own message (name server down), not as a public address.
- **Moving the files to another store** (`idno:files:move`, `Idno\Console\FilesMoveCommand`; the engine is `FilesMover`, the target's settings `FilesMoveTarget`, where a store is `FilesPlace`; see "Console commands" in docs/agents/console.md). It walks the SOURCE STORE'S listing of the site's folder (`listContents($folder, true)`, streamed, no name list held; the one place a full listing is right), not the records, so a file no record names is carried too. A file is met at its `.file`; the `.data` beside it is asked for with one `stat()` (the `.data` met first asks for its `.file` the same way, and a `.data` with a `.file` does nothing: the pair was or will be done at the bytes; a directory lists its entries in any order, so a `.data` met after its pair was moved and removed is told from an orphan by the stems of the pairs met in the directory being listed, held until the listing moves to another directory: memory is the pairs of one directory). Objects that are bytes with no metadata, metadata with no bytes, or not of the layout (`<folder>/a/b/c/d/<id>.file|.data` with the directories the id's own first four characters) are copied as they are, counted and named, and never removed from the source (bytes with no metadata may be an upload under way). Per object, bytes first and metadata last: the target's object is `stat()`ed; the same size means both sides are read and hashed (SHA-256, 1 MiB chunks) and equal hashes mean "already there" (a different one is replaced and counted); a copy streams from `readStream()` to `writeStream()` (a stream that cannot seek is spooled to `php://temp` for object storage, as `FileStore` does), then the source is read again and the target `stat()`ed and read back: sizes (the listing's, the bytes read, the target's) and hashes must all agree, or the target's object is removed and the move reports it and exits 1, the source kept. The ETag is never trusted (it is the MD5 only for some uploads, and not with some encryption). Cost: an object that must be written is read twice on the source, once on the target, and written once; one that is already there is read once on each side; a `stat()` is one request on object storage. A rerun is the resume (no state file): an interrupted run leaves, on object storage, whole objects or none, on a directory possibly a short file, which has another size and is replaced. `--delete-source --yes` removes a file (a pair) only after both objects are verified and only if the source's two objects still have the size and date they had when the pair began; metadata first, then bytes; never in a dry run, never an orphan or a stray object; empty directories on a disk are left. Before the FIRST removal of a run it proves, by effect, that the target is not the source under another name (an endpoint spelled differently, a bucket in another letter case, a second mount of one directory: `FilesPlace` only sees what is spelled alike): it writes a marker object with a random name in the folder of the target, asks the SOURCE whether it can see it, and removes it either way; if the source sees it nothing is removed, the run ends as not clean, and a marker that cannot be written leaves nothing removed too. It costs one write, one existence check and one delete, and only with `--delete-source` outside a dry run. Bytes with no metadata whose metadata was removed by an earlier half-finished removal (the `.data` went, the `.file` could not) are removed on the next run when the target holds them the same and the file's metadata; bytes whose metadata is nowhere are never removed. A run is clean (exit 0) only when it looked at one object or more and no file was kept because it changed. Memory stays bounded, but reading from OBJECT storage buffers each object in a temporary file (the S3 library does, twice per object while it is hashed), so the machine needs free temporary disk space as large as the largest file. Five objects in a row that fail stop the run (a store that does not work). The first copy may run while the site does; the run that ends the move must not: with the site stopped (the web server answering 503, or PHP stopped; Idno has no maintenance mode) it is run again until it exits 0, then `config.ini` is changed and the site started (an upload between the last copy and the switch would exist only in the old store, and a file linked to its post just as the copy read it would be copied without its link). `file_path_host` names a folder INSIDE the store and is not changed by a move; the id is how everything refers to a file (no record holds a path or the store's address), and `uploadpath` (with the `aws_*` settings) is the only thing that says where the store is. Tests: `Tests/Unit/Storage/Files/FilesMoverTest`, `FilesMoveTargetTest`, `Tests/Console/FilesMoveCommandTest`, and `S3ServiceTest::testAFolderOfFilesMovesToTheServiceAndBackByteForByte` (the doubles: `TamperedFilesystem`, and `FakeS3` which answers listings).
- Tests: `Tests/Unit/Storage/Files/`; against a real service (an S3-compatible server in Docker), `Tests/Storage/S3ServiceTest` (`composer test:s3`, see docs/agents/testing.md).

The container's services and the legacy filesystem:

- `Entity::linkAttachedFiles()` writes `attached_entity_id` on a post's files at each save and answers false only when a file that is there could not be linked (the store failed); a file that is gone, and a filesystem that keeps the default `Idno\Files\FileSystem::updateMetadata()` (it has nothing to link, as that class documents), are not failures. `Entity::save()` refuses a post that is not public and published when it answers false, and tells the member (one translated sentence).

- `League\Flysystem\FilesystemOperator` and `Idno\Storage\Files\FileStore` are public container
  services built at runtime, when first fetched, by `Idno\Legacy\LegacyFileStoreFactory`
  (`FilesystemFactory::fromConfig()` of the `BootConfig`; a `FileStore` whose base directory is a
  closure returning `Idno::site()->config()->getFileBaseDirName()`, asked at each call, so the
  `file_path_host` setting and the `file/path/host` event apply; a `beforeWrite` closure, `Config::settleFilesFolderForWrite()`, settles and keeps the folder before a file is first written, and refuses the write when the folder cannot be found). Like the storage services they need
  the legacy application; with no `uploadpath` fetching them throws a `\LogicException`.
- `Idno::site()->filesystem()` is `Idno\Legacy\FlysystemFileSystem` (and its files
  `Idno\Legacy\FlysystemFile`), built by `LegacyServiceFactory::filesystem()` from closures that fetch
  the `FileStore` and the logger at first use (the filesystem is built before the logger, the session
  and the language exist; keep it so). An empty or `local` `filesystem` setting with an `uploadpath`
  gives it, whether the path is a directory or `s3://<bucket>/<prefix>/`; any other value is a class
  named through `componentFactory()`, falling back to it. With no `filesystem` setting a database backend class
  that supplies its own (`db()->getFilesystem()`) keeps it. No `uploadpath` and nothing else: null. The `filesystem`
  setting is deprecated: S3 needs no plugin, just an `s3://` upload path. The legacy API never threw:
  the shim logs what the store can throw (a `FileStoreException`, Flysystem's `FilesystemException`, the
  factory's `\LogicException`) with a fixed message and returns false (`findOne()` false; a failed
  `storeFile()` or `storeContent()` also adds the two session messages the old local filesystem
  added): no failure of the store becomes the 500 page, whose message can hold a server path.
  `FlysystemFile::$internal_filename` is the upload root joined with `FileStore::path()` on a local
  directory and `''` on S3. `Idno\Files\LocalFileSystem`, `LocalFile` and `CDNStorable` are gone;
  `Idno\Files\FileSystem` and `File` remain the bases.
- The file page (`Idno\Http\Controller\FileController`, see "Site pages, routed pages and legacy pages" (docs/agents/routes-and-site-pages.md)) opens a range request's bytes with `ServedFile::openRange($from, $to)`
  (`FlysystemFile::getRangeResource()`, `FileStore::readRange()`: one ranged read on S3, a positioned stream on disk; `FileStream::seekTo()` stays for a file that cannot read a range), and
  streams the range's bytes (both positions inclusive) to the output 8 KiB at a time with `FileStream::streamRange()` (a range of any size is never held in memory: `Tests/Pages/File/LargeRangeStreamingTest`, 64 MiB under `memory_limit=32M`, and `Tests/Characterisation/FileStreamingTest` through the page), which stops at the end of the stream or on an empty or
  failed read (a stream shorter than the stored size never makes the page wait). Both it and `streamAll()` (the
  whole file), when they echo, first end every active output buffer with `FileStream::endOutputBuffers()` (flushing
  what was buffered, so earlier output keeps its place), which the store's `passThroughBytes()` also uses: with
  `output_buffering` on, a large file is never accumulated in memory (pinned in
  `Tests/Pages/File/LargeRangeStreamingTest` under two nested buffers and a 32M limit).
  The cache pool (see "The cache" (docs/agents/cache.md)), the Purifier cache and the Twig cache never use an `s3://` upload path as a
  directory: the Purifier and Twig caches use the kernel's cache directory instead.
- The base directory is `Config::getFileBaseDirName()`: `file_path_host`, else the folder that holds the site's files, found once and then stored as `file_path_host` (`FilesFolderChoice`: the `url` host's, a previous address's that holds files, or the one folder of the upload directory in which a file the site's own records attach is found; never a folder that cannot be proved the site's), and then the
  `file/path/host` event: see "The site's host and its files' folder" (docs/agents/configuration.md).
- Deliberate differences from the old local filesystem: deleting a file removes its `.data` file too;
  an SQL site with an `uploadpath` and no `filesystem` setting stores files locally (it had no
  filesystem); `file_path_host` and the `file/path/host` event work for new uploads (the old code made
  the directories under the site's host and wrote under the configured name); a file id that is not 24
  or 32 hex digits is not found, whatever is on disk.
- Tests: `Tests/Kernel/LegacyFileSystemTest` (a temporary upload directory of its own),
  `Tests/Characterisation/FileServingTest` (the file page over HTTP, a range served with exactly its bytes),
  `Tests/Core/FilesystemTest`.

#### The settings store

The legacy application keeps the site's configuration as ONE document in the collection `config`
(`Idno\Core\Config` reads "the latest record of `config`" and saves "this record to `config`").
`Idno\Storage\SettingsRecordStore` (built with new: the store it decorates, the connection, a
`Dialect` and `RecordDefaults`; `COLLECTION` is `config`) serves that collection from `idno_settings`
and passes every other collection to the inner store unchanged. The container's `RecordStore` is one,
over a `JsonRecordStore`.

- Layout: one row per top-level key of the document. `name` is the key (case-sensitive, binary
  collation; at most 190 bytes), `value` the key's value as JSON text (`json_encode()` with no flags,
  as `JsonRecordStore` encodes a document, so a value reads back as the JSON store gives it: a whole
  float is written as `json_encode()` writes it, nested key order is kept) and `position` the key's
  index in the document: reads are `order by position`, so the keys come back in the order they
  were saved. An integer key of a document is a string key of the table and comes back as an int key
  (what `json_decode()` gives for an object). `SettingsRecordStore::rowsOf($document)` returns
  `key => JSON` in document order (the position is the index); it is pure and static, applies no
  defaults and throws `\InvalidArgumentException` for a document the table cannot hold: a later step
  writes settings rows with it while the application is not running.
- The collection holds at most one document (a deliberate difference from the old `config` table,
  which could hold several): saving a record with another `_id` replaces the document, and
  `count()` is 0 or 1. The collection name is reduced as the other stores reduce it (`Config` is
  `config`).
- `save()` fills in the defaults as the inner store does, then in ONE transaction deletes EVERY row
  (`delete from idno_settings`) and inserts one row per key. The delete comes first because it is a
  write that depends on no earlier read: it takes the write lock before anything is decided, so two
  saves are serialised and the table holds exactly one of the two documents (an earlier read of the
  existing keys let a concurrent save's new key survive on MySQL). A save that cannot get the lock in
  time (a lock wait timeout or deadlock on MySQL/MariaDB, SQLite's busy timeout) is refused data:
  false, the previous document intact. It returns the `_id`. It also returns false, leaving the
  previous document untouched, for a save the data makes impossible: a value that cannot be encoded
  as JSON, an empty key, a key over 190 bytes (counted in bytes, on every engine) or not UTF-8, or a
  key ending in a space (`utf8mb4_bin` pads with spaces, so on MySQL and MariaDB `a` and `a ` would
  be the same key: refused everywhere instead of merged on one engine), and for a refusal by the
  database (`Dialect::isRefusedData()`). A `created` that is not a timestamp throws
  `\InvalidArgumentException`. Any other failure is thrown after the transaction is rolled back,
  with nothing stored and the connection usable; a missing `idno_settings` is such a failure, not
  an unknown collection (pinned by `testAFailingStatementIsThrownAndRolledBack`, which fails the
  begin, the delete, each insert and the commit in turn, `testAMissingSettingsTableIsThrown`, and,
  with a second connection, the two-writer tests of `SettingsRecordStoreContract`).
- `findLatest()`, `findById()`, `findByUuid()`, `find()` and `count()` assemble the document from
  the rows (one `select`) and, for criteria, evaluate them on it with an `InMemoryRecordStore`
  (the reference implementation of the rules: nothing is matched twice). `find()` returns the
  document or nothing, honouring `limit` and `offset`. A stored document the in-memory evaluator
  cannot hold (a row whose JSON decodes to a value with no JSON text, such as `1e999`, which is INF)
  makes `find()` and `count()` throw `\UnexpectedValueException`; the plain finders return it. Search
  text is not normalised (no quote normaliser). `delete($id)` is atomic: in one transaction a
  conditional `delete ... where name = '_id' and value in (...)` removes the `_id` row only if it
  still holds the id (and holds its lock), then every other row; any other id, or a document that
  replaced the first a moment ago, is "no such record" (true) and nothing is removed. `deleteAll()`
  removes every row.

#### Declared indexed fields

A query on a document field scans the table (it is computed from `data`). An entity class can
declare a top-level field as indexed, with a repeatable attribute directly above the class, next to
its `#[AsEntity]`: `#[\Idno\Storage\Attribute\IndexedField('slug')]` (options: `unique: true`,
`length: 1..255`). Declare a field only because hot queries look it up; never for correctness.

- The name matches `[a-z0-9_]{1,48}` and is not a `RecordIndex::COLUMN_FIELDS` name (`uuid`, `_id`,
  `entity_subtype`, `owner`, `publish_status`, `created` have columns of their own); the attribute
  throws `\InvalidArgumentException` otherwise, and the dialects check it again where they build
  DDL or SQL (the JSON path in DDL cannot be a bound parameter, so it is written only from the
  validated name).
- What exists: on MySQL/MariaDB a `VIRTUAL` generated column `ix_<field>` of `idno_<collection>`
  (`LONGTEXT`, `utf8mb4_unicode_520_ci`) and an index `ix_<field>` on its first `length` characters
  (default 255; unique when declared, so unique on the prefix; comparisons are always on the whole
  value); on SQLite an index `idno_<collection>_ix_<field>` on an expression, `COLLATE NOCASE`, over
  the whole value (`length` is ignored). The indexed value is the field's query value when it holds
  a scalar (the same SQL definition the ad-hoc path uses: `MySqlDialect::text()`,
  `SqliteDialect::scalarText()`), NULL when it is absent or holds an array or object. On MariaDB a
  string is unquoted with `JSON_VALUE()` (its `JSON_UNQUOTE()` returns utf8mb3 and loses four-byte
  characters); on MySQL with `JSON_UNQUOTE()` (its `JSON_VALUE()` returns a `VARCHAR(512)`).
  `SchemaCatalog::indexedFields()` lists them.
- Queries: `JsonRecordStore` compares a field the catalog lists as indexed for the collection with
  its indexed value (`Dialect::indexedFieldValue()`, a plain comparison through
  `Dialect::textComparison()`: MySQL's `t.ix_<field>`, never the `JSON_TABLE` semi-join; on SQLite
  the indexed expression, which SQLite matches to the index for `=` and `in`). So the field matches
  scalar values only; every other result is the same before and after the index exists, for every
  operator (pinned by `Tests/Storage/Contract/IndexedFieldsContract`, run on SQLite in the unit tier,
  `Tests/Unit/Storage/IndexedFieldsSqliteTest`, and on MySQL and MariaDB,
  `Tests/Storage/IndexedFieldsMySqlTest`, which also EXPLAINs the hot queries on the core
  declarations). The store and `IndexedFields` must share the `SchemaCatalog` (the container's is
  one shared service), or the store sees a new index only after its own catalog is forgotten.
- `Idno\Storage\IndexedFields` (a public container service: the connection, the container's
  `Dialect`, built by `DialectFactory` from the boot configuration, and the `SchemaCatalog`; fetching
  it on a site whose database is not SQL throws a `\LogicException`): `reconcile(...$classes)` applies
  the declarations of each class AND its parent classes to the collection of the class's OWN
  `#[AsEntity]` (a class without one creates nothing by itself; `Idno\Common\Entity`'s declarations
  reach `entities`, `reader` and `site` through its subclasses), skips a collection whose table does
  not exist (nothing created, nothing reported), creates what is missing (idempotent; an interrupted
  creation is completed; a column or index a concurrent request made first, `Dialect::isAlreadyDefined()`,
  is no failure), calls `SchemaCatalog::forget()`, and returns the `collection.field` names it
  created. An index is never dropped or altered: a removed declaration leaves its index (and with it
  the scalar-only matching of that field, until the database is recreated; the rig's databases must
  be recreated, `composer test:down` then `test:up...`, after a declaration is removed), and a
  declaration whose options differ from the existing index changes nothing and is listed by
  `conflicts()` (of the last call). So a RELEASED declaration can never be withdrawn by deleting the
  attribute: that needs a migration that drops the column and its index. Every declaration is read and validated before any DDL.
  `reconcileDirectory($dir)` reconciles what `EntityClassFinder::in($dir)` finds: PHP files with a
  line that starts (after indentation) with `#[AsEntity` or `#[IndexedField` (imported or fully
  qualified; a mention in a comment or docblock does not count), the class name derived
  from the path (PSR-4 under the project, or under the nearest `Idno`/`IdnoPlugins` directory outside
  it), loaded through the autoloader (never `require`), confirmed by reflection; a file that fails to
  load is skipped.
- When it runs. CORE declarations (classes under `Idno/`): created by the upgrade (the upgrade page's
  steps and `idno:upgrade`) before any copy, on the still empty tables, held by the newest migration
  (a failure keeps the site closed); a new core declaration ships with a new, empty migration.
  PLUGIN declarations, bundled plugins included: created when the plugin is enabled in the admin panel
  (`Idno\Http\Controller\ExtensionsController`, through `Extensions::reconcilePluginIndexes()`; skipped on a non-SQL site; a failure is logged and shown as an error
  message, and the plugin is enabled anyway), and by `php bin/console idno:upgrade` for every enabled
  plugin, after the schema is current and any copy has finished (a failure is a warning: the plugin is
  skipped). The upgrade page never creates them: a site upgraded only through the browser has no
  plugin indexes until one of those happens: slower plugin queries, and the same results as long as
  every record of the collection holds a single value in each declared field, which is what a
  declaration promises; a record holding a list or object in a declared field is matched by queries
  on that field only until the index exists (so two upgraded copies of the same data can answer
  differently where that promise is broken). A plugin's
  failure never closes the site; a plugin that is there but not enabled is never reconciled by the
  upgrade. On a
  database without the tables (a 1.x site not yet upgraded) enabling a plugin creates nothing (pinned
  by `Tests/Kernel/PluginIndexedFieldsTest`, on private databases).
- Core declarations (pinned by `Tests/Kernel/EntityAliasesTest`, and by `UpgradeCommandTest::CORE_INDEXES`): `Idno\Common\Entity`:
  `slug`, `shorturl`, `url`, `canonical` (not `access`: the baseline schema indexes it itself, see
  "The schema (migrations)"); `User`: `handle`, `email` (not `admin`: `AccessGroup`, in
  the same collection, stores `admin`, `read` and `write` as lists of member record ids, and
  `User::getXAccessGroupIDs('admin')` looks groups up by them; pinned by
  `Tests/Data/AccessGroupPermissionLookupTest`); `Site`: `domain`;
  `Invitation`: `email`, `code`; `AsynchronousQueuedEvent`: `queue`; `UnfurledUrl`: `source_url`. A new declaration on a core
  class ships with a new, empty migration, so that sites reconcile it on upgrade. The classes of the removed feed reader (`Reader\Feed`, `Subscription` and `FeedItem`: `feed_url`) declared
  fields too, and are not declared any more (see "The feed reader is removed" (docs/agents/pages/home-feeds-discovery.md)): an index is never dropped, so a database made by an earlier build keeps them, and with no class stored in the
  collection `reader` the entity-level declarations no longer reach it either.
- Bundled plugin declarations (plugin declarations, created as above, not by the upgrade page):
  `StaticPages\StaticPage`: `category`; `ActivityPub\Entities\ActivityPubFollower`: `actor_uri`,
  `user_id` (the member's record id; the upgrade converts the public id an earlier follower held in `user_uuid`, and a follower with only that key is ignored); `IndiePub\Entities\IssuedToken`: `key_hash` (the SHA-256 of an access token; see "IndiePub" in
  docs/agents/plugins.md). None of the core or bundled declarations is unique (nothing enforces uniqueness today;
  a unique index would make saves fail on existing sites).
- A warning for anyone declaring a field: a declaration applies to the whole collection table, not
  to one class's entities. A field with a declared index matches scalar values only, so declaring a
  field that other code stores lists or objects in changes what queries on that field match, for
  everyone. Before declaring one, grep where the field is assigned (`->field =`, `['field']`,
  `'field' =>`) in `Idno/` and `IdnoPlugins/`, for EVERY class of the collection.
- Plugin authors: `docs/developers/plugins/indexed-fields.md`.

- A post's `owner` and `access`, and the members of an `AccessGroup`, are record ids (`_id`) for new and re-saved records; the upgrade and the import convert the older records' public ids, and a value that is still not an id (a record the upgrade left alone) grants nothing: an `owner` that is a public id is nobody's, so only an administrator edits the post; an `access` that is a group's public id is read by nobody but an administrator; a group's list that holds a public id names no one. Readers compare exactly: `refersTo()` is an `_id` comparison, owner criteria are `['owner' => $user->getID()]`, `getObject()` and `RepositoryDataConcierge::getObject()` take an id. `Entity::getOwnerID()` returns the stored value, `getOwner()` the `User` it names, and `User::getOwnerID()` the account's own id. `save()` still converts what code gave it (`setOwner()`, `setAccess()`, `AccessGroup::addMember()` take a public id once, with a deprecation line). The archive exporter writes the stored `access` as it is.

#### What a stored reference holds

A reference to a record of this site is its record id (`_id`); a value other servers hold is the public id (`uuid`). Fields: `owner`, `access` (an id, or `PUBLIC`/`SITE`), a group's members, `following` (keys; a 1.x list also holds people as values under number keys, `[0 => id, id => details]`: the upgrade and the import keep that shape with ids, and `User::getFollowingArray()` reads such a value as a person, so the readers see everyone; the next follow or unfollow writes the keyed shape), `closed_account_ids` (the set every reader uses; `closed_accounts`, the public ids, is still written, for the way back to 1.x, and read by nothing), `account_id` of a reserved handle, `invited_by`, `user_id` of an ActivityPub follower, `object_context_id` of a like, `attached_entity_id` of a file's metadata, the `subscribe` list of a WebSub pending list, `account_id`/`user_id` of queued events. No reader accepts the public id: the one lookup by public id that stays is the file reader's, for a file that has no `attached_entity_id` (`LegacyStoredFiles`; listed in `IdentityReferenceGuardTest` with its reason). The upgrade from 1.x converts these fields when it copies (the Convert phase of "Copying a 1.x database"): `following` keeps its shape with its keys re-written, a Like's `object_context_uuid`, a follower's and a token's `user_uuid` and a reserved handle's `account_uuid` become `object_context_id`, `user_id` and `account_id` (the old key is removed), a stored file's metadata gains `attached_entity_id` and keeps `attached_entity`, and `closed_accounts` is kept beside `closed_account_ids`. The `owner` column is `RecordIndex::owner()` of the document, for the save path and the conversion alike. The ban fields of a member are `banned` (time), `ban_reason`, `ban_hides_profile` and `banned_by` (the administrator's record id, a scalar the upgrade keeps and does not list); a post taken down has `moderation_status` (`removed` or `hidden`, also written to `publish_status`) and `moderation_prior_status` (what it was, put back by `unmoderate()`).

## Addresses of the site itself are not stored in records

A record holds ids, not the address the site had when it was written, so a site that moves needs no rewrite of its data.

- A comment (annotation) is stored under a bare key and records its author by `owner_id`; its address, and its made-here author's address, name and picture, are made when it is drawn (`docs/agents/pages/permalink-and-annotations.md`). Keys stored under the whole address are kept and found by their last part.
- An attachment of a stored file holds the file's `_id` and its `filename`, `mime_type` and `length`; `Entity::attachFile()` stores no `url`. `Entity::getAttachments()` makes `url` for an attachment that has an `_id`, as `<site>/file/<id>/<urlencoded filename>` (`Entity::storedFileAddress()`; an `http` or `https` value that was stored keeps the tail it had, so the address is the same one an unmoved site always printed; a stored value that is not an address, such as the exporter's relative path, is kept; an attachment with no `_id`, such as a remote file, is as stored). It does not change what the entity stores. A photo's thumbnails are `thumbs_<label>[filename] = [id, name]`, and `Photo::thumbnailUrl()` makes the address the same way (an older record that holds a `url` is read as before). Read an attachment through `getAttachments()`, a thumbnail through `thumbnailUrl()`, not from the stored array.
- IndieAuth codes and tokens store no `me` (`docs/agents/plugins.md`).

#### The check of the file store

`Idno\Storage\Files\FilesCheck` is the honest answer to "does the store work": it writes one small object (`.idno-files-check-<random>` at the root of the prefix), reads it back and deletes it (three requests, never a listing), on the store the site's own settings build (`FilesystemFactory`, so the proxy, the certificate and the endpoint rules apply). It answers with a `kind` (`ok`, `setting`, `unreachable`, `credentials`, `permission`, `missing` bucket, `region`, `other`), the `step` that failed and a `detail`. The service's own error text is never kept, so nothing in it can hold a key, a signature or the bucket's address; a configuration error (`TechnicalException`, a `\LogicException`) is `setting` and names the setting only. A directory store has no check (the existing folder test is the answer). Callers: the Diagnostics page (administrators only, one probe each time the page is drawn: `SiteAdministration::objectStorageCheck()`), `idno:install` and the web installer (before anything is written), and the upgrade (`UploadedFiles::problem()`).

The Diagnostics page's `uploadFolder()` fact does not call `realpath()` on an `s3://` path. Doubles: `Tests/Unit/Storage/Files/FakeS3` (`failWith` answers a status, `[status, code]` or a transport error) and, for the installer's web server, `Tests/Support/fake-object-store-router.php`.
