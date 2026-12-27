<?php

declare(strict_types=1);

namespace Idno\Upgrade\Mongo;

use Doctrine\DBAL\Connection;
use Idno\Storage\AttributeTypeMap;
use Idno\Storage\Files\FileStore;
use Idno\Storage\IndexedFields;
use Idno\Storage\JsonRecordStore;
use Idno\Storage\Platform\Dialect;
use Idno\Storage\Platform\MySqlDialect;
use Idno\Storage\Platform\SqliteDialect;
use Idno\Storage\QuoteNormaliser;
use Idno\Storage\SchemaCatalog;
use Idno\Storage\SchemaMigrator;
use Idno\Storage\SettingsRecordStore;
use Idno\Upgrade\HomepageTypesPlugin;
use Idno\Upgrade\LegacyPagesPlugin;
use Idno\Upgrade\RetiredHub;
use Idno\Upgrade\RowWriter;
use Idno\Upgrade\ServerVersion;
use Psr\Log\LoggerInterface;

/**
 * Moves an Idno site's data out of its MongoDB database (a MongoSource) into a NEW, EMPTY SQL
 * database (MySQL, MariaDB or SQLite), and its GridFS files into a FileStore. In order:
 *
 *  1. the target must hold no table at all, else nothing is done (a \RuntimeException);
 *  2. every schema migration but the newest, then the indexes the core entity classes (Idno/) declare;
 *  3. (after step 4, whose settings say where the files are, and after the check that a source that has files can name their folder)
 *     `entities`, `reader` and `site`, each in `_id` order: a document needs an `_id` and a non-empty
 *     string `uuid`, its keys are unescaped (MongoDocument), and it is saved through a JsonRecordStore
 *     whose RecordDefaults fill in nothing (ImportRecordDefaults), with the entities' type aliases
 *     (AttributeTypeMap) and the site's search text (the quotes normalised as the site normalises them),
 *     then read back and compared with what the store writes (the document, with `siteid` null and
 *     `owner` '' when they are empty, as every save of the site's stores does). A document without an
 *     `_id` or a uuid, one with a value that has no JSON form, one whose `_id` (under the database's
 *     collation) or uuid another imported record holds, one the store refuses: a row of
 *     `idno_upgrade_rejects` with its Extended JSON and why. Of two records with one uuid, the one
 *     with the smaller `_id` is kept;
 *  4. `config`: the document the MongoDB backend loaded, as MongoDB itself answers the backend's own
 *     query (MongoSource::loadedConfigurationId()), becomes the settings (`idno_settings`, written as
 *     SettingsRecordStore::rowsOf() lays it out, no defaults, read back through a
 *     SettingsRecordStore); every other `config` document is the reject `superseded configuration`.
 *     When that document cannot be the settings (no plain form, keys the settings table refuses), the
 *     import STOPS saying why: another document is never taken in its place;
 *  5. the GridFS files, in `_id` order: each stored under its own id (FileStore::storeAs()) with its
 *     metadata, streamed, and verified: its size, the SHA-256 of the stored bytes against the bytes
 *     read, and the md5 GridFS recorded, when it did. A file already in the store with the same
 *     length, the same bytes and the same metadata (the marks an earlier run's reference pass wrote
 *     set aside) is skipped, its metadata put back to the source's;
 *  6. the references (ImportedReferences): the references the records hold become record ids, as an
 *     upgraded 1.x site's are, the files the posts attach are marked with their post, and what names
 *     no record is left as it was and listed (`idno_upgrade_unresolved`). The first pass above is
 *     unchanged (its read-back is compared with the source); this one is separate so that
 *     comparison stays exact. When the site's file directory was used and the settings name none, it
 *     is written as the setting `file_path_host`. Idempotent (a second run writes nothing); a pass
 *     that failed or was interrupted means starting the import again on a new, empty database, like
 *     any other failure;
 *  7. the counts: every collection's rows and rejects in the target must be what was imported and
 *     rejected, and what was read must be what the source counted when the import began (a site still
 *     writing to MongoDB makes them differ);
 *  8. LAST, the newest migration. Until it is recorded the target is not "current": the importer's
 *     own completion check and `idno:upgrade --status` say a migration is pending. That does NOT keep a
 *     site closed: a site whose config.ini named an unfinished or failed target would show its upgrade
 *     page, whose steps run the pending migration, and open on partial data. The protection is that
 *     config.ini names MongoDB until the command has exited 0 (touchedTarget() tells the command to
 *     say so after a failure).
 *
 * The settings are the loaded configuration document as it was, but for what HomepageTypesPlugin::added() does to the stored `plugins` (it appends the home page plugin for a site that had chosen its content types)
 * and LegacyPagesPlugin::added() (it appends the plugin that serves a 1.x plugin's pages, for every site); the read-back compares with the document including them.
 * Both read the boot configuration (`$boot`, BootConfig::all()) to keep the plugins the site ran on (StoredPlugins).
 *
 * Every other collection is named in the result (`notImported`) and not imported. A \RuntimeException
 * (its message is for the console) stops the import at the first problem it cannot count: a target
 * that is not empty, a read-back that differs, a file whose size or bytes differ, counts that do not
 * add up; any other failure (the database, the source, the filesystem) is thrown as it is. A stopped
 * import leaves the target incomplete (its newest migration not recorded): it must never be used; drop
 * it and import again into a new, empty database. Each reject is logged (a warning on the logger) and reported.
 *
 * It runs while the legacy application is NOT booted: it uses nothing of it. Built with new by the
 * import command: not a container service.
 */
