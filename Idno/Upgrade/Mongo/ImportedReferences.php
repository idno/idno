<?php

declare(strict_types=1);

namespace Idno\Upgrade\Mongo;

use Doctrine\DBAL\Connection;
use Idno\Identity\SiteAddresses;
use Idno\Storage\Files\FileStore;
use Idno\Storage\JsonRecordStore;
use Idno\Storage\Platform\Dialect;
use Idno\Storage\RecordStore;
use Idno\Upgrade\References\AttachedFiles;
use Idno\Upgrade\References\ClosedAccounts;
use Idno\Upgrade\References\ConversionTally;
use Idno\Upgrade\References\DocumentReferences;
use Idno\Upgrade\References\FileMetadataConverter;
use Idno\Upgrade\References\KnownAddresses;
use Idno\Upgrade\References\MemberDirectory;
use Idno\Upgrade\References\ReferenceFields;
use Idno\Upgrade\References\ReferenceMap;
use Idno\Upgrade\References\StoreLookups;
use Idno\Upgrade\References\UnresolvedReferences;

/**
 * The second pass of the MongoDB import: once every record, the settings and the files are in, the references the records hold (the owner and the audience of a
 * post, the readers of a group, the members a member follows, ...: ReferenceFields, the list the upgrade of a 1.x SQL site converts) become record ids, and the
 * files the records attach are marked with their post, so that the imported site ends in the shape an upgraded one has.
 *
 *  - The accounts that were closed (ClosedAccounts: the setting `closed_accounts`, the marks Idno 1.9 made, the members' own `account_closed`) are added to
 *    `closed_account_ids` FIRST, before any owner is rewritten, so that a closed account's posts are never readable in between.
 *  - Then each of `entities`, `reader` and `site`, in the source's `_id` order, a record at a time (never a collection in memory): the record is loaded by id from
 *    the store, converted by DocumentReferences over a ReferenceMap answered by the store itself (StoreLookups keeps the answers, bounded), saved only when
 *    something changed, and read back and compared. `created` and `updated` are not touched. A value that names no record, or one of the wrong kind, or two,
 *    is left exactly as it was and listed (`idno_upgrade_unresolved`); nothing is deleted or guessed.
 *  - The files a post attaches (AttachedFiles) get `attached_entity_id`, the post's id, and `attached_entity`, its public id when the file names none (the reader
 *    and the way back read it); a file that names another post that exists is left to that post, and a file not in the store is counted, not an error.
 *
 * It works on the RecordStore and the Connection alone, so it runs on SQLite as on MySQL and MariaDB. A record's batch (200) is one transaction. The pass is
 * idempotent: a second run writes nothing (the tally's writes() is zero). A pass that failed or was interrupted leaves a target the import never marked complete:
 * the import is started again on a new, empty database.
 *
 * Built with new by the importer, which runs while the legacy application is not booted.
 */
final class ImportedReferences
{
    /** Records handled per transaction. */
    private const BATCH = 200;

    /** How often (in records) the progress is reported. */
    private const REPORT_EVERY = 1000;

    private readonly ConversionTally $tally;

    private readonly UnresolvedReferences $unresolved;

    private readonly StoreLookups $lookups;

    private readonly FileMetadataConverter $marks;

    private readonly ImportedSettings $settings;

    private ?bool $folderNamed = null;

    private ?SiteAddresses $addresses = null;

    private bool $addressesRead = false;

    private ?MemberDirectory $members = null;

    /**
     * @param MongoSource $source The imported MongoDB export, which lists the records to convert
     * @param RecordStore $store The new site's record store, where the records are read and rewritten
     * @param Connection $target The new site's database connection, for transactions and the unresolved list
     * @param Dialect $dialect The SQL dialect of that database
     * @param FileStore $files The new site's file store, where the files the posts attach are marked
     * @param KnownAddresses|null $known The addresses the imported site has been served at; null when none is known
     */
    public function __construct(
        private readonly MongoSource $source,
        private readonly RecordStore $store,
        private readonly Connection $target,
        private readonly Dialect $dialect,
        private readonly FileStore $files,
        private readonly ?KnownAddresses $known = null,
    )
    {
        $this->tally = new ConversionTally();
        $this->unresolved = new UnresolvedReferences($target);
        $this->lookups = new StoreLookups($store);
        $this->marks = new FileMetadataConverter($files);
        $this->settings = new ImportedSettings($target, $dialect);
    }

    /**
     * Converts every reference of the imported site.
     *
     * @param \Closure(string): void $report receives one line at a time
     */
    public function run(\Closure $report): ConversionTally
    {
        $this->closedAccounts();
        foreach (MongoImporter::COLLECTIONS as $collection) {
            $this->convert($collection, $report);
        }

        return $this->tally;
    }

