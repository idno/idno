<?php

declare(strict_types=1);

namespace Idno\Upgrade\References;

use Doctrine\DBAL\Connection;
use Idno\Identity\SiteAddresses;
use Idno\Storage\RecordIndex;
use Idno\Storage\SettingsRecordStore;

/**
 * The work of one batch of the conversion of stored references (LegacyDataCopier's Convert phase), inside the transaction the copier opened: the settings
 * that name accounts, and a batch of the documents of a collection.
 *
 * A document is read, converted (DocumentReferences), and written back only when something in it changed, with its `owner` column from the converted document
 * (RecordIndex::owner(), the rule every save follows), and read back to be compared by its SHA-256. The references that name no record are listed
 * (UnresolvedReferences) in the same transaction. For a record of `entities` the stored files it names (AttachedFiles) are marked with its id
 * (FileMetadataConverter), at most FILE_OPERATIONS files in one batch.
 *
 * A plain helper of LegacyDataCopier, built with new.
 */
final class ReferenceConverter
{
    /** The files one batch looks at: a batch stops after the record that reaches it. */
    public const FILE_OPERATIONS = 100;

    /** No attachment has been seen yet. */
    public const NONE_SEEN = 'n';

    /** Attachments have been seen and none of their files is in the folder. */
    public const NONE_FOUND = 'w';

    /** At least one attached file is in the folder. */
    public const FOUND = 'f';

    /** The setting that counts the files the posts attach whose metadata was not converted (the administrator went on without them, or they were not in the folder). */
    public const UNCONVERTED = 'files_not_converted';

    public readonly ConversionTally $tally;

    /** @var list<string> the lines the runner reports: the folder the files are read from */
    public array $reports = [];

    private ?FileMetadataConverter $files = null;

    private bool $filesResolved = false;

    private ?string $directory = null;

    private ?\Idno\Storage\Files\FilesCheck $storeProblem = null;

    private bool $withoutFiles = false;

    private bool $recordsWritten = true;

    private ?SiteAddresses $addresses = null;

    private bool $addressesRead = false;

    private ?MemberDirectory $members = null;

    /**
     * @param Connection          $db         The database of the site being upgraded
     * @param UnresolvedReferences $unresolved Where the references that cannot be converted are listed
     * @param UploadedFiles|null  $uploaded   Finds the folder of the uploaded files and opens its store; null when files are not read
     * @param KnownAddresses|null $known      The addresses the site has been served at; null when none is known
     */
    public function __construct(
        private readonly Connection $db,
        private readonly UnresolvedReferences $unresolved,
        private readonly ?UploadedFiles $uploaded = null,
        private readonly ?KnownAddresses $known = null,
    )
    {
        $this->tally = new ConversionTally();
    }

    /**
     * Whether the conversion goes on whatever it finds of the files: the administrator chose to go on without the files that are not in the folder. Every file
     * that IS there is marked as ever; the number of the ones that are not is added to the setting UNCONVERTED, in the same transaction as the records that
     * attach them.
     */
    public function withoutFiles(bool $without): void
    {
        $this->withoutFiles = $without;
    }

    /**
     * Whether the documents are written when a reference in them changed: false to convert the files alone (a record a member may be saving meanwhile is
     * then not written).
     */
    public function writeRecords(bool $write): void
    {
        $this->recordsWritten = $write;
    }