final class MongoImporter
{
    /** The collections imported record by record, in this order. */
    public const COLLECTIONS = ['entities', 'reader', 'site'];

    public const CONFIG = 'config';

    /** GridFS's collections: imported as files. */
    public const GRIDFS = ['fs.files', 'fs.chunks'];

    public const SUPERSEDED = 'superseded configuration';

    /** A site keeps its configuration in one document; more than this many stops the import. */
    public const MAX_CONFIGS = 1000;

    /** Records saved per transaction. */
    private const BATCH = 200;

    /** How often (in documents) a collection's progress is reported. */
    private const REPORT_EVERY = 1000;

    /** The most unresolved references the result carries for the console. */
    private const UNRESOLVED_SHOWN = 20;

    /** The bytes read from a source stream at a time. */
    private const PIECE = 1 << 20;

    private ?array $settings = null;

    private ?Dialect $dialect = null;

    private bool $touched = false;

    /**
     * Takes the MongoDB source, the target database, the file store and the optional pieces the import chooses the files folder and addresses with.
     *
     * @param array<int|string, mixed> $boot the boot configuration (BootConfig::all()): the plugins the site ran on are kept (StoredPlugins)
     */
    public function __construct(
        private readonly MongoSource $source,
        private readonly Connection $target,
        private readonly FileStore $files,
        private readonly LoggerInterface $logger,
        private readonly ?\Closure $filesFolder = null,
        private readonly ?\Idno\Upgrade\References\KnownAddresses $knownAddresses = null,
        private readonly array $boot = [],
    )
    {
    }