    /**
     * The references left as they were: the number listed in all, and the first of them, safe to print.
     *
     * @param int $limit The most references to return in `first`
     *
     * @return array{count: int, first: list<array{collection: string, record_id: string, field: string, value: string}>} How many references were left, and the first $limit
     */
    public function unresolved(int $limit): array
    {
        return ['count' => $this->unresolved->count(), 'first' => $this->unresolved->first($limit)];
    }

    /**
     * The accounts that were closed when the source site was last used are added to the stored set: `closed_account_ids` gains their record ids and
     * `closed_accounts` their public ids (the site rebuilds the ids from them when an account is closed or opened). They are the accounts the setting
     * `closed_accounts` names, the accounts Idno 1.9 marked (a record of the class `Idno\Entities\ClosedAccount`, left exactly as it is) and the members whose own
     * `account_closed` is set (ClosedAccounts). An address that names no member is listed.
     */
    private function closedAccounts(): void
    {
        $accounts = $this->settings->get('closed_accounts');
        $accounts = is_array($accounts) ? array_values(array_filter($accounts, 'is_string')) : [];
        $ids = $this->settings->get('closed_account_ids');
        $ids = is_array($ids) ? array_values(array_filter($ids, 'is_string')) : [];
        $claims = [...ClosedAccounts::named($accounts), ...ClosedAccounts::fromStore($this->store)];
        if ($claims === []) {
            return;
        }
        $map = ReferenceMap::lookUpInStore($this->store, array_values(array_filter(array_column($claims, 'value'), 'is_string')), $this->lookups);
        $merged = ClosedAccounts::merge($accounts, $ids, $claims, fn (string $value): ?string => $map->idOf($value, ReferenceFields::USER));
        $this->target->beginTransaction();
        try {
            foreach ($merged['unresolved'] as $claim) {
                $this->list($claim['collection'], $claim['record'], $claim['field'], $claim['value']);
            }
            if ($merged['accounts'] !== $accounts) {
                $this->settings->put('closed_accounts', $merged['accounts']);
                ++$this->tally->settings;
            }
            if ($merged['ids'] !== $ids) {
                $this->settings->put('closed_account_ids', $merged['ids']);
                ++$this->tally->settings;
            }
            $this->target->commit();
        } catch (\Throwable $e) {
            $this->rollBack();

            throw $e;
        }
    }

    /**
     * Converts the references of every record of a collection, in transactions of BATCH records, reporting progress as it goes.
     *
     * @param string $collection The collection to convert
     * @param \Closure(string): void $report receives one line at a time
     */
    private function convert(string $collection, \Closure $report): void
    {
        $counted = $this->source->count($collection);
        $read = 0;
        $this->target->beginTransaction();
        try {
            foreach ($this->source->documents($collection) as $item) {
                ++$read;
                if ($item['document'] !== null) {
                    $this->convertRecord($collection, $item['id']);
                }
                if ($read % self::BATCH === 0) {
                    $this->target->commit();
                    $this->target->beginTransaction();
                }
                if ($read % self::REPORT_EVERY === 0) {
                    $report(sprintf('references in %s: %d of %d records', $collection, $read, $counted));
                }
            }
            $this->target->commit();
        } catch (\Throwable $e) {
            $this->rollBack();

            throw $e;
        }
    }

    /**
     * Converts the references of one record: lists each one that names nothing, saves the record when something changed, and marks the files it attaches.
     *
     * @param string $collection The record's collection
     * @param string $id The record's `_id`; a record stored under another id is left alone
     */
    private function convertRecord(string $collection, string $id): void
    {
        $record = $this->store->findById($collection, $id);
        // A reject has no record, and the database may answer another record for an id it equates with this one: only the record of this id is converted here
        if ($record === null || (string) ($record['_id'] ?? '') !== $id) {
            return;
        }
        $members = null;
        if ($collection === 'entities' && DocumentReferences::needsMembers($record)) {
            $members = $this->members();
        }
        $map = ReferenceMap::lookUpInStore($this->store, DocumentReferences::valuesIn($record), $this->lookups, $members);
        $converted = DocumentReferences::convert($record, $map, $members === null ? null : $this->addresses());
        foreach ($converted->unresolved as $reference) {
            $this->list($collection, $id, $reference['field'], $reference['value']);
        }
        if ($converted->changed) {
            $this->write($collection, $id, $converted->document);
        }
        if ($collection === 'entities') {
            $files = AttachedFiles::idsOf($converted->document);
            if ($files !== []) {
                $this->mark($id, is_string($converted->document['uuid'] ?? null) ? $converted->document['uuid'] : '', $files);
            }
        }
    }

