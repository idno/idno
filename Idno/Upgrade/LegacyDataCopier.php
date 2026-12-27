<?php

declare(strict_types=1);

namespace Idno\Upgrade;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Idno\Config\BootConfig;
use Idno\Storage\Files\FilesCheck;
use Idno\Storage\Platform\Dialect;
use Idno\Storage\SettingsRecordStore;
use Idno\Storage\TypeMap;
use Idno\Upgrade\References\AttachedFiles;
use Idno\Upgrade\References\ConversionTally;
use Idno\Upgrade\References\KnownAddresses;
use Idno\Upgrade\References\ReferenceConverter;
use Idno\Upgrade\References\UnresolvedReferences;
use Idno\Upgrade\References\UploadedFiles;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Copies a 1.x database (per collection the tables `<c>`, `<c>_metadata`, `<c>_search`, plus
 * `versions` and `session`) into the new schema, in bounded, resumable steps. MySQL and MariaDB
 * only (no 1.x site runs on SQLite). The new schema must exist (the schema migrations and the
 * declared field indexes); the copier creates no table. It never writes to a 1.x table: it reads
 * them (LegacySource), and its only change to them is ONE RENAME TABLE (and, on a server that
 * refuses foreign keys to a column that is not unique, the drop of those keys first).
 *
 * The phases, each resumable at any point:
 *
 *  1. Copy: per collection (`entities`, `reader`, `site`), a keyset pass by `uuid` over `<c>`, in
 *     batches of at most BATCH rows and about BATCH_BYTES bytes. Then `config` (ConfigCopier).
 *  2. Rename: when every keyset pass has reached its end, the progress rows are marked ready (the
 *     verify cursor set, in one transaction) and ONE RENAME TABLE moves every table of
 *     LEGACY_TABLES that exists to `legacy_<name>`; from then on no process of the old version can
 *     write the source. When a `legacy_<name>` exists already, nothing is renamed and the error
 *     names it.
 *  3. Verify: a second keyset pass by `uuid` over the now immutable `legacy_<c>`, VERIFY_BATCH
 *     uuids at a time, with its own cursor (`verify_cursor`): the uuids that are neither in
 *     `idno_<c>` nor among the collection's rejects, by EXACT bytes, are copied or rejected by the
 *     same machinery (RowWriter), at most BATCH of them per batch. Then the config is computed
 *     again from `legacy_config` when its rows are not the ones phase 1 used.
 *  4. Convert: every stored reference to another record, which a 1.x site holds as the record's public id (its `uuid`), is turned into
 *     the record's id (References\ReferenceConverter, DocumentReferences): the settings that name accounts first (so that a closed
 *     account's posts stay hidden when their owner changes), then a keyset pass by `uuid` over `idno_<c>` with its own cursor
 *     (`convert_cursor`), and, for each record of `entities`, the stored files it names are marked with its id. A reference that names
 *     no record is left as it was and listed (`idno_upgrade_unresolved`). A batch rewrites only the records that change, so a second
 *     run writes nothing. An upgrade that has completed is never converted: it did not start from a 1.x database.
 *  5. Complete: `completed_at` is written for every collection.
 *
 * Every batch is ONE transaction that locks the collection's `idno_upgrade_progress` row (reading
 * its cursor from the database), checks that this connection still holds the UpgradeLock, copies,
 * verifies, writes the rejects and moves the counts and the cursor. step() checks the deadline
 * only between batches and always finishes the batch it started; with a deadline already past it
 * does exactly one unit of work (a batch, the config, the rename or the completion). Every
 * statement on a 1.x table is bounded (see LegacySource), except one COUNT(*) per collection when
 * its progress row is made (`source_rows`, for display only).
 *
 * A database in an impossible state (some 1.x tables renamed and some not; renamed while the copy
 * was not finished) stops the upgrade with a stored error that says what was found; nothing else is
 * written. Failures are logged on the logger (the Monolog channel `upgrade`), stored as the error,
 * and thrown. UpgradeRunner calls it (the upgrade page's steps and `idno:upgrade`), after the schema
 * migrations and the declared field indexes, and SchemaState asks it whether a 1.x database is too
 * old (legacySchemaVersion()) or its upgrade complete (completion()).
 */
final class LegacyDataCopier
{
    public const COLLECTIONS = ['entities', 'reader', 'site', 'config'];

    public const BATCH = 500;

    /**
     * Uuids examined per verify batch: only uuids are read (at most 255 characters each, from the
     * primary key), and each is looked up once in the unique `uuid` index of `idno_<c>` and once in
     * the `(collection, legacy_uuid)` index of the rejects, so 2,000 cost a few hundred KB and a few
     * milliseconds; the rows that must be copied are still at most BATCH per batch.
     */
    public const VERIFY_BATCH = 2000;

    /** The tables of a 1.x database, renamed `legacy_<name>` in phase 2. */
    public const LEGACY_TABLES = [
        'entities', 'entities_metadata', 'entities_search',
        'reader', 'reader_metadata', 'reader_search',
        'site', 'site_metadata', 'site_search',
        'config', 'config_metadata', 'config_search',
        'versions', 'session',
    ];

    /** At most about this many bytes of contents and search text are read per batch (at least one row). */
    public const BATCH_BYTES = 8 * 1024 * 1024;

    /** A batch's bytes take up to this many times their size in memory (the row, the escaped statement, the driver's buffers). */
    private const MEMORY_FACTOR = 6;

    private const DOCUMENT_COLLECTIONS = ['entities', 'reader', 'site'];

    /** The upgrade's progress table (one row per collection), in the new schema. */
    public const PROGRESS_TABLE = 'idno_upgrade_progress';

    private const PROGRESS = self::PROGRESS_TABLE;

    /**
     * The tables that, all three present, show a 1.x Idno database: the one rule for "this database
     * holds a 1.x Idno" (isOneXDatabase()); renamed `legacy_<name>` (isRenamedOneXDatabase()) they
     * show one the upgrade has renamed. Other 1.x table names (`config`, `session`, `versions`,
     * `site`, ...) are common words another application may use: alone they show nothing.
     */
    public const EVIDENCE_TABLES = ['entities', 'entities_metadata', 'entities_search'];

    /** The tables the new schema must have before anything is copied. */
    private const REQUIRED_TABLES = ['idno_entities', 'idno_reader', 'idno_site', SettingsRecordStore::TABLE, self::PROGRESS, RowWriter::REJECTS, UnresolvedReferences::TABLE];

    /**
     * The tables of the new schema that must hold no rows when a copy starts (a 1.x database and no
     * upgrade on record): rows there are an earlier copy or a site in use, and copying beside them
     * would reject every 1.x row they share an `_id` or uuid with, and keep theirs.
     */
    public const MUST_BE_EMPTY = ['idno_entities', 'idno_reader', 'idno_site', SettingsRecordStore::TABLE, RowWriter::REJECTS, UnresolvedReferences::TABLE];

    /**
     * How long the rename waits for the 1.x tables (MySQL's and MariaDB's `lock_wait_timeout`, in
     * seconds, for that one statement): well inside a step's budget. Something holding them (a
     * backup's open transaction, an old process's query) makes it give up, and the next step tries
     * again.
     */
    public const RENAME_WAIT_SECONDS = 2;

    /** The longest text kept in the error column and written to the log, in bytes. */
    private const MAX_MESSAGE_BYTES = 1000;

    /** The verify cursor of a collection whose verify pass starts at its first row. */
    private const VERIFY_FROM_START = '';

    /** The verify cursor of a config that has been verified. */
    private const CONFIG_VERIFIED = '>';

    /** The convert cursor of a collection whose conversion starts at its first row. */
    private const CONVERT_FROM_START = '';

    /** The convert cursor of a collection that has been converted. */
    private const CONVERT_DONE = '=';

    /** The order the collections are converted in: the settings first (the closed accounts), the one with files last. */
    /** The posts that attach files the wrong-folder check looks at before anything is converted. */
    private const SAMPLE = 50;

    private const CONVERT_ORDER = ['config', 'reader', 'site', 'entities'];

    private readonly RowWriter $writer;

    private readonly ConfigCopier $config;

    private readonly ReferenceConverter $converter;

    /** The step found that the uploads folder holds none of the files the posts attach (see convertBatch()). */
    private bool $folderRefused = false;

    /** The administrator chose to go on without the files (withoutFiles()). */
    private bool $withoutFiles = false;

    /**
     * Takes the database connection and its SQL dialect, the column type map and the upgrade lock, and builds the row writer, the settings copier and the
     * reference converter. `$packetLimit` caps the size of one statement, `$uploadedFiles` and `$knownAddresses` are what the converter checks references
     * against, and `$bootConfig` supplies the settings the copy of the configuration keeps from the boot configuration.
     */
    public function __construct(
        private readonly Connection $connection,
        private readonly Dialect $dialect,
        TypeMap $types,
        private readonly UpgradeLock $lock,
        private readonly LoggerInterface $logger = new NullLogger(),
        ?int $packetLimit = null,
        ?UploadedFiles $uploadedFiles = null,
        ?KnownAddresses $knownAddresses = null,
        ?BootConfig $bootConfig = null,
    )
    {
        $this->writer = new RowWriter($connection, $dialect, $types, $packetLimit);
        $this->config = new ConfigCopier($connection, $dialect, $this->writer, $bootConfig?->all() ?? []);
        $this->converter = new ReferenceConverter($connection, new UnresolvedReferences($connection), $uploadedFiles, $knownAddresses);
    }

    /**
     * What the conversion of references has written since this object was made (zero for each count when a run changed nothing).
     */
    public function conversionTally(): ConversionTally
    {
        return $this->converter->tally;
    }

    /**
     * Goes on whatever is found of the files the posts attach, on purpose (the administrator chose it: the site has no local files, or they are kept
     * elsewhere): the upload folder is not required to hold them (no stop for a folder that holds none), the ones that ARE in the folder are marked as ever, and
     * how many are not is recorded (ReferenceConverter::UNCONVERTED). convertFiles() marks the others once they are there.
     */
    public function withoutFiles(bool $without = true): void
    {
        $this->converter->withoutFiles($without);
        $this->withoutFiles = $without;
    }

    /**
     * How many files the posts attach are recorded as not converted.
     */
    public function unconvertedFiles(): int
    {
        return $this->converter->unconvertedFiles();
    }

    /**
     * Converts the files again, once the upgrade is complete: every file a post attaches is marked with the id of the post, as the conversion does, and
     * nothing else is written but what a repeated conversion would (a record already converted is left as it is). It can be repeated, and stops where it
     * is stopped. The count of files not converted is brought up to date.
     *
     * @return array{marked: int, missing: int, claimed: int, folder: ?string, found: bool, unreachable: ?string}|null null when the lock is held by another process
     *                       ($found is false when posts attach files and none is in the folder: nothing was marked; `unreachable` says why when the files are in
     *                       object storage that cannot be used: nothing was read or marked then)
     */
    public function convertFiles(): ?array
    {
        $heldBefore = $this->lock->holds();
        if (!$heldBefore && !$this->lock->acquire()) {
            return null;
        }
        try {
            $problem = $this->converter->storeProblem();
            if ($problem !== null) {
                return ['marked' => 0, 'missing' => 0, 'claimed' => 0, 'folder' => null, 'found' => false, 'unreachable' => self::storeDetail($problem)];
            }
            $this->converter->writeRecords(false);
            $tally = $this->converter->tally;
            $before = [$tally->filesMarked, $tally->filesMissing, $tally->filesClaimed];
            $state = ReferenceConverter::NONE_SEEN;
            $after = null;
            while (true) {
                $handled = $this->transaction('entities', function () use (&$state, &$after): int {
                    $candidates = $this->connection->fetchAllNumeric(
                        'select ' . $this->columns(['uuid']) . ', length(' . $this->q('data') . ') from ' . $this->q('idno_entities')
                        . ($after === null ? '' : ' where ' . $this->q('uuid') . ' > convert(? using utf8mb4) collate utf8mb4_unicode_520_ci') . ' order by ' . $this->q('uuid') . ' limit ' . self::BATCH,
                        $after === null ? [] : [$after],
                    );
                    if ($candidates === []) {
                        return 0;
                    }
                    $result = $this->converter->documents('entities', $this->pickConvertible('entities', $candidates), $state);
                    $state = $result['state'];
                    $after = $result['last'];

                    return max(1, $result['examined']);
                });
                if ($handled === null || $handled === 0) {
                    break;
                }
            }
            if ($handled === null) {
                return null;
            }
            $missing = $tally->filesMissing - $before[1];
            $found = $state !== ReferenceConverter::NONE_FOUND;
            $this->converter->recordUnconvertedFiles($missing);

            return ['marked' => $tally->filesMarked - $before[0], 'missing' => $missing, 'claimed' => $tally->filesClaimed - $before[2], 'folder' => $this->converter->directory(), 'found' => $found, 'unreachable' => null];
        } catch (\Throwable $e) {
            $this->logger->error('Converting the files failed: ' . self::clean($e::class . ': ' . $e->getMessage()));

            throw $e;
        } finally {
            $this->converter->writeRecords(true);
            if (!$heldBefore) {
                try {
                    $this->lock->release();
                } catch (\Throwable) {
                    // The failure that ended the run is what matters (a lost connection releases the lock).
                }
            }
        }
    }

    /**
     * Whether these tables (lower case) show a 1.x Idno database: EVIDENCE_TABLES all present.
     *
     * @param list<string> $tables The names of the tables in the database, in lower case
     */
    public static function isOneXDatabase(array $tables): bool
    {
        return array_diff(self::EVIDENCE_TABLES, $tables) === [];
    }

    /**
     * Whether a 1.x Idno database (isOneXDatabase(): all three `entities` tables) is present again
     * beside a COMPLETE upgrade, which means an undo or a restored backup: the copy may be older than
     * the 1.x site. The one rule, used by the schema gate (SchemaStatus::OneXBesideCompletedUpgrade)
     * and by LegacyTables (no legacy_ table is dropped then). Other 1.x names recreated after
     * completion stay ignored (reappearedTables()).
     *
     * Why all three. A process of the old version that boots after the rename finds no `versions`
     * table and runs every dated 1.x upgrade file; each stops at its first failing statement, but the
     * DDL before it stays. That creates `reader` (2014100801), `versions` (2016110301),
     * `entities_search` (2019121401, before the INSERT that fails), `entities_metadata` (2020042101,
     * after `SET FOREIGN_KEY_CHECKS = 0`, so its foreign key to the missing `entities` is accepted),
     * `site`, `site_metadata` and `site_search` (2020111301). It never creates `entities` itself
     * (only the 1.x installer's base schema does). So `entities_metadata` + `entities_search` without
     * `entities` is the ordinary stray state, and it must keep the site open. NEVER loosen this rule to
     * fewer than all three tables: with two, a stray old worker would close every upgraded site.
     *
     * $complete: the gate passes the probe's reading (every progress row has `completed_at`; it has
     * already returned Legacy for any incomplete row), LegacyTables passes completion() === true
     * (every one of COLLECTIONS has a completed row). The two differ only for hand-edited progress
     * rows (a collection's row deleted); drop() refuses in either case (it also requires
     * completion() === true).
     *
     * @param list<string> $tables   The names of the tables in the database, in lower case
     * @param bool         $complete Whether the upgrade is complete, as the caller reads it (see above)
     */
    public static function isOneXBesideCompletedUpgrade(array $tables, bool $complete): bool
    {
        return $complete && self::isOneXDatabase($tables);
    }

    /**
     * Whether these tables show a 1.x Idno database the upgrade renamed: `legacy_` + each of
     * EVIDENCE_TABLES present.
     *
     * @param list<string> $tables The names of the tables in the database, in lower case
     */
    public static function isRenamedOneXDatabase(array $tables): bool
    {
        return array_diff(array_map(static fn (string $table): string => 'legacy_' . $table, self::EVIDENCE_TABLES), $tables) === [];
    }

    /**
     * The 1.x schema version (`versions`, or `legacy_versions` once renamed; label `schema`), or null
     * when there is no such table or row, or when the table is not a 1.x `versions` table (another
     * shape: the query fails, which is no version, never an exception).
     */
    public function legacySchemaVersion(): ?int
    {
        $tables = $this->tables();
        $table = in_array('versions', $tables, true) ? 'versions' : (in_array('legacy_versions', $tables, true) ? 'legacy_versions' : null);
        if ($table === null) {
            return null;
        }
        try {
            $value = $this->connection->fetchOne('select ' . $this->q('value') . ' from ' . $this->q($table) . ' where ' . $this->q('label') . ' = ?', ['schema']);
        } catch (\Doctrine\DBAL\Exception) {
            return null;
        }

        return is_scalar($value) && ctype_digit((string) $value) ? (int) $value : null;
    }

    /**
     * The tables of LEGACY_TABLES that exist under their 1.x names after the upgrade completed (an
     * old process recreated them; nothing reads them): [] before completion. Read-only, for the
     * admin.
     *
     * @return list<string> The names of those tables that exist; empty before completion
     */
    public function reappearedTables(): array
    {
        if (!in_array(self::PROGRESS, $this->tables(), true) || $this->completion() !== true) {
            return [];
        }

        return array_values(array_intersect(self::LEGACY_TABLES, $this->tables()));
    }

    /**
     * Works until the deadline (microtime(true)) or completion; see the class comment.
     *
     * @throws \Throwable when the database fails, a copy does not match its source, or a row is too
     *                    large for max_allowed_packet or memory_limit; the error is stored and logged first
     */
    public function step(float $deadline): UpgradeProgress
    {
        if (!$this->connection->getDatabasePlatform() instanceof AbstractMySQLPlatform) {
            throw new \LogicException('A 1.x database is on MySQL or MariaDB: the copier supports nothing else.');
        }
        // A caller that holds the lock already keeps it: the step releases only what it took.
        $heldBefore = $this->lock->holds();
        if (!$heldBefore && !$this->lock->acquire()) {
            return $this->progress();
        }
        try {
            $this->converter->reports = [];
            $before = [$this->converter->tally->rows, $this->converter->tally->settings, $this->converter->tally->filesMarked, $this->converter->tally->filesMissing];
            $progress = $this->work($deadline);

            return $progress->withReports([...$this->converter->reports, ...$this->conversionLines($before, $progress)]);
        } catch (\Throwable $e) {
            $this->fail($e);

            throw $e;
        } finally {
            if (!$heldBefore) {
                try {
                    $this->lock->release();
                } catch (\Throwable) {
                    // The failure that ended the step is what matters (a lost connection releases the lock).
                }
            }
        }
    }

    /**
     * Where the upgrade stands, read from the database. It writes nothing and reads no 1.x table.
     */
    public function progress(): UpgradeProgress
    {
        $tables = $this->tables();
        $rows = in_array(self::PROGRESS, $tables, true) ? $this->progressRows() : [];
        $collections = [];
        $cursors = [];
        $error = null;
        $detail = null;
        foreach (self::COLLECTIONS as $collection) {
            $row = $rows[$collection] ?? null;
            if ($row === null) {
                $collections[$collection] = ['source' => 0, 'copied' => 0, 'rejected' => 0, 'done' => false];
                continue;
            }
            $cursors[$collection] = [
                'position' => $row['position'] === null ? null : (string) $row['position'],
                'verify_cursor' => $row['verify_cursor'] === null ? null : (string) $row['verify_cursor'],
                'convert_cursor' => ($row['convert_cursor'] ?? null) === null ? null : (string) $row['convert_cursor'],
            ];
            $source = (int) $row['source_rows'];
            $copied = (int) $row['copied'];
            $rejected = (int) $row['rejected'];
            $collections[$collection] = [
                'source' => $source,
                'copied' => $copied,
                'rejected' => $rejected,
                'done' => $row['completed_at'] !== null || ($copied + $rejected >= $source && ($collection !== 'config' || $row['position'] !== null)),
            ];
            if (!array_key_exists('error_detail', $row)) {
                throw new \LogicException('The table ' . self::PROGRESS . ' has no error_detail column: it was made by an earlier development version of the baseline migration. Recreate the database (or add the column: error_detail TEXT NULL).');
            }
            if (!array_key_exists('convert_cursor', $row)) {
                throw new \LogicException('The table ' . self::PROGRESS . ' has no convert_cursor column: it was made by an earlier development version of the baseline migration. Recreate the database (or add the column: convert_cursor VARCHAR(258) NULL).');
            }
            if ($error === null && $row['error'] !== null) {
                $error = (string) $row['error'];
                $detail = $row['error_detail'] === null ? null : (string) $row['error_detail'];
            }
        }
        $complete = self::completed($rows);
        $noLegacyDatabase = $rows === [] && !self::hasLegacyTables($tables);
        if ($error === null && !$complete && !$noLegacyDatabase) {
            // An impossible state the tables alone show is reported even when no step could store it
            // (no progress row yet).
            $state = $this->phase($tables, $rows);
            if ($state instanceof PublicMessage) {
                $error = $state->text;
            } elseif ($state === 'copy' && $rows === []) {
                $error = $this->refusalToStart($tables)?->text;
            }
        }
        $phase = match (true) {
            $complete => UpgradeProgress::COMPLETE,
            $rows === [] => UpgradeProgress::NOT_STARTED,
            self::ready($rows) && array_intersect(self::LEGACY_TABLES, $tables) === [] => self::converting($rows) ? UpgradeProgress::CONVERTING : UpgradeProgress::VERIFYING,
            default => UpgradeProgress::COPYING,
        };

        return new UpgradeProgress($collections, $complete, $error, $phase, $noLegacyDatabase, $detail, $cursors);
    }

    /**
     * Whether the upgrade is complete: null when none has begun (no progress row), false while it
     * runs, true once `completed_at` is set for every collection. ONE statement, on
     * `idno_upgrade_progress`, which must exist (the schema gate asks only when the catalog lists
     * it); it reads no 1.x table.
     */
    public function completion(): ?bool
    {
        $done = $this->connection->fetchAllKeyValue('select ' . $this->q('collection') . ', ' . $this->q('completed_at') . ' from ' . $this->q(self::PROGRESS));
        if ($done === []) {
            return null;
        }
        foreach (self::COLLECTIONS as $collection) {
            if (($done[$collection] ?? null) === null) {
                return false;
            }
        }

        return true;
    }

    /**
     * Text for the log and the error column: control characters replaced, valid UTF-8, bounded.
     */
    public static function clean(string $message): string
    {
        $message = (string) preg_replace('/[\x00-\x1f\x7f]/', ' ', $message);
        if (!mb_check_encoding($message, 'UTF-8')) {
            $message = mb_convert_encoding($message, 'UTF-8', 'UTF-8');
        }

        return mb_strcut($message, 0, self::MAX_MESSAGE_BYTES, 'UTF-8');
    }

    // ------------------------------------------------------------------ the step

    private function work(float $deadline): UpgradeProgress
    {
        $source = LegacySource::read($this->connection, $this->dialect);
        $missing = array_diff(self::REQUIRED_TABLES, $source->tables());
        if ($missing !== []) {
            throw new \LogicException(sprintf('The new schema is not there (%s missing): run the schema migrations before copying the 1.x tables.', implode(', ', $missing)));
        }
        $rows = $this->progressRows();
        if (self::completed($rows)) {
            return $this->progress();
        }
        if ($rows === [] && !self::hasLegacyTables($source->tables())) {
            // No 1.x database here and no upgrade begun: nothing is written at all.
            return $this->progress();
        }
        $phase = $this->phase($source->tables(), $rows);
        if ($phase instanceof PublicMessage) {
            // An impossible state: say what was found, touch nothing else.
            return $this->stopped($phase);
        }
        if ($phase === 'copy' && $rows === []) {
            // A copy is about to start: never beside rows it would merge with, nor when the rename
            // could never be made. Nothing is written (no progress row), so every step says it again.
            $refusal = $this->refusalToStart($source->tables());
            if ($refusal !== null) {
                return $this->stopped($refusal);
            }
        }
        if ($phase === 'copy') {
            $this->initialise($source, $rows);
        }
        $this->connection->executeStatement('update ' . $this->q(self::PROGRESS) . ' set ' . $this->q('error') . ' = null, ' . $this->q('error_detail') . ' = null where ' . $this->q('error') . ' is not null or ' . $this->q('error_detail') . ' is not null');
        $this->writer->startStep();

        $worked = false;
        $more = static function () use (&$worked, $deadline): bool {
            return !$worked || microtime(true) < $deadline;
        };

        if ($phase === 'copy') {
            foreach (self::DOCUMENT_COLLECTIONS as $collection) {
                while (true) {
                    if (!$more()) {
                        return $this->progress();
                    }
                    $handled = $this->copyBatch($collection, $source);
                    if ($handled === null) {
                        return $this->progress();
                    }
                    if ($handled === 0) {
                        break;
                    }
                    $worked = true;
                }
            }
            if ($this->progressRows()['config']['position'] === null) {
                if (!$more()) {
                    return $this->progress();
                }
                if (!$this->copyConfig($source)) {
                    return $this->progress();
                }
                $worked = true;
            }
            if (!$more()) {
                return $this->progress();
            }
            if (!$this->renameIsPossible($source) || !$this->markReady()) {
                return $this->progress();
            }
            $phase = 'rename';
        }

        if ($phase === 'rename') {
            if (!$this->renameIsPossible($source) || !$this->lock->holds()) {
                return $this->progress();
            }
            $names = [];
            foreach (self::LEGACY_TABLES as $table) {
                if ($source->has($table)) {
                    $names[$table] = 'legacy_' . $table;
                }
            }
            if (!$source->rename($names, self::RENAME_WAIT_SECONDS, function (array $keys): void {
                $this->logger->info('This server refuses foreign keys to a column that is not unique, so the 1.x tables lost these internal foreign keys (no row was changed): ' . implode(', ', $keys) . '.');
            })) {
                // Something holds the 1.x tables (a backup's transaction, an old process's query):
                // not an error, nothing was renamed, and the next step tries again.
                $this->logger->info('The rename of the 1.x tables waited ' . self::RENAME_WAIT_SECONDS . ' seconds for them and gave up: something else is using them. The next step tries again.');
                $progress = $this->progress();

                return new UpgradeProgress($progress->collections, $progress->complete, $progress->error, $progress->phase, $progress->noLegacyDatabase, $progress->errorDetail, $progress->cursors, PublicMessage::tablesInUse()->text);
            }
            $worked = true;
            $source = LegacySource::read($this->connection, $this->dialect);
            $appeared = $this->appeared($source->tables(), $this->progressRows());
            if ($appeared !== null) {
                return $this->stopped($appeared);
            }
        }

        foreach (self::DOCUMENT_COLLECTIONS as $collection) {
            while (true) {
                if (!$more()) {
                    return $this->progress();
                }
                $handled = $this->verifyBatch($collection, $source);
                if ($handled === null) {
                    return $this->progress();
                }
                if ($handled === 0) {
                    break;
                }
                $worked = true;
            }
        }
        if ($this->progressRows()['config']['verify_cursor'] !== self::CONFIG_VERIFIED) {
            if (!$more()) {
                return $this->progress();
            }
            if (!$this->verifyConfig($source)) {
                return $this->progress();
            }
            $worked = true;
        }
        $stop = $this->convert($more, $worked);
        if ($stop !== null) {
            return $stop;
        }
        if (!$more()) {
            return $this->progress();
        }
        $this->finish();

        return $this->progress();
    }

    /**
     * An impossible state: says what was found (logged, stored as the error), touches nothing else.
     */
    private function stopped(PublicMessage $error): UpgradeProgress
    {
        $this->logger->error('The upgrade of the 1.x database stopped: ' . $error->text);
        $this->storeError($error);
        $progress = $this->progress();

        return new UpgradeProgress($progress->collections, $progress->complete, $progress->error ?? $error->text, $progress->phase, $progress->noLegacyDatabase, $progress->errorDetail, $progress->cursors);
    }

    /**
     * Like stopped(), with the private detail stored beside the message (for the log and idno:upgrade).
     */
    private function stoppedWithDetail(PublicMessage $error, string $detail): UpgradeProgress
    {
        $detail = self::clean($detail);
        $this->logger->error('The upgrade of the 1.x database stopped: ' . $error->text . ' ' . $detail);
        $this->storeError($error, $detail);
        $progress = $this->progress();

        return new UpgradeProgress($progress->collections, $progress->complete, $progress->error ?? $error->text, $progress->phase, $progress->noLegacyDatabase, $progress->errorDetail ?? $detail, $progress->cursors);
    }

    /**
     * What the tables (lower case) and progress rows say: 'copy' (phase 1), 'rename' (ready, the 1.x
     * tables still under their names), 'verify' (renamed, or no 1.x table at all), or, for an
     * impossible state, the PublicMessage that describes it (its parameters are table names of
     * LEGACY_TABLES only).
     *
     * @param list<string>                        $tables The names of the tables in the database, in lower case
     * @param array<string, array<string, mixed>> $rows   The progress rows as stored, by collection
     */
    private function phase(array $tables, array $rows): string|PublicMessage
    {
        $has = static fn (string $table): bool => in_array($table, $tables, true);
        $old = array_values(array_filter(self::LEGACY_TABLES, $has));
        $renamed = array_values(array_filter(self::LEGACY_TABLES, static fn (string $table): bool => $has('legacy_' . $table)));
        $marked = count(array_filter($rows, static fn (array $row): bool => $row['verify_cursor'] !== null));
        if ($marked > 0 && !self::ready($rows)) {
            return PublicMessage::inconsistentProgress();
        }
        if ($old !== [] && self::ready($rows) && self::isRenamedOneXDatabase($tables)) {
            // The rename has happened (marked ready, and the renamed `entities` tables exist: a
            // legacy_ table beside its 1.x one blocks marking ready, so only the rename makes them):
            // the legacy_ tables are the site's original data, and the 1.x-named tables were created
            // after it by an old process. Before, this read as a rename still to do (all of them
            // back) or a database renamed by halves (some).
            return PublicMessage::recreatedAfterRename($old);
        }
        $partly = array_values(array_diff($renamed, $old));
        if ($old !== [] && $partly !== []) {
            return PublicMessage::partlyRenamed(array_map(static fn (string $table): string => 'legacy_' . $table, $partly), $old);
        }
        if ($old === [] && $renamed !== [] && !self::ready($rows)) {
            return PublicMessage::renamedBeforeTheCopy(array_map(static fn (string $table): string => 'legacy_' . $table, $renamed));
        }
        $phase = !self::ready($rows) ? 'copy' : ($old === [] ? 'verify' : 'rename');
        // A collection whose table existed when its progress row was made (`source_existed`) must
        // still have it, under the name this phase reads, and for a document collection its
        // `_metadata` and `_search` tables too (the rename moves the three together, the copy reads
        // two of them); one that never existed is no source.
        $missing = [];
        foreach ($rows as $collection => $row) {
            if ((int) $row['source_existed'] === 1) {
                $table = $phase === 'verify' ? 'legacy_' . $collection : (string) $collection;
                $needed = in_array($collection, self::DOCUMENT_COLLECTIONS, true) ? [$table, $table . '_metadata', $table . '_search'] : [$table];
                foreach ($needed as $name) {
                    if (!$has($name)) {
                        $missing[] = $name;
                    }
                }
            }
        }
        if ($missing !== []) {
            return PublicMessage::vanished($missing);
        }
        if ($phase === 'verify') {
            return $this->appeared($tables, $rows) ?? $phase;
        }

        return $phase;
    }

    /**
     * In the verify pass: the error for a collection whose 1.x table did not exist when the upgrade
     * began (`source_existed` 0) and whose `legacy_<c>` exists now. It appeared during the upgrade (a
     * process of the old version recreated it) and was renamed with the others, but the verify pass
     * never reads it, so its rows would be neither copied nor rejected. Null when there is none.
     *
     * @param list<string>                        $tables The names of the tables in the database, in lower case
     * @param array<string, array<string, mixed>> $rows   The progress rows as stored, by collection
     */
    private function appeared(array $tables, array $rows): ?PublicMessage
    {
        $appeared = [];
        foreach ($rows as $collection => $row) {
            if ((int) $row['source_existed'] !== 1 && in_array('legacy_' . $collection, $tables, true)) {
                $appeared[] = 'legacy_' . $collection;
            }
        }

        return $appeared === [] ? null : PublicMessage::appeared($appeared);
    }

    /**
     * Makes the progress row of each collection that has none (`source_rows` counted now: the one
     * full count of a 1.x table; `source_existed` records whether the collection's 1.x table exists,
     * which tells a collection this site never had from one whose table vanished later).
     *
     * @param array<string, array<string, mixed>> $rows The progress rows that exist, by collection; a collection in it is left alone
     */
    private function initialise(LegacySource $source, array $rows): void
    {
        foreach (self::COLLECTIONS as $collection) {
            if (isset($rows[$collection])) {
                continue;
            }
            $this->connection->executeStatement(
                'insert into ' . $this->q(self::PROGRESS) . ' (' . $this->columns(['collection', 'source_rows', 'source_existed', 'copied', 'rejected']) . ') values (?, ?, ?, ?, ?)',
                [$collection, (string) $source->count($collection), $source->has($collection) ? '1' : '0', '0', '0'],
            );
        }
    }

    // ------------------------------------------------------------------ phase 1

    /**
     * One batch of the keyset pass over `<c>`: the number of rows it handled (0: the pass reached
     * the end), or null when this connection no longer holds the lock (nothing written).
     */
    private function copyBatch(string $collection, LegacySource $source): ?int
    {
        return $this->transaction($collection, function (array $progress) use ($collection, $source): int {
            if (!$progress['source_existed']) {
                return 0;
            }
            $next = $source->nextRows($collection, $progress['position'], self::BATCH);
            if ($next === []) {
                return 0;
            }
            $picked = $this->pick($collection, $source, $collection, $next);
            [$copied, $rejected] = $this->copyRows($collection, $source, $collection, $picked);
            $this->update($collection, [
                'copied = copied + ?' => (string) $copied,
                'rejected = rejected + ?' => (string) $rejected,
                'position = ?' => end($picked)[0],
            ]);

            return count($picked);
        });
    }

    /**
     * Copies the 1.x settings in one transaction and records the outcome in the progress row of `config`. False when the upgrade lock is no longer held.
     */
    private function copyConfig(LegacySource $source): bool
    {
        return $this->transaction('config', function (array $progress) use ($source): int {
            if (!$progress['source_existed']) {
                // This site has no config table: the settings are left as they are.
                $this->update('config', ['position = ?' => '']);

                return 1;
            }
            $result = $this->config->copy($source, 'config');
            $this->update('config', [
                'copied = ?' => $result['chosen'] === null ? '0' : '1',
                'rejected = ?' => (string) $result['rejected'],
                'position = ?' => $result['chosen'] ?? '',
            ]);

            return 1;
        }) !== null;
    }

    // ------------------------------------------------------------------ phase 2

    /**
     * Whether the rename can be made: no `legacy_<name>` exists for a table still under its 1.x
     * name. When one does, the error names it.
     */
    private function renameIsPossible(LegacySource $source): bool
    {
        $blocking = self::blockingRename($source->tables());
        if ($blocking === []) {
            return true;
        }
        $this->storeError(PublicMessage::renameBlocked($blocking));

        return false;
    }

    /**
     * The 1.x tables (lower case names) whose `legacy_<name>` exists beside them: they block the
     * rename.
     *
     * @param list<string> $tables The names of the tables in the database, in lower case
     *
     * @return list<string> The names of the 1.x tables that have a `legacy_` twin, in the order of LEGACY_TABLES; empty when none does
     */
    private static function blockingRename(array $tables): array
    {
        return array_values(array_filter(self::LEGACY_TABLES, static fn (string $table): bool => in_array($table, $tables, true) && in_array('legacy_' . $table, $tables, true)));
    }

    /**
     * Why a copy that is about to start (a 1.x database, no progress row) must not: a `legacy_<name>`
     * beside its 1.x table (the rename could never be made; checked again at the rename), or a table
     * of MUST_BE_EMPTY that holds rows (an earlier copy, or a site in use: copying would reject every
     * 1.x row sharing an `_id` or uuid with one of them and keep the older one). Null when it may
     * start. At most one `select 1 ... limit 1` per table of MUST_BE_EMPTY; it writes nothing.
     *
     * @param list<string> $tables The names of the tables in the database, in lower case
     *
     * @return PublicMessage|null The reason the copy must not start; null when it may
     */
    private function refusalToStart(array $tables): ?PublicMessage
    {
        $blocking = self::blockingRename($tables);
        if ($blocking !== []) {
            return PublicMessage::renameBlocked($blocking);
        }
        $holding = [];
        foreach (self::MUST_BE_EMPTY as $table) {
            if (in_array($table, $tables, true) && $this->connection->fetchOne('select 1 from ' . $this->q($table) . ' limit 1') !== false) {
                $holding[] = $table;
            }
        }

        return $holding === [] ? null : PublicMessage::newTablesNotEmpty($holding);
    }

    /**
     * Marks every collection ready for the rename (its verify cursor at the start), in one
     * transaction: false when this connection no longer holds the lock.
     */
    private function markReady(): bool
    {
        $this->connection->beginTransaction();
        try {
            foreach (self::COLLECTIONS as $collection) {
                if ($this->lockProgressRow($collection) === null) {
                    $this->connection->rollBack();

                    return false;
                }
                $this->update($collection, ['verify_cursor = ?' => self::VERIFY_FROM_START]);
            }
            $this->connection->commit();
        } catch (\Throwable $e) {
            $this->rollBack();

            throw $e;
        }

        return true;
    }

    // ------------------------------------------------------------------ phase 3

    /**
     * One batch of the verify pass over `legacy_<c>`: the number of uuids it examined (0: the pass
     * reached the end), or null when this connection no longer holds the lock.
     */
    private function verifyBatch(string $collection, LegacySource $source): ?int
    {
        $table = 'legacy_' . $collection;

        return $this->transaction($collection, function (array $progress) use ($collection, $source, $table): int {
            if (!$progress['source_existed']) {
                return 0;
            }
            $cursor = $progress['verify_cursor'] ?? throw new \LogicException('The ' . $collection . ' collection has no verify cursor.');
            $uuids = $source->uuidsAfter($table, $cursor === self::VERIFY_FROM_START ? null : substr($cursor, 1), self::VERIFY_BATCH);
            if ($uuids === []) {
                return 0;
            }
            $accounted = $this->writer->copiedUuids($collection, $uuids) + $this->writer->rejectedUuids($collection, $uuids);
            $missing = [];
            $last = null;
            foreach ($uuids as $uuid) {
                if (!isset($accounted[$uuid])) {
                    if (count($missing) === self::BATCH) {
                        break;
                    }
                    $missing[] = $uuid;
                }
                $last = $uuid;
            }
            $copied = 0;
            $rejected = 0;
            if ($missing !== []) {
                $picked = $this->pick($collection, $source, $table, $source->sizes($table, $missing));
                if ($picked !== [] && count($picked) < count($missing)) {
                    // Not past a row that is not copied yet.
                    $last = end($picked)[0];
                }
                [$copied, $rejected] = $this->copyRows($collection, $source, $table, $picked);
            }
            $this->update($collection, [
                'copied = copied + ?' => (string) $copied,
                'rejected = rejected + ?' => (string) $rejected,
                'verify_cursor = ?' => '>' . $last,
            ]);

            return count($uuids);
        });
    }

    /**
     * Computes the config again from `legacy_config` when its rows are not the ones phase 1 used,
     * and marks it verified, in one transaction: false when the lock is no longer held.
     */
    private function verifyConfig(LegacySource $source): bool
    {
        return $this->transaction('config', function (array $progress) use ($source): int {
            $updates = ['verify_cursor = ?' => self::CONFIG_VERIFIED];
            $chosen = $progress['copied'] === 1 ? $progress['position'] : null;
            if ($progress['source_existed'] && !$this->config->matches($source, 'legacy_config', $chosen, $progress['copied'] + $progress['rejected'])) {
                $result = $this->config->copy($source, 'legacy_config');
                $updates += [
                    'copied = ?' => $result['chosen'] === null ? '0' : '1',
                    'rejected = ?' => (string) $result['rejected'],
                    'position = ?' => $result['chosen'] ?? '',
                ];
            }
            $this->update('config', $updates);

            return 1;
        }) !== null;
    }

    // ------------------------------------------------------------------ convert

    /**
     * The Convert phase: null when every collection is converted (the upgrade goes on to complete), else the progress to return now (the
     * deadline passed, the lock is lost, or the uploads folder was refused).
     */
    private function convert(\Closure $more, bool &$worked): ?UpgradeProgress
    {
        $rows = $this->progressRows();
        if (!self::converting($rows)) {
            if (!$more()) {
                return $this->progress();
            }
            $refused = $this->withoutFiles ? null : $this->filesRefused();
            if ($refused !== null) {
                return $refused;
            }
            if (!$this->markConvertReady()) {
                return $this->progress();
            }
            $worked = true;
        }
        foreach (self::CONVERT_ORDER as $collection) {
            while (true) {
                if (!$more()) {
                    return $this->progress();
                }
                $handled = $this->convertBatch($collection);
                if ($handled === null) {
                    return $this->progress();
                }
                if ($this->folderRefused) {
                    $this->folderRefused = false;

                    return $this->stoppedWithDetail(PublicMessage::uploadsNotFound(), 'The upload folder read was ' . ($this->converter->directory() ?? 'none (no folder could be named)') . '.');
                }
                if ($handled === 0) {
                    break;
                }
                $worked = true;
            }
        }

        return null;
    }

    /**
     * Before anything is converted: whether the folder the files are read from holds any of the files the posts attach (a sample of them). The progress to
     * return when it holds none (the stop is the wrong folder, found before a record is written), else null. Posts that attach nothing never stop it.
     */
    private function filesRefused(): ?UpgradeProgress
    {
        if (!in_array('idno_entities', $this->tables(), true)) {
            return null;
        }
        $ids = [];
        // From both ends of the keyset (the records have no order that means anything, but a site's oldest files may be the ones that were pruned)
        foreach (['asc', 'desc'] as $order) {
            foreach ($this->connection->fetchFirstColumn('select ' . $this->q('data') . ' from ' . $this->q('idno_entities') . ' where ' . $this->q('data') . ' like ? order by ' . $this->q('uuid') . ' ' . $order . ' limit ' . intdiv(self::SAMPLE, 2), ['%"attachments"%']) as $json) {
                $document = json_decode((string) $json, true);
                foreach (is_array($document) ? AttachedFiles::idsOf($document) : [] as $id) {
                    $ids[$id] = $id;
                }
            }
        }
        if ($ids === []) {
            return null;
        }
        // Files in object storage that cannot be used are not "not found": the reason is told, and no folder is blamed
        $problem = $this->converter->storeProblem();
        if ($problem !== null) {
            return $this->stoppedWithDetail(PublicMessage::uploadsUnreachable(), self::storeDetail($problem) . ' Nothing was converted.');
        }
        if ($this->converter->filesPresent(array_values($ids))) {
            return null;
        }

        return $this->stoppedWithDetail(PublicMessage::uploadsNotFound(), 'The upload folder read was ' . ($this->converter->directory() ?? 'none (no folder could be named)') . '. Nothing was converted.');
    }

    /**
     * What the check of the object storage found, as a maintainer reads it: a fixed word for the reason, the failed step, and the name of a wrong setting or the service's HTTP status and error code.
     */
    private static function storeDetail(FilesCheck $problem): string
    {
        return 'The object storage check found: ' . $problem->forLog() . '.';
    }

    /**
     * Sets the convert cursor of every collection to its start, in one transaction: false when this connection no longer holds the lock.
     */
    private function markConvertReady(): bool
    {
        $this->connection->beginTransaction();
        try {
            foreach (self::COLLECTIONS as $collection) {
                if ($this->lockProgressRow($collection) === null) {
                    $this->connection->rollBack();

                    return false;
                }
                $this->update($collection, ['convert_cursor = ?' => self::CONVERT_FROM_START]);
            }
            $this->connection->commit();
        } catch (\Throwable $e) {
            $this->rollBack();

            throw $e;
        }

        return true;
    }

    /**
     * One batch of the conversion of a collection: the number of records it handled (0: nothing left to do), or null when this connection no longer holds the lock.
     *
     *  - `config`: the settings that name accounts, in one unit.
     *  - the others: a keyset pass by `uuid` over `idno_<c>`, BATCH records and BATCH_BYTES bytes at most (and, for `entities`, a bounded number of files); the
     *    cursor is `>uuid`. For `entities` it begins with what the files have shown so far (ReferenceConverter::NONE_SEEN, NONE_FOUND, FOUND). A pass that
     *    ends with attachments seen and none of their files found is the wrong folder: nothing was written to the files, the cursor goes back to the start so
     *    that the next step reads the folder again, and folderRefused is set.
     */
    private function convertBatch(string $collection): ?int
    {
        return $this->transaction($collection, function (array $progress) use ($collection): int {
            $cursor = $progress['convert_cursor'];
            if ($cursor === null || $cursor === self::CONVERT_DONE) {
                return 0;
            }
            if ($collection === 'config') {
                $this->converter->settings();
                $this->update($collection, ['convert_cursor = ?' => self::CONVERT_DONE]);

                return 1;
            }
            [$state, $after] = self::convertCursor($cursor);
            $table = 'idno_' . $collection;
            $candidates = $this->connection->fetchAllNumeric(
                'select ' . $this->columns(['uuid']) . ', length(' . $this->q('data') . ') from ' . $this->q($table)
                . ($after === null ? '' : ' where ' . $this->q('uuid') . ' > convert(? using utf8mb4) collate utf8mb4_unicode_520_ci') . ' order by ' . $this->q('uuid') . ' limit ' . self::BATCH,
                $after === null ? [] : [$after],
            );
            if ($candidates === []) {
                if ($collection === 'entities' && $state === ReferenceConverter::NONE_FOUND && !$this->withoutFiles) {
                    $this->update($collection, ['convert_cursor = ?' => self::CONVERT_FROM_START]);
                    $this->folderRefused = true;
                } else {
                    $this->update($collection, ['convert_cursor = ?' => self::CONVERT_DONE]);
                }

                return 1;
            }
            $uuids = $this->pickConvertible($collection, $candidates);
            $result = $this->converter->documents($collection, $uuids, $state);
            $this->update($collection, ['convert_cursor = ?' => ($collection === 'entities' ? $result['state'] : '') . '>' . $result['last']]);

            return max(1, $result['examined']);
        });
    }

    /**
     * What a convert cursor says: what the files have shown (only `entities` has one) and the uuid the pass is after (null: the start).
     *
     * @param string $cursor The stored cursor: `CONVERT_FROM_START`, `><uuid>`, or a letter of what the files showed, a `>` and the uuid
     *
     * @return array{0: string, 1: ?string} What the files have shown so far, and the uuid the pass starts after (null: from the start)
     */
    private static function convertCursor(string $cursor): array
    {
        if ($cursor === self::CONVERT_FROM_START) {
            return [ReferenceConverter::NONE_SEEN, null];
        }
        if ($cursor[0] === '>') {
            return [ReferenceConverter::NONE_SEEN, substr($cursor, 1)];
        }

        return [$cursor[0], substr($cursor, 2)];
    }

    /**
     * The leading records of $candidates (uuid, size of the document) that make one batch: their documents together at most the byte cap
     * (batchBytes()), and at least one.
     *
     * @param string                          $collection The collection the records are of
     * @param list<array{0: mixed, 1: mixed}> $candidates The records in uuid order, each as the uuid and the size of its document
     *
     * @return list<string> the uuids
     *
     * @throws \RuntimeException when the first record alone is larger than the memory left allows
     */
    private function pickConvertible(string $collection, array $candidates): array
    {
        $cap = $this->batchBytes();
        $picked = [];
        $bytes = 0;
        foreach ($candidates as [$uuid, $length]) {
            $size = (int) $length;
            if ($picked === []) {
                $available = self::memoryAvailable();
                if ($available !== null && $size * self::MEMORY_FACTOR > $available) {
                    throw new \RuntimeException(sprintf(
                        'The %s record %s is %d bytes, more than the memory left to PHP allows to convert (%d bytes free): raise memory_limit and continue the upgrade.',
                        $collection,
                        self::clean((string) $uuid),
                        $size,
                        $available,
                    ));
                }
            } elseif ($bytes + $size > $cap) {
                break;
            }
            $picked[] = (string) $uuid;
            $bytes += $size;
        }

        return $picked;
    }

    /**
     * The lines about what the conversion did in this step, and, when it is done, what it listed.
     *
     * @param array{0: int, 1: int, 2: int, 3: int} $before rows, settings, files marked and files missing at the start of the step
     * @param UpgradeProgress                       $progress The progress after the step, which says whether the whole upgrade is complete
     *
     * @return list<string> The lines to show; empty when the step changed nothing and nothing is left to list
     */
    private function conversionLines(array $before, UpgradeProgress $progress): array
    {
        $tally = $this->converter->tally;
        $lines = [];
        $rows = $tally->rows - $before[0];
        $settings = $tally->settings - $before[1];
        $marked = $tally->filesMarked - $before[2];
        $missing = $tally->filesMissing - $before[3];
        if ($rows + $settings + $marked + $missing > 0) {
            $lines[] = sprintf('Converted references: %d records rewritten, %d settings written, %d files marked (%d not in the upload folder).', $rows, $settings, $marked, $missing);
        }
        if ($progress->complete) {
            $listed = (new UnresolvedReferences($this->connection))->count();
            if ($listed > 0) {
                $lines[] = sprintf('%d references name no record and were left as they were: the admin page Legacy tables lists them, and idno:upgrade --status shows the first.', $listed);
            }
        }

        return $lines;
    }

    // ------------------------------------------------------------------ phase 4

    private function finish(): void
    {
        $this->connection->beginTransaction();
        try {
            foreach (self::COLLECTIONS as $collection) {
                if ($this->lockProgressRow($collection) === null) {
                    $this->connection->rollBack();

                    return;
                }
                $this->update($collection, ['completed_at = ?' => (string) time()]);
            }
            $this->connection->commit();
        } catch (\Throwable $e) {
            $this->rollBack();

            throw $e;
        }
    }

    // ------------------------------------------------------------------ batches

    /**
     * Runs $work in one transaction that has locked the collection's progress row and checked the
     * lock: what $work returns (it commits; 0 rolls back, nothing having been written), or null when
     * the lock is not held.
     *
     * @param string $collection The collection whose progress row is locked
     * @param \Closure(array{source_existed: bool, copied: int, rejected: int, position: ?string, verify_cursor: ?string, convert_cursor: ?string}): int $work
     *        The work, given the locked progress row; it returns how many rows it handled, or 0 to roll back
     *
     * @return int|null What $work returned; null when the lock was not held and $work did not run
     */
    private function transaction(string $collection, \Closure $work): ?int
    {
        $this->connection->beginTransaction();
        try {
            $progress = $this->lockProgressRow($collection);
            if ($progress === null) {
                $this->connection->rollBack();

                return null;
            }
            $result = $work($progress);
            if ($result === 0) {
                $this->connection->rollBack();
            } else {
                $this->connection->commit();
            }

            return $result;
        } catch (\Throwable $e) {
            $this->rollBack();

            throw $e;
        }
    }

    /**
     * Locks the collection's progress row for this transaction and checks that this connection
     * holds the upgrade lock: the row as it is in the database, or null when the lock is not held.
     *
     * @param string $collection The collection whose progress row is locked
     *
     * @return array{source_existed: bool, copied: int, rejected: int, position: ?string, verify_cursor: ?string, convert_cursor: ?string}|null The row's values; null when the upgrade lock is not held
     */
    private function lockProgressRow(string $collection): ?array
    {
        $row = $this->connection->fetchAssociative(
            'select ' . $this->columns(['source_existed', 'copied', 'rejected', 'position', 'verify_cursor', 'convert_cursor']) . ' from ' . $this->q(self::PROGRESS) . ' where ' . $this->q('collection') . ' = ? for update',
            [$collection],
        );
        if ($row === false) {
            throw new \LogicException('The upgrade has no progress row for ' . $collection . '.');
        }
        if (!$this->lock->holds()) {
            return null;
        }

        return [
            'source_existed' => (int) $row['source_existed'] === 1,
            'copied' => (int) $row['copied'],
            'rejected' => (int) $row['rejected'],
            'position' => $row['position'] === null ? null : (string) $row['position'],
            'verify_cursor' => $row['verify_cursor'] === null ? null : (string) $row['verify_cursor'],
            'convert_cursor' => $row['convert_cursor'] === null ? null : (string) $row['convert_cursor'],
        ];
    }

    /**
     * The leading rows of $candidates (uuid, _id, contents size, in uuid order) that make one batch:
     * their contents and search text together at most the byte cap (batchBytes()), and at least
     * one row.
     *
     * @param string                                    $collection The collection the rows are of
     * @param LegacySource                              $source     The 1.x database being read
     * @param string                                    $table      The table the rows are in (`<c>` or `legacy_<c>`)
     * @param list<array{0: string, 1: string, 2: int}> $candidates The rows in uuid order
     *
     * @return list<array{0: string, 1: string, 2: int}> The rows that make the batch, in the same order
     *
     * @throws \RuntimeException when the first row alone is larger than the memory left allows
     */
    private function pick(string $collection, LegacySource $source, string $table, array $candidates): array
    {
        if ($candidates === []) {
            return [];
        }
        $searchBytes = $source->searchSizes($table . '_search', array_column($candidates, 1));
        $cap = $this->batchBytes();
        $picked = [];
        $bytes = 0;
        foreach ($candidates as $candidate) {
            $size = $candidate[2] + ($searchBytes[$candidate[1]] ?? 0);
            if ($picked === []) {
                $available = self::memoryAvailable();
                if ($available !== null && $size * self::MEMORY_FACTOR > $available) {
                    throw new \RuntimeException(sprintf(
                        'The %s record %s is %d bytes, more than the memory left to PHP allows to copy (%d bytes free): raise memory_limit and continue the upgrade.',
                        $collection,
                        self::clean($candidate[0]),
                        $size,
                        $available,
                    ));
                }
            } elseif ($bytes + $size > $cap) {
                break;
            }
            $picked[] = $candidate;
            $bytes += $size;
        }

        return $picked;
    }

    /**
     * Copies the picked rows of $table (`<c>` or `legacy_<c>`) with their search text: [copied, rejected].
     *
     * @param string                                    $collection The collection the rows are of
     * @param LegacySource                              $source     The 1.x database being read
     * @param string                                    $table      The table the rows are in
     * @param list<array{0: string, 1: string, 2: int}> $picked     The rows to copy, as chosen by pick()
     *
     * @return array{int, int} How many rows were copied and how many were rejected
     */
    private function copyRows(string $collection, LegacySource $source, string $table, array $picked): array
    {
        $rows = $source->rows($table, array_column($picked, 0));
        $searches = $source->searchTexts($table . '_search', array_column($rows, 'id'));

        return $this->writer->copy($collection, $rows, $searches);
    }

    /**
     * BATCH_BYTES, or less when memory_limit leaves less than MEMORY_FACTOR times that free.
     */
    private function batchBytes(): int
    {
        $available = self::memoryAvailable();

        return $available === null ? self::BATCH_BYTES : max(1, min(self::BATCH_BYTES, intdiv($available, self::MEMORY_FACTOR)));
    }

    /**
     * The bytes PHP may still allocate, or null when memory_limit is unlimited.
     */
    private static function memoryAvailable(): ?int
    {
        $limit = trim((string) ini_get('memory_limit'));
        if ($limit === '' || $limit === '-1') {
            return null;
        }
        $bytes = (int) $limit;
        $bytes *= match (strtolower(substr($limit, -1))) {
            'g' => 1024 ** 3,
            'm' => 1024 ** 2,
            'k' => 1024,
            default => 1,
        };

        return max(0, $bytes - memory_get_usage(true));
    }

    /**
     * Sets columns of the collection's progress row ("column = ?" => value; a column name is
     * written as it is: only the literal names above).
     *
     * @param string                $collection  The collection whose progress row is changed
     * @param array<string, string> $assignments Each `column = ?` text and the value for its placeholder
     */
    private function update(string $collection, array $assignments): void
    {
        $this->connection->executeStatement(
            'update ' . $this->q(self::PROGRESS) . ' set ' . implode(', ', array_keys($assignments)) . ' where ' . $this->q('collection') . ' = ?',
            [...array_values($assignments), $collection],
        );
    }

    // ------------------------------------------------------------------ helpers

    /**
     * The names of the tables in the database.
     *
     * @return list<string> The table names as the database gives them
     */
    private function tables(): array
    {
        return array_map('strval', $this->connection->fetchFirstColumn('select table_name from information_schema.tables where table_schema = database()'));
    }

    /**
     * The progress rows as stored.
     *
     * @return array<string, array<string, mixed>> by collection
     */
    private function progressRows(): array
    {
        $rows = [];
        foreach ($this->connection->fetchAllAssociative('select * from ' . $this->q(self::PROGRESS)) as $row) {
            if (!array_key_exists('convert_cursor', $row)) {
                throw new \LogicException('The table ' . self::PROGRESS . ' has no convert_cursor column: it was made by an earlier development version of the baseline migration. Recreate the database (or add the column: convert_cursor VARCHAR(258) NULL).');
            }
            $rows[(string) $row['collection']] = $row;
        }

        return $rows;
    }

    /**
     * Whether every collection's progress row has a completion time.
     *
     * @param array<string, array<string, mixed>> $rows The progress rows as stored, by collection
     */
    private static function completed(array $rows): bool
    {
        foreach (self::COLLECTIONS as $collection) {
            if (($rows[$collection]['completed_at'] ?? null) === null) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether a 1.x database is there, under its own names or renamed (the one evidence rule:
     * isOneXDatabase() or isRenamedOneXDatabase()); other tables with 1.x names are not one.
     *
     * @param list<string> $tables The names of the tables in the database, in lower case
     */
    private static function hasLegacyTables(array $tables): bool
    {
        return self::isOneXDatabase($tables) || self::isRenamedOneXDatabase($tables);
    }

    /**
     * Whether every collection is marked ready for the rename (its verify cursor is set).
     *
     * @param array<string, array<string, mixed>> $rows The progress rows as stored, by collection
     */
    private static function ready(array $rows): bool
    {
        foreach (self::COLLECTIONS as $collection) {
            if (!isset($rows[$collection]) || $rows[$collection]['verify_cursor'] === null) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether every collection's verify pass is done and its conversion has been made ready (its convert cursor is set).
     *
     * @param array<string, array<string, mixed>> $rows The progress rows as stored, by collection
     */
    private static function converting(array $rows): bool
    {
        foreach (self::COLLECTIONS as $collection) {
            if (!isset($rows[$collection]) || ($rows[$collection]['convert_cursor'] ?? null) === null) {
                return false;
            }
        }

        return true;
    }

    /**
     * A failure: its detail (the exception's class and message, which may name a record or carry a
     * driver message) is private: logged and stored as `error_detail`; the public error is
     * PublicMessage::stopped().
     */
    private function fail(\Throwable $exception): void
    {
        $detail = self::clean($exception::class . ': ' . $exception->getMessage());
        $this->logger->error('The upgrade of the 1.x database stopped: ' . $detail);
        $this->storeError(PublicMessage::stopped(), $detail);
    }

    /**
     * Stores the error on every progress row (nothing when there is none: progress() then finds an
     * impossible state from the tables itself).
     */
    private function storeError(PublicMessage $error, ?string $detail = null): void
    {
        try {
            $this->connection->executeStatement(
                'update ' . $this->q(self::PROGRESS) . ' set ' . $this->q('error') . ' = ?, ' . $this->q('error_detail') . ' = ?',
                [$error->text, $detail === null ? null : self::clean($detail)],
            );
        } catch (\Throwable $e) {
            $this->logger->error('The upgrade could not store its error: ' . self::clean($e->getMessage()));
        }
    }

    /**
     * Rolls back the open transaction, if there is one, and ignores a failure of the rollback.
     */
    private function rollBack(): void
    {
        if (!$this->connection->isTransactionActive()) {
            return;
        }
        try {
            $this->connection->rollBack();
        } catch (\Throwable) {
            // The original error is what the caller needs (a lost connection fails both).
        }
    }

    /**
     * Quotes a table or column name for the database in use.
     */
    private function q(string $name): string
    {
        return $this->dialect->quoteIdentifier($name);
    }

    /**
     * Quotes the column names and joins them with commas, for a statement.
     *
     * @param list<string> $columns The column names to quote
     */
    private function columns(array $columns): string
    {
        return implode(', ', array_map($this->q(...), $columns));
    }
}