    /**
     * Imports a whole MongoDB database into the new, empty target database.
     *
     * @param \Closure(string): void $report receives one line at a time (progress, rejects)
     *
     * @return array{collections: array<string, array{source: int, imported: int, rejected: int}>, files: array{source: int, copied: int, skipped: int, bytes: int}, notImported: list<string>, references: array{rewritten: int, filesMarked: int, filesMissing: int, filesClaimed: int, unresolved: int, shown: list<array{collection: string, record_id: string, field: string, value: string}>}} What was imported: the counts for each collection, the files copied, the source collections that were not imported, and the reference conversion
     *
     * @throws \RuntimeException when the target is not empty, a read-back differs, a file's size or bytes differ, or the counts do not add up
     */
    public function run(\Closure $report): array
    {
        $dialect = $this->dialect = $this->targetDialect();
        $catalog = new SchemaCatalog($this->target);
        $tables = $catalog->tables();
        if ($tables !== []) {
            throw new \RuntimeException(sprintf(
                'The target database is not empty (it holds %s): the import needs a new, empty database. Nothing was written.',
                implode(', ', $tables),
            ));
        }

        // The source is asked first, so that a MongoDB server that cannot be reached (or refuses the
        // credentials) stops the import before anything is written to the target.
        $all = $this->source->collections();

        $migrator = new SchemaMigrator($this->target);
        $this->touched = true;
        // The newest migration is held back until everything is in (step 8): the target stays "not
        // current" for the completion check below and for `idno:upgrade --status`. It does not keep a
        // site closed (its upgrade page would run the migration): nothing may point a site at the
        // target before the command has exited 0.
        $migrator->migrate(exceptLast: true);
        $catalog->forget();
        $indexes = new IndexedFields($this->target, $dialect, $catalog);
        $indexes->reconcileDirectory(dirname(__DIR__, 2));
        if ($indexes->conflicts() !== []) {
            throw new \RuntimeException('The new database\'s field indexes differ from what the entity classes declare: ' . implode('; ', $indexes->conflicts()));
        }
        $report('Created the schema and the field indexes.');

        $store = new JsonRecordStore(
            $this->target,
            $dialect,
            new ImportRecordDefaults(),
            new AttributeTypeMap(),
            $catalog,
            QuoteNormaliser::normalise(...),
            true,
            false,
        );

        // The settings first: they say where the files are (`file_path_host`), which a source that has files must know before any record is imported
        $config = $this->importConfig($dialect, $store, $report);
        $this->requireFilesFolder();
        $collections = [];
        foreach (self::COLLECTIONS as $collection) {
            $collections[$collection] = $this->importCollection($collection, $store, $report);
        }
        $collections[self::CONFIG] = $config;
        $files = $this->importFiles($report);
        $this->nameFilesFolder($dialect);
        $references = $this->convertReferences($store, $dialect, $report);

        $this->verifyCounts($collections, $dialect);

        $migrator->migrate();
        if ($migrator->pending() !== []) {
            throw new \RuntimeException('The newest schema migration could not be recorded.');
        }

        return [
            'collections' => $collections,
            'files' => $files,
            'notImported' => array_values(array_diff($all, self::COLLECTIONS, [self::CONFIG], self::GRIDFS)),
            'references' => $references,
        ];
    }

    /**
     * Whether the run has written to the target (created any table): after a failure, the target is
     * then incomplete and must be dropped.
     */
    public function touchedTarget(): bool
    {
        return $this->touched;
    }

    /**
     * The configuration document that became the settings, once the import has imported the configuration (the first thing it imports after the schema: null
     * before, or when there was none). It is what the command's files folder is chosen from.
     *
     * @return array<array-key, mixed>|null The configuration document as it became the settings, or null before it was imported or when there was none.
     */
    public function settings(): ?array
    {
        return $this->settings;
    }

    /**
     * Imports every document of a collection, in batches, and rejects the ones that cannot be kept.
     *
     * @param string                 $collection The collection name.
     * @param JsonRecordStore        $store      The record store the documents are saved through.
     * @param \Closure(string): void $report     Receives one line at a time (progress, rejects).
     *
     * @return array{source: int, imported: int, rejected: int} How many documents were read, imported and rejected.
     */
    private function importCollection(string $collection, JsonRecordStore $store, \Closure $report): array
    {
        $counted = $this->source->count($collection);
        $read = $imported = $rejected = 0;
        $this->target->beginTransaction();
        try {
            foreach ($this->source->documents($collection) as $item) {
                ++$read;
                $reason = $this->importDocument($collection, $item, $store);
                if ($reason === null) {
                    ++$imported;
                } else {
                    ++$rejected;
                    $this->reject($collection, $item, $reason, $report);
                }
                if ($read % self::BATCH === 0) {
                    $this->target->commit();
                    $this->target->beginTransaction();
                }
                if ($read % self::REPORT_EVERY === 0) {
                    $report(sprintf('%s: %d of %d read', $collection, $read, $counted));
                }
            }
            $this->target->commit();
        } catch (\Throwable $e) {
            $this->rollBack();

            throw $e;
        }
        if ($read !== $counted) {
            throw new \RuntimeException(sprintf(
                'The collection %s held %d documents when the import began and %d were read: the MongoDB database is still being written to. Stop every process of the site and import again into a new, empty database.',
                $collection,
                $counted,
                $read,
            ));
        }
        $report(sprintf('%s: %d imported, %d rejected (of %d).', $collection, $imported, $rejected, $read));

        return ['source' => $read, 'imported' => $imported, 'rejected' => $rejected];
    }