    /**
     * The addresses the imported site has been served at (null when none is known: the comments' authors are then left as they are).
     */
    private function addresses(): ?SiteAddresses
    {
        if (!$this->addressesRead) {
            $this->addressesRead = true;
            $this->addresses = $this->known?->forStored($this->settings->get('url'));
        }

        return $this->addresses;
    }

    /**
     * The members by handle and public id, for the authors of comments and the reporters a moderation case mailed.
     */
    private function members(): ?MemberDirectory
    {
        if ($this->members === null) {
            $ids = $this->settings->get('closed_account_ids');
            $this->members = MemberDirectory::fromStore($this->store, is_array($ids) ? array_values(array_filter($ids, 'is_string')) : []);
        }

        return $this->members;
    }

    /**
     * Saves the converted record and reads it back: it must be what was written.
     *
     * @param string $collection The record's collection
     * @param string $id The record's `_id`
     * @param array<int|string, mixed> $document The converted record
     *
     * @throws \RuntimeException when the record does not read back as it was written
     */
    private function write(string $collection, string $id, array $document): void
    {
        $table = JsonRecordStore::tableName($collection);
        $created = $table === null ? false : $this->target->fetchOne('select ' . $this->dialect->quoteIdentifier('created') . ' from ' . $this->dialect->quoteIdentifier($table) . ' where ' . $this->dialect->quoteIdentifier('id') . ' = ?', [$id]);
        $saved = $this->store->save($collection, $document);
        if ($table !== null && $created !== false && $saved === $id) {
            // A record with no `created` is saved with the time of the save: its column is what it was
            $this->target->executeStatement('update ' . $this->dialect->quoteIdentifier($table) . ' set ' . $this->dialect->quoteIdentifier('created') . ' = ? where ' . $this->dialect->quoteIdentifier('id') . ' = ? and ' . $this->dialect->quoteIdentifier('created') . ' <> ?', [(string) $created, $id, (string) $created]);
        }
        if ($saved === false || $saved !== $id || $this->store->findById($collection, $id) !== json_decode((string) json_encode($document), true)) {
            throw new \RuntimeException(sprintf(
                'The %s record %s did not read back from the new database as it was written when its references were converted: the import stopped. Import again into a new, empty database.',
                $collection,
                $id,
            ));
        }
        ++$this->tally->rows;
    }

    /**
     * Marks each file a post attaches as belonging to the post, and lists the ones another post already claims.
     *
     * @param string $entityId The post's `_id`
     * @param string $entityUuid The post's public id, or an empty string when it has none
     * @param list<string> $fileIds The ids of the files the post attaches
     */
    private function mark(string $entityId, string $entityUuid, array $fileIds): void
    {
        foreach ($fileIds as $fileId) {
            if (!$this->folderNamed()) {
                ++$this->tally->filesMissing;
                continue;
            }
            switch ($this->marks->outcome($fileId, $entityId, $entityUuid, fn (string $uuid): bool => $this->lookups->hasPublicId($uuid), true)) {
                case FileMetadataConverter::WRITTEN:
                    ++$this->tally->filesMarked;
                    break;
                case FileMetadataConverter::CLAIMED:
                    ++$this->tally->filesClaimed;
                    $this->list('entities', $entityId, 'attachments', $fileId);
                    break;
                case FileMetadataConverter::MISSING:
                    ++$this->tally->filesMissing;
                    break;
            }
        }
    }

    /**
     * Whether the folder the files are in can be named (a source with no files may have none: the files its posts attach are then missing).
     */
    private function folderNamed(): bool
    {
        if ($this->folderNamed === null) {
            try {
                $this->files->path(str_repeat('0', 24));
                $this->folderNamed = true;
            } catch (\RuntimeException) {
                $this->folderNamed = false;
            }
        }

        return $this->folderNamed;
    }

    /**
     * Lists a reference that names nothing, counting it when it was not listed before.
     *
     * @param string $collection The collection of the record that holds it
     * @param string $recordId The record's `_id`
     * @param string $field The field that holds the reference
     * @param string $value The reference as written
     */
    private function list(string $collection, string $recordId, string $field, string $value): void
    {
        if ($this->unresolved->record($collection, $recordId, $field, $value)) {
            ++$this->tally->listed;
        }
    }

    /**
     * Rolls back the open transaction, if any, ignoring a failure of the rollback.
     */
    private function rollBack(): void
    {
        try {
            if ($this->target->isTransactionActive()) {
                $this->target->rollBack();
            }
        } catch (\Throwable) {
        }
    }
}