    /**
     * Whether any of these files is in the folder the site's files are read from (false too when no folder can be named). Reads only.
     *
     * @param list<string> $fileIds The ids of the files to look for
     */
    public function filesPresent(array $fileIds): bool
    {
        $converter = $this->converter();
        foreach ($fileIds as $fileId) {
            if ($converter !== null && $converter->has($fileId)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The number of files the posts attach that are not converted, as the site records it (0 when nothing is recorded).
     */
    public function unconvertedFiles(): int
    {
        $count = $this->setting(self::UNCONVERTED);

        return is_int($count) && $count > 0 ? $count : 0;
    }

    /**
     * Records how many files are still not converted: written only when something is recorded already or there is something to record.
     */
    public function recordUnconvertedFiles(int $count): void
    {
        if ($count !== $this->unconvertedFiles() && ($count > 0 || $this->setting(self::UNCONVERTED) !== null)) {
            $this->writeSetting(self::UNCONVERTED, $count);
        }
    }

    /**
     * Writes the stored set of closed accounts before any record's owner is rewritten: a closed account's posts are hidden because their owner is in
     * `closed_account_ids`, so the set must hold the id of each closed account by the time a post names its owner by id. The accounts are the ones that were closed
     * when the 1.x site was last used (ClosedAccounts: the marks of Idno 1.9, the members' own `account_closed`, and the setting `closed_accounts`, which this code
     * writes): each is added with its record id to `closed_account_ids` and its public id to `closed_accounts`, the list the site rebuilds the ids from when an
     * account is closed or opened. Ids are added and nothing is removed. The marks (records of the class `Idno\Entities\ClosedAccount`) are left as they are. A
     * public id that names no member is listed.
     */
    public function settings(): void
    {
        $this->removeStoredStorageCredentials();
        $accounts = $this->setting('closed_accounts');
        $ids = $this->setting('closed_account_ids');
        $accounts = is_array($accounts) ? array_values(array_filter($accounts, 'is_string')) : [];
        $ids = is_array($ids) ? array_values(array_filter($ids, 'is_string')) : [];
        $claims = [...ClosedAccounts::named($accounts), ...ClosedAccounts::fromDatabase($this->db)];
        if ($claims === []) {
            return;
        }
        $map = ReferenceMap::lookUp($this->db, array_values(array_unique(array_column($claims, 'value'))));
        $merged = ClosedAccounts::merge($accounts, $ids, $claims, static fn (string $value): ?string => $map->idOf($value, ReferenceFields::USER));
        foreach ($merged['unresolved'] as $claim) {
            $this->list($claim['collection'], $claim['record'], $claim['field'], $claim['value']);
        }
        if ($merged['accounts'] !== $accounts) {
            $this->writeSetting('closed_accounts', $merged['accounts']);
        }
        if ($merged['ids'] !== $ids) {
            $this->writeSetting('closed_account_ids', $merged['ids']);
        }
    }

    /**
     * The access key and secret of object storage that the stored settings hold are removed: they are read from config.ini or the environment only. The line
     * that says so (and never what was removed) is for an upgrader whose boot configuration holds no key yet: files in object storage need one.
     */
    private function removeStoredStorageCredentials(): void
    {
        $removed = (new StoredStorageCredentials($this->db))->remove();
        if ($removed['rows'] === 0) {
            return;
        }
        $this->tally->settings += $removed['rows'];
        if ($removed['values'] > 0 && !($this->uploaded?->suppliesCredentials() ?? false)) {
            $this->reports[] = 'The access key and secret for object storage that were saved with this site\'s settings were removed: they are read from configuration/config.ini or the environment only (aws_key and aws_secret, or IDNO_AWS_KEY and IDNO_AWS_SECRET).'
                . ($this->uploaded?->isObjectStorage() ? ' This site\'s files are in object storage, and they will not be reachable until aws_key and aws_secret are set there (unless the server has credentials of its own).' : '');
        }
    }

    /**
     * The addresses the site has been served at, or null when none is known (the comments' authors are then left as they are).
     */
    private function addresses(): ?SiteAddresses
    {
        if (!$this->addressesRead) {
            $this->addressesRead = true;
            $this->addresses = $this->known?->forDatabase($this->db);
        }

        return $this->addresses;
    }

    /**
     * The members by handle and public id, for the authors of comments and the reporters a moderation case mailed (with no address of the site known, no comment is matched to anyone).
     */
    private function members(): ?MemberDirectory
    {
        if ($this->members === null) {
            $ids = $this->setting('closed_account_ids');
            $this->members = MemberDirectory::fromDatabase($this->db, is_array($ids) ? array_values(array_filter($ids, 'is_string')) : []);
        }

        return $this->members;
    }

    /**
     * Converts the documents with these uuids (`$uuids`, in the order of the collection's keyset, at least one) of the collection.
     *
     * @param string       $collection The collection (table without `idno_`) the documents are in
     * @param list<string> $uuids      The uuids of the documents to convert
     * @param string       $state NONE_SEEN, NONE_FOUND or FOUND: what the batches before found of the attached files
     *
     * @return array{last: string, state: string, examined: int} the uuid of the last record handled (a batch that reached its file limit stops early), the new state and how many records were handled
     */
    public function documents(string $collection, array $uuids, string $state): array
    {
        $table = 'idno_' . $collection;
        $rows = $this->db->fetchAllAssociative(
            'select `id`, `uuid`, `owner`, `data` from `' . $table . '` where `uuid` in (' . implode(', ', array_fill(0, count($uuids), '?')) . ') order by `uuid`',
            $uuids,
        );
        $documents = [];
        $values = [];
        $members = null;
        foreach ($rows as $index => $row) {
            $document = json_decode((string) $row['data'], true);
            if (!is_array($document)) {
                $this->list($collection, (string) $row['id'], '(document)', 'the stored document is not JSON');
                continue;
            }
            $documents[$index] = $document;
            array_push($values, ...DocumentReferences::valuesIn($document));
            if ($collection === 'entities' && DocumentReferences::needsMembers($document)) {
                $members = $this->members();
            }
        }
        $map = ReferenceMap::lookUp($this->db, array_values(array_unique($values)), $members);
        $addresses = $members === null ? null : $this->addresses();

        $last = '';
        $examined = 0;
        $operations = 0;
        $missingBefore = $this->tally->filesMissing;
        $expected = [];
        foreach ($rows as $index => $row) {
            $last = (string) $row['uuid'];
            ++$examined;
            if (!isset($documents[$index])) {
                continue;
            }
            $id = (string) $row['id'];
            $converted = DocumentReferences::convert($documents[$index], $map, $addresses);
            foreach ($converted->unresolved as $reference) {
                $this->list($collection, $id, $reference['field'], $reference['value']);
            }
            if ($converted->changed && $this->recordsWritten) {
                $json = json_encode($converted->document);
                if ($json === false) {
                    throw new \RuntimeException('The ' . $collection . ' record ' . $id . ' could not be written again as JSON: ' . json_last_error_msg() . '.');
                }
                // The owner column follows the document's owner when that is what changed (the rule a save follows), and is left alone otherwise
                if (($converted->document['owner'] ?? null) !== ($documents[$index]['owner'] ?? null)) {
                    $this->db->executeStatement('update `' . $table . '` set `data` = ?, `owner` = ? where `id` = ?', [$json, RecordIndex::owner($converted->document), $id]);
                } else {
                    $this->db->executeStatement('update `' . $table . '` set `data` = ? where `id` = ?', [$json, $id]);
                }
                $expected[$id] = hash('sha256', $json);
                ++$this->tally->rows;
            }
            if ($collection === 'entities' && $this->uploaded !== null) {
                $files = AttachedFiles::idsOf($converted->document);
                if ($files !== []) {
                    $state = $this->markFiles($id, $files, (string) $row['uuid'], $state, $operations);
                }
            }
            if ($operations >= self::FILE_OPERATIONS) {
                break;
            }
        }
        $missed = $this->tally->filesMissing - $missingBefore;
        if ($this->withoutFiles && $missed > 0) {
            $this->tally->filesSkipped += $missed;
            $this->writeSetting(self::UNCONVERTED, $this->unconvertedFiles() + $missed);
        }
        $this->verify($table, $expected);

        return ['last' => $last, 'state' => $state, 'examined' => $examined];
    }

    /**
     * Marks the files of one record; the state after it.
     *
     * @param string       $entityId   The record id of the post
     * @param list<string> $fileIds    The ids of the files it attaches
     * @param string       $entityUuid The post's uuid
     * @param string       $state      NONE_SEEN, NONE_FOUND or FOUND, before this record
     * @param int          $operations The count of files looked at in the batch; each file adds one
     * @return string The state after this record
     */
    private function markFiles(string $entityId, array $fileIds, string $entityUuid, string $state, int &$operations): string
    {
        if ($state === self::NONE_SEEN) {
            $state = self::NONE_FOUND;
        }
        $converter = $this->converter();
        foreach ($fileIds as $fileId) {
            ++$operations;
            $outcome = $converter?->outcome($fileId, $entityId, $entityUuid, fn (string $uuid): bool => $this->db->fetchOne('select 1 from `idno_entities` where `uuid` = ?', [$uuid]) !== false) ?? FileMetadataConverter::MISSING;
            switch ($outcome) {
                case FileMetadataConverter::WRITTEN:
                    ++$this->tally->filesMarked;
                    $state = $this->found($state);
                    break;
                case FileMetadataConverter::UNCHANGED:
                case FileMetadataConverter::ELSEWHERE:
                    $state = $this->found($state);
                    break;
                case FileMetadataConverter::CLAIMED:
                    ++$this->tally->filesClaimed;
                    $state = $this->found($state);
                    $this->list('entities', $entityId, 'attachments', $fileId);
                    break;
                default:
                    ++$this->tally->filesMissing;
            }
        }

        return $state;
    }

    /**
     * The first file found: the folder is the right one, so the site keeps naming it (`file_path_host`) when its configuration did not.
     */
    private function found(string $state): string
    {
        if ($state !== self::FOUND && $this->directory !== null && $this->uploaded !== null && !$this->uploaded->isNamed($this->db)) {
            $this->writeSetting('file_path_host', $this->directory);
        }

        return self::FOUND;
    }

    /**
     * The converter of the files' metadata, made the first time it is asked for. Null when files are not read, when object storage cannot be used
     * (storeProblem() says why) or when no folder holds the site's files.
     */
    private function converter(): ?FileMetadataConverter
    {
        if ($this->filesResolved) {
            return $this->files;
        }
        $this->filesResolved = true;
        if ($this->uploaded === null || !$this->uploaded->configured()) {
            return null;
        }
        // Files in object storage that cannot be used are not read at all (every file would be "not there"): the caller says why
        $this->storeProblem = $this->uploaded->problem();
        if ($this->storeProblem !== null) {
            return null;
        }
        $directory = $this->uploaded->directory($this->db);
        if ($directory === null) {
            return null;
        }
        $this->directory = $directory;
        $this->reports[] = 'The uploaded files are read from the folder ' . $directory . ' of the upload directory.';

        return $this->files = new FileMetadataConverter($this->uploaded->store($directory));
    }

    /**
     * Why the files cannot be read, when they are in object storage that cannot be used (null: they can be read, or there is no folder to read).
     */
    public function storeProblem(): ?\Idno\Storage\Files\FilesCheck
    {
        $this->converter();

        return $this->storeProblem;
    }

    /**
     * The folder the files were read from, or null when none could be named (known once a file was looked for).
     */
    public function directory(): ?string
    {
        return $this->directory;
    }

    /**
     * Reads the rewritten rows back: the SHA-256 the database computes must be the one of what was written.
     *
     * @param array<string, string> $expected hash by record id
     */
    private function verify(string $table, array $expected): void
    {
        if ($expected === []) {
            return;
        }
        $rows = $this->db->fetchAllKeyValue(
            'select `id`, sha2(`data`, 256) from `' . $table . '` where `id` in (' . implode(', ', array_fill(0, count($expected), '?')) . ')',
            array_map('strval', array_keys($expected)),
        );
        foreach ($expected as $id => $hash) {
            if (($rows[$id] ?? null) !== $hash) {
                throw new \UnexpectedValueException('The ' . $table . ' record ' . $id . ' does not read back as it was written.');
            }
        }
    }

    /**
     * Lists a reference that cannot be converted, and counts it when it was not listed already.
     *
     * @param string $collection The collection the record is in
     * @param string $recordId   The record's id
     * @param string $field      The field that holds the reference
     * @param string $value      The reference
     */
    private function list(string $collection, string $recordId, string $field, string $value): void
    {
        if ($this->unresolved->record($collection, $recordId, $field, $value)) {
            ++$this->tally->listed;
        }
    }

    /**
     * The value of a site setting as it is stored, or null when it is not set.
     */
    private function setting(string $name): mixed
    {
        $value = $this->db->fetchOne('select `value` from `' . SettingsRecordStore::TABLE . '` where `name` = ?', [$name]);

        return is_string($value) ? json_decode($value, true) : null;
    }

    /**
     * Stores a site setting as JSON, adding it when it is new.
     *
     * @param string $name  The setting's name
     * @param mixed  $value The value to store, which must be encodable as JSON
     */
    private function writeSetting(string $name, mixed $value): void
    {
        $json = json_encode($value);
        if ($json === false) {
            throw new \RuntimeException('The setting ' . $name . ' could not be written as JSON.');
        }
        $exists = $this->db->fetchOne('select 1 from `' . SettingsRecordStore::TABLE . '` where `name` = ?', [$name]);
        if ($exists !== false) {
            $this->db->executeStatement('update `' . SettingsRecordStore::TABLE . '` set `value` = ? where `name` = ?', [$json, $name]);
        } else {
            $position = (int) $this->db->fetchOne('select coalesce(max(`position`) + 1, 0) from `' . SettingsRecordStore::TABLE . '`');
            $this->db->executeStatement('insert into `' . SettingsRecordStore::TABLE . '` (`name`, `value`, `position`) values (?, ?, ?)', [$name, $json, $position]);
        }
        ++$this->tally->settings;
    }
}