    /**
     * Saves one document: null when it is imported, else why it is a reject.
     *
     * @param string                                                             $collection The collection the document is in.
     * @param array{id: string, document: ?array, reason: ?string, json: string} $item       The document as the source read it: its id, the decoded document (null when it cannot be read), why not, and its JSON text.
     * @param JsonRecordStore                                                    $store      The record store to save it through.
     */
    private function importDocument(string $collection, array $item, JsonRecordStore $store): ?string
    {
        if ($item['document'] === null) {
            return $item['reason'] ?? 'the document cannot be read';
        }
        try {
            $document = MongoDocument::unescapeKeys($item['document']);
        } catch (\UnexpectedValueException $e) {
            return $e->getMessage();
        }
        $id = $document['_id'] ?? null;
        if (!is_string($id) && !is_int($id) || empty($id)) {
            return 'the document has no _id the database can keep';
        }
        $id = (string) $id;
        $uuid = $document['uuid'] ?? null;
        if (!is_string($uuid) || empty($uuid)) {
            return 'the document has no uuid';
        }
        if (json_encode($document) === false) {
            return 'the document cannot be encoded as JSON: ' . json_last_error_msg();
        }
        // The store saves by id: an id another record holds (under the database's collation) would
        // replace that record.
        $holder = $store->findById($collection, $id);
        if ($holder !== null) {
            return sprintf('another record has the same _id under the database\'s collation (%s)', self::text($holder['_id'] ?? ''));
        }

        try {
            $saved = $store->save($collection, $document);
        } catch (\InvalidArgumentException $e) {
            return 'the record cannot be indexed: ' . $e->getMessage();
        }
        if ($saved === false) {
            $other = $store->findByUuid($collection, $uuid);
            if ($other !== null && (string) ($other['_id'] ?? '') !== $id) {
                return sprintf('another record has the same uuid under the database\'s collation (%s)', self::text($other['_id'] ?? ''));
            }

            return 'the database refused the record';
        }

        // What the store wrote: the document, with what every save of the site's stores fills in.
        $written = $document;
        if (empty($written['siteid'])) {
            $written['siteid'] = null;
        }
        if (empty($written['owner'])) {
            $written['owner'] = '';
        }
        $expected = json_decode((string) json_encode($written), true);
        $back = $store->findById($collection, $saved);
        if ($saved !== $id || $back !== $expected) {
            throw new \RuntimeException(sprintf(
                'The %s record %s did not read back from the new database as it was written: the import stopped. Import again into a new, empty database.',
                $collection,
                $id,
            ));
        }

        return null;
    }

    /**
     * Imports the configuration document the site ran with as the settings; every other document of the collection is rejected.
     *
     * @param Dialect                $dialect The target's SQL dialect.
     * @param JsonRecordStore        $store   The record store the settings are read back through.
     * @param \Closure(string): void $report  Receives one line at a time (progress, rejects).
     *
     * @return array{source: int, imported: int, rejected: int} How many documents were read, imported (0 or 1) and rejected.
     */
    private function importConfig(Dialect $dialect, JsonRecordStore $store, \Closure $report): array
    {
        $counted = $this->source->count(self::CONFIG);
        // MongoDB's own answer to the backend's query: the document the site ran with.
        $loaded = $this->source->loadedConfigurationId();
        $chosen = null;
        $rejects = [];
        $read = 0;
        foreach ($this->source->documents(self::CONFIG) as $item) {
            if (++$read > self::MAX_CONFIGS) {
                throw new \RuntimeException(sprintf('The config collection holds more than %d documents: a site keeps its configuration in one. Nothing in MongoDB was changed; back it up (mongodump) before removing the stale ones, then import again into a new, empty database.', self::MAX_CONFIGS));
            }
            if ($loaded === null || $item['id'] !== $loaded) {
                $rejects[] = [$item, self::SUPERSEDED];
                continue;
            }
            try {
                if ($item['document'] === null) {
                    throw new \InvalidArgumentException($item['reason'] ?? 'the document cannot be read');
                }
                // a site that had chosen its home page content keeps the choice: the plugin that reads it is on the stored list; and a 1.x site keeps
                // its plugins' pages: the plugin that serves them is on it too
                $document = RetiredHub::without(LegacyPagesPlugin::added(HomepageTypesPlugin::added(MongoDocument::unescapeKeys($item['document']), $this->boot), $this->boot));
                SettingsRecordStore::rowsOf($document);
            } catch (\UnexpectedValueException | \InvalidArgumentException $e) {
                throw new \RuntimeException(sprintf(
                    'The configuration the site ran with (the config document %s) cannot be the settings: %s. The import stopped: no other configuration is taken in its place. Nothing in MongoDB was changed.',
                    self::text($item['id']),
                    $e->getMessage(),
                ), 0, $e);
            }
            $chosen = [$item, $document];
        }
        if ($read !== $counted) {
            throw new \RuntimeException(sprintf('The config collection held %d documents when the import began and %d were read: stop every process of the site and import again into a new, empty database.', $counted, $read));
        }
        if ($loaded !== null && $chosen === null) {
            throw new \RuntimeException(sprintf('MongoDB names the config document %s as the configuration, but it was not read: stop every process of the site and import again into a new, empty database.', self::text($loaded)));
        }

        $this->target->beginTransaction();
        try {
            if ($chosen !== null) {
                $this->writeSettings($chosen[1], $dialect);
            }
            foreach ($rejects as [$item, $reason]) {
                $this->reject(self::CONFIG, $item, $reason, $report);
            }
            $this->target->commit();
        } catch (\Throwable $e) {
            $this->rollBack();

            throw $e;
        }

        if ($chosen !== null) {
            $settings = new SettingsRecordStore($store, $this->target, $dialect, new ImportRecordDefaults());
            $expected = json_decode((string) json_encode($chosen[1]), true);
            if ($settings->findLatest(self::CONFIG) !== $expected) {
                throw new \RuntimeException('The configuration did not read back from the new database as it was written: the import stopped. Import again into a new, empty database.');
            }
            $this->settings = $chosen[1];
        }
        $imported = $chosen === null ? 0 : 1;
        $report(sprintf('config: %d imported as the settings, %d rejected (of %d).', $imported, count($rejects), $read));

        return ['source' => $read, 'imported' => $imported, 'rejected' => count($rejects)];
    }

    /**
     * The settings rows, laid out as SettingsRecordStore lays them out, with no defaults.
     *
     * @param array<array-key, mixed> $document The configuration document to write.
     * @param Dialect                 $dialect  The target's SQL dialect.
     */
    private function writeSettings(array $document, Dialect $dialect): void
    {
        $table = $dialect->quoteIdentifier(SettingsRecordStore::TABLE);
        $insert = 'insert into ' . $table . ' (' . implode(', ', array_map($dialect->quoteIdentifier(...), SettingsRecordStore::COLUMNS)) . ') values (?, ?, ?)';
        $this->target->executeStatement('delete from ' . $table);
        $position = 0;
        foreach (SettingsRecordStore::rowsOf($document) as $name => $json) {
            $this->target->executeStatement($insert, [(string) $name, $json, (string) $position++]);
        }
    }

    /**
     * A source that has files needs the folder they go into: when none can be named, the import stops before any record or file is imported, with the
     * message that says what to give. (A source with no files needs none: the files its posts attach are counted as missing.)
     */
    private function requireFilesFolder(): void
    {
        if ($this->source->fileCount() > 0) {
            $this->files->path(str_repeat('0', 24));
        }
    }

    /**
     * The directory the files were copied into is the site's `file_path_host` when its settings name none: the site then finds its files wherever its URL goes. Only
     * when the files' directory was used at all, and not when the command's own configuration pins it.
     */
    private function nameFilesFolder(Dialect $dialect): void
    {
        $folder = $this->filesFolder === null ? null : ($this->filesFolder)();
        if (!is_string($folder) || $folder === '' || $this->settings === null) {
            return;
        }
        $settings = new ImportedSettings($this->target, $dialect);
        $named = $settings->get('file_path_host');
        if (is_string($named) && trim($named) !== '') {
            return;
        }
        $this->target->beginTransaction();
        try {
            $settings->put('file_path_host', $folder);
            $this->target->commit();
        } catch (\Throwable $e) {
            $this->rollBack();

            throw $e;
        }
    }

    /**
     * Rewrites the references between records to record ids, marks the files with their posts and counts what could not be resolved.
     *
     * @param JsonRecordStore        $store   The record store the records are read and written through.
     * @param Dialect                $dialect The target's SQL dialect.
     * @param \Closure(string): void $report  Receives one line at a time.
     *
     * @return array{rewritten: int, filesMarked: int, filesMissing: int, filesClaimed: int, unresolved: int, shown: list<array{collection: string, record_id: string, field: string, value: string}>} The counts of records rewritten, files marked, files missing or already claimed, references left unresolved, and the first few of those
     */
    private function convertReferences(JsonRecordStore $store, Dialect $dialect, \Closure $report): array
    {
        $pass = new ImportedReferences($this->source, $store, $this->target, $dialect, $this->files, $this->knownAddresses);
        $tally = $pass->run($report);
        $unresolved = $pass->unresolved(self::UNRESOLVED_SHOWN);
        $report(sprintf(
            'references: %d records rewritten with ids, %d files marked with their post (%d not among the imported files, %d already another post\'s), %d references named no record and were left as they were.',
            $tally->rows,
            $tally->filesMarked,
            $tally->filesMissing,
            $tally->filesClaimed,
            $unresolved['count'],
        ));

        return [
            'rewritten' => $tally->rows,
            'filesMarked' => $tally->filesMarked,
            'filesMissing' => $tally->filesMissing,
            'filesClaimed' => $tally->filesClaimed,
            'unresolved' => $unresolved['count'],
            'shown' => $unresolved['first'],
        ];
    }

    /**
     * Copies every file of the source into the file store.
     *
     * @param \Closure(string): void $report Receives one line at a time (progress).
     *
     * @return array{source: int, copied: int, skipped: int, bytes: int} How many files were read, written, already there, and how many bytes were written.
     */
    private function importFiles(\Closure $report): array
    {
        $counted = $this->source->fileCount();
        $read = $copied = $skipped = $bytes = 0;
        foreach ($this->source->files() as $file) {
            ++$read;
            try {
                if ($this->importFile($file)) {
                    ++$copied;
                    $bytes += $file['length'];
                } else {
                    ++$skipped;
                }
            } finally {
                if (is_resource($file['stream'])) {
                    fclose($file['stream']);
                }
            }
            if ($read % self::REPORT_EVERY === 0) {
                $report(sprintf('files: %d of %d', $read, $counted));
            }
        }
        if ($read !== $counted) {
            throw new \RuntimeException(sprintf('GridFS held %d files when the import began and %d were read: stop every process of the site and import again into a new, empty database.', $counted, $read));
        }
        $report(sprintf('files: %d copied, %d already there (of %d), %d bytes.', $copied, $skipped, $read, $bytes));

        return ['source' => $read, 'copied' => $copied, 'skipped' => $skipped, 'bytes' => $bytes];
    }

    /**
     * Copies and verifies one file: true when it was written, false when it was there already.
     *
     * @param array{id: string, length: int, md5: ?string, metadata: array, stream: resource} $file The source's file: its id, length, recorded md5 (null when none), metadata and an open stream of its bytes.
     */
    private function importFile(array $file): bool
    {
        $id = $file['id'];
        if (preg_match('/^[a-f0-9]{24}(?:[a-f0-9]{8})?\z/i', $id) !== 1) {
            throw new \RuntimeException(ExtMongoSource::problem(self::text($id), 'has an id that is no file id, so the site could never serve it'));
        }
        $existing = $this->files->find($id);
        if ($existing !== null && $existing->size === $file['length']) {
            $same = $file['md5'] !== null
                ? $this->storedHash($id, 'md5') === $file['md5']
                : $this->storedHash($id, 'sha256') === $this->sourceHash($file['stream']);
            // What a run before this one wrote into the file (the marks of the reference pass) is set aside: it is not what the source says
            if ($same && self::unmarked($existing->metadata, $file['metadata']) === $file['metadata']) {
                // The file is the source's: its marks go, and this run's reference pass marks it afresh (the posts decide again, as they did the first time)
                $this->files->replaceMetadata($id, $file['metadata']);

                return false;
            }
            if ($file['md5'] === null) {
                // The source stream has been read to compare it: it cannot be copied in this run.
                throw new \RuntimeException(sprintf('The file %s is in the upload directory already, with the same length but other bytes or metadata: remove it (%s and its .data file) and import again into a new, empty database.', $id, $this->files->path($id)));
            }
        }

        $sha256 = hash_init('sha256');
        $md5 = hash_init('md5');
        $length = 0;
        $source = $file['stream'];
        $pieces = (static function () use ($source, $sha256, $md5, &$length): \Generator {
            while (!feof($source)) {
                $piece = fread($source, self::PIECE);
                if ($piece === false) {
                    throw new \RuntimeException('The file could not be read from MongoDB.');
                }
                if ($piece === '') {
                    continue;
                }
                hash_update($sha256, $piece);
                hash_update($md5, $piece);
                $length += strlen($piece);
                yield $piece;
            }
        })();
        $stream = ChunkStream::open($pieces);
        try {
            $this->files->storeAs($id, $stream, $file['metadata']);
        } catch (\Throwable $e) {
            try {
                $this->files->delete($id);
            } catch (\Throwable) {
            }

            throw new \RuntimeException(sprintf('The file %s could not be copied: %s', $id, $e->getMessage()), 0, $e);
        } finally {
            fclose($stream);
        }

        $stored = $this->files->find($id);
        $problem = match (true) {
            $length !== $file['length'] => sprintf('%d bytes were read from GridFS, which records %d', $length, $file['length']),
            $stored === null => 'it is not in the upload directory after it was written',
            $stored->size !== $file['length'] => sprintf('the upload directory holds %d bytes of its %d', $stored->size, $file['length']),
            $file['md5'] !== null && hash_final($md5) !== $file['md5'] => 'its bytes do not have the md5 GridFS recorded',
            $this->storedHash($id, 'sha256') !== hash_final($sha256) => 'the bytes in the upload directory are not the bytes read from GridFS',
            $stored->metadata !== $file['metadata'] => 'its metadata did not read back as it was written',
            default => null,
        };
        if ($problem !== null) {
            // Nothing of a file that did not copy correctly is left in the upload directory.
            $this->files->delete($id);

            throw new \RuntimeException(sprintf('The file %s did not copy correctly (%s): the import stopped. Nothing in MongoDB was changed.', $id, $problem));
        }

        return true;
    }

    /**
     * A stored file's metadata without the marks the reference pass adds: `attached_entity_id` and `attached_entity`, each unless the source's file names a post
     * itself (a non-empty string); an empty mark in the source reads as none.
     *
     * @param array<string, mixed> $stored The metadata the file store holds.
     * @param array<string, mixed> $source The metadata the source's file has.
     *
     * @return array<string, mixed> The stored metadata with the two marks set aside as the source has them.
     */
    private static function unmarked(array $stored, array $source): array
    {
        foreach (['attached_entity_id', 'attached_entity'] as $key) {
            $own = $source[$key] ?? null;
            if (is_string($own) && $own !== '') {
                // The source names a post itself: that is what it holds, and what the pass leaves
                continue;
            }
            // The source names none (no key, or an empty one, as the pass reads it): what the pass wrote is set aside
            if (array_key_exists($key, $source)) {
                $stored[$key] = $source[$key];
            } else {
                unset($stored[$key]);
            }
        }

        return $stored;
    }

    /**
     * Reads a source file's stream to its end and returns the SHA-256 hash of its bytes.
     *
     * @param resource $stream The open stream of the file's bytes.
     */
    private function sourceHash($stream): string
    {
        $context = hash_init('sha256');
        while (!feof($stream)) {
            $piece = fread($stream, self::PIECE);
            if ($piece === false) {
                throw new \RuntimeException('A file could not be read from MongoDB.');
            }
            hash_update($context, $piece);
        }

        return hash_final($context);
    }

    /** Returns the hash, by the given algorithm, of the bytes the file store holds for a file. */
    private function storedHash(string $id, string $algorithm): string
    {
        $stream = $this->files->readStream($id);
        try {
            $context = hash_init($algorithm);
            hash_update_stream($context, $stream);

            return hash_final($context);
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }
    }

    /**
     * The target's rows and rejects must be what this run imported and rejected.
     *
     * @param array<string, array{source: int, imported: int, rejected: int}> $collections What each collection's import reported, by collection name.
     * @param Dialect                                                         $dialect     The target's SQL dialect.
     */
    private function verifyCounts(array $collections, Dialect $dialect): void
    {
        foreach ($collections as $collection => $counts) {
            if ($counts['imported'] + $counts['rejected'] !== $counts['source']) {
                throw new \RuntimeException(sprintf('The %s counts do not add up: the import stopped.', $collection));
            }
            $table = $collection === self::CONFIG ? null : JsonRecordStore::tableName($collection);
            $rows = $table === null
                ? ((int) $this->target->fetchOne('select count(*) from ' . $dialect->quoteIdentifier(SettingsRecordStore::TABLE)) > 0 ? 1 : 0)
                : (int) $this->target->fetchOne('select count(*) from ' . $dialect->quoteIdentifier($table));
            $rejects = (int) $this->target->fetchOne(
                'select count(*) from ' . $dialect->quoteIdentifier(RowWriter::REJECTS) . ' where ' . $dialect->quoteIdentifier('collection') . ' = ?',
                [$collection],
            );
            if ($rows !== $counts['imported'] || $rejects !== $counts['rejected']) {
                throw new \RuntimeException(sprintf(
                    'The new database holds %d %s records and %d rejects where %d were imported and %d rejected: the import stopped.',
                    $rows,
                    $collection,
                    $rejects,
                    $counts['imported'],
                    $counts['rejected'],
                ));
            }
        }
    }

    /**
     * Writes a reject (inside the caller's transaction), logs it and reports it.
     *
     * @param string                                                             $collection The collection the document is in.
     * @param array{id: string, document: ?array, reason: ?string, json: string} $item       The rejected document as the source read it.
     * @param string                                                             $reason     Why it was rejected.
     * @param \Closure(string): void                                              $report     Receives one line at a time.
     */
    private function reject(string $collection, array $item, string $reason, \Closure $report): void
    {
        $uuid = is_array($item['document']) && is_string($item['document']['uuid'] ?? null) ? $item['document']['uuid'] : '';
        $reason = RowWriter::reason($reason);
        $dialect = $this->dialect ?? throw new \LogicException('The import has not started.');
        $this->target->executeStatement(
            'insert into ' . $dialect->quoteIdentifier(RowWriter::REJECTS)
            . ' (' . implode(', ', array_map($dialect->quoteIdentifier(...), ['collection', 'legacy_uuid', 'legacy_id', 'reason', 'contents'])) . ') values (?, ?, ?, ?, ?)',
            [$collection, mb_substr($uuid, 0, 255), mb_substr($item['id'], 0, 36), $reason, $item['json']],
        );
        $line = sprintf('Rejected the %s document %s: %s', $collection, self::text($item['id']), $reason);
        $this->logger->warning($line);
        $report($line);
    }

    /**
     * The dialect of the target, whose server must be one the schema supports.
     */
    private function targetDialect(): Dialect
    {
        $driver = $this->target->getParams()['driver'] ?? null;
        if ($driver === 'pdo_sqlite') {
            return new SqliteDialect();
        }
        if ($driver !== 'pdo_mysql') {
            throw new \LogicException('The import writes to MySQL, MariaDB or SQLite only.');
        }
        $refusal = ServerVersion::refusal($this->target->getServerVersion());
        if ($refusal !== null) {
            throw new \RuntimeException($refusal->text);
        }

        return new MySqlDialect();
    }

    /** Rolls back the target's open transaction, if there is one; a failure to do so is ignored. */
    private function rollBack(): void
    {
        try {
            if ($this->target->isTransactionActive()) {
                $this->target->rollBack();
            }
        } catch (\Throwable) {
        }
    }

    /**
     * A value from the source for a console line: control characters replaced, at most 200 bytes.
     */
    private static function text(mixed $value): string
    {
        $text = is_scalar($value) ? (string) $value : get_debug_type($value);

        return substr((string) preg_replace('/[\x00-\x1f\x7f]/', ' ', $text), 0, 200);
    }
}
