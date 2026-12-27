<?php

declare(strict_types=1);

namespace Idno\Console;

use Idno\Storage\Criteria;
use Idno\Storage\Files\FileStore;
use Idno\Storage\JsonRecordStore;
use Idno\Storage\RecordStore;
use Idno\Upgrade\References\AttachedFiles;
use Idno\Upgrade\References\EmptiedAttachments;
use Idno\Upgrade\References\FileMetadataConverter;
use Idno\Upgrade\References\UnresolvedReferences;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireServiceClosure;

/**
 * `idno:photos:repair-attachments [--dry-run]`: gives the photo posts whose attachment entry was emptied their picture back. It is for a site that kept its
 * files in MongoDB (imported with `idno:import:mongo`): a release of 2017 saved the older photo posts of such sites with an attachment that names no file, so
 * the post shows a thumbnail at most, or nothing, while the picture is still in the store.
 *
 * The picture is found by the rule of `EmptiedAttachments` (the file made just before the post's first thumbnail, or just before the post), among the files
 * that are in the store, are pictures by their bytes, are not thumbnails by their name, are named by no record of the site and belong to no post. A post whose
 * picture the rule does not name is left exactly as it is and listed; nothing is guessed, and no file is changed but the one a post is given, which is marked
 * with its post (`attached_entity_id`), as an upload marks it.
 *
 * It reads the photo posts, then (only when one is emptied) lists the store and reads every record once to learn which files are named. Each post is written
 * whole and on its own, straight to the record store as the upgrade writes (no `canEdit()`, no events, `updated` kept); a post that changed between its read
 * and its write is left. It is safe to run again: a repaired post is no longer emptied. `--dry-run` reads and counts and writes nothing.
 *
 * Exit codes: 0 when the run finished (whether or not posts were left), 1 when a post could not be written (run it again) or the legacy application is not there.
 *
 *     composer console -- idno:photos:repair-attachments --dry-run
 */
#[AsCommand(name: 'idno:photos:repair-attachments', description: 'Gives photo posts whose attachment was emptied (a site imported from MongoDB) their picture back')]
final class RepairPhotoAttachmentsCommand extends Command
{
    /** The records read and held in memory at a time. */
    public const BATCH = 200;

    /** The posts left as they are that are printed one by one; the rest are counted. */
    public const LISTED = 50;

    /** The collections whose records may name a file. */
    private const COLLECTIONS = ['entities', 'reader', 'site'];

    /** The bytes of a file read to tell whether it is a picture. */
    private const HEAD = 4096;

    /**
     * @param \Closure(): RecordStore $store the record store the posts are read from and saved to, built when first needed
     * @param \Closure(): FileStore $files the file store the pictures are looked up in, built when first needed
     * @param \Closure(): \Doctrine\DBAL\Connection $connection the site's database, to keep the `created` column of a record whose document has no `created`
     */
    public function __construct(
        #[AutowireServiceClosure(RecordStore::class)]
        private readonly \Closure $store,
        #[AutowireServiceClosure(FileStore::class)]
        private readonly \Closure $files,
        #[AutowireServiceClosure('database_connection')]
        private readonly \Closure $connection,
    )
    {
        parent::__construct();
    }

    /** Declares the option and the help text described on the class. */
    protected function configure(): void
    {
        $this
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Say what would be repaired and change nothing')
            ->setHelp(
                "For a site imported from MongoDB whose older photo posts show no picture (or only a small one).\n"
                . "Each such post gets back the picture that was uploaded just before its first thumbnail, when exactly that file is still in the store and no record uses it.\n"
                . "A post whose picture cannot be told is left as it is and listed. It is safe to run again.\n\n"
                . "  idno:photos:repair-attachments --dry-run\n"
                . '  idno:photos:repair-attachments',
            );
    }

    /** Finds the emptied posts, the files that may be their pictures, and gives each post the one the rule names. */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $error = $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output;
        $dryRun = (bool) $input->getOption('dry-run');
        $store = ($this->store)();
        $files = ($this->files)();

        // The emptied posts, by id, with where the search for each starts
        $anchors = [];
        $unanchored = [];
        $photos = 0;
        foreach ($this->records($store, 'entities', Criteria::fromLegacyArray(['entity_subtype' => AttachedFiles::PHOTO])) as $record) {
            ++$photos;
            $id = $record['_id'] ?? null;
            if (!is_string($id) || $id === '' || !EmptiedAttachments::isEmptied($record)) {
                continue;
            }
            $anchor = EmptiedAttachments::anchor($record);
            if ($anchor === null) {
                $unanchored[] = $id;
            } else {
                $anchors[$id] = $anchor;
            }
        }
        $emptied = count($anchors) + count($unanchored);
        $output->writeln(($dryRun ? 'Dry run: nothing will be changed. ' : '') . 'Photo posts looked at: ' . $photos);
        $output->writeln('Photo posts whose attachment names no file: ' . $emptied);
        if ($anchors === []) {
            $this->listLeft($output, array_map(static fn (string $id): array => [$id, 'has nothing that tells when its picture was uploaded'], $unanchored));

            return Command::SUCCESS;
        }

        // The files made in the seconds a picture of one of the posts was made in
        $seconds = [];
        foreach ($anchors as $anchor) {
            $range = EmptiedAttachments::range($anchor);
            for ($second = (int) hexdec(substr($range['from'], 0, 8)); $second <= (int) hexdec(substr($range['before'], 0, 8)); ++$second) {
                $seconds[sprintf('%08x', $second)] = true;
            }
        }
        $candidates = [];
        foreach ($files->ids() as $fileId) {
            $fileId = strtolower((string) $fileId);
            if (EmptiedAttachments::isObjectId($fileId) && isset($seconds[substr($fileId, 0, 8)])) {
                $candidates[$fileId] = true;
            }
        }
        if ($output->isVerbose()) {
            $output->writeln('Files uploaded at the times of those posts: ' . count($candidates));
        }

        // ... that no record names
        foreach (self::COLLECTIONS as $collection) {
            if ($candidates === [] || JsonRecordStore::tableName($collection) === null) {
                continue;
            }
            foreach ($this->records($store, $collection, Criteria::fromLegacyArray([])) as $record) {
                foreach (EmptiedAttachments::idsNamedIn($record) as $named) {
                    unset($candidates[$named]);
                }
            }
        }

        // ... and that are pictures belonging to no post
        $pictures = [];
        foreach (array_keys($candidates) as $fileId) {
            $picture = $this->picture($files, (string) $fileId);
            if ($picture !== null) {
                $pictures[(string) $fileId] = $picture;
            }
        }
        if ($output->isVerbose()) {
            $output->writeln('Of those, pictures that no record names: ' . count($pictures));
        }

        $marks = new FileMetadataConverter($files);
        $repaired = 0;
        $failed = 0;
        $left = array_map(static fn (string $id): array => [$id, 'has nothing that tells when its picture was uploaded'], $unanchored);
        ksort($anchors, SORT_STRING);
        foreach ($anchors as $id => $anchor) {
            $id = (string) $id;
            $fileId = EmptiedAttachments::pick($anchor, array_map(strval(...), array_keys($pictures)));
            if ($fileId === null) {
                $left[] = [$id, 'no picture that is this post\'s alone was found'];
                continue;
            }
            $entry = EmptiedAttachments::entry($fileId, $pictures[$fileId]['type'], $pictures[$fileId]['length'], $pictures[$fileId]['name']);
            // A picture is one post's: the next post does not get it
            unset($pictures[$fileId]);
            if ($dryRun) {
                ++$repaired;
                if ($output->isVeryVerbose()) {
                    $output->writeln('  post ' . $id . ' would get file ' . $fileId, OutputInterface::OUTPUT_PLAIN);
                }
                continue;
            }
            $outcome = $this->write($store, $id, $entry);
            if ($outcome === null) {
                $left[] = [$id, 'changed while the command ran'];
                continue;
            }
            if ($outcome === false) {
                ++$failed;
                continue;
            }
            // (by the post's id alone, as an upload marks a file)
            $marks->outcome($fileId, $id);
            ++$repaired;
        }

        $output->writeln(($dryRun ? 'Posts that would get their picture back: ' : 'Posts given their picture back: ') . $repaired);
        $this->listLeft($output, $left);
        if ($failed > 0) {
            $error->writeln('<error>' . $failed . ' posts could not be written and were left as they were. Run the command again.</error>');
        }

        return $failed > 0 ? Command::FAILURE : Command::SUCCESS;
    }

    /**
     * Every record of the collection that matches, a batch in memory at a time.
     *
     * @return \Generator<int, array<int|string, mixed>> the stored records of the collection, one at a time, in the order the store gives them
     */
    private function records(RecordStore $store, string $collection, Criteria $criteria): \Generator
    {
        $offset = 0;
        do {
            $batch = $store->find($collection, $criteria, self::BATCH, $offset);
            yield from $batch;
            // A row whose document cannot be read is not in the page, so the page is counted in rows asked for, and the walk ends on an empty page
            $offset += self::BATCH;
        } while ($batch !== []);
    }

    /**
     * The file as a picture a post may be given, or null: it is not in the store, belongs to a post already, is a thumbnail by its name, or is no picture by
     * its bytes (by the type it was stored with, where PHP cannot tell a type from bytes).
     *
     * @return array{type: string, length: int, name: string}|null the picture's mime type, size in bytes and file name; null when the file is not a picture to attach
     */
    private function picture(FileStore $files, string $fileId): ?array
    {
        $file = $files->find($fileId);
        if ($file === null) {
            return null;
        }
        foreach (['attached_entity_id', 'attached_entity'] as $mark) {
            if (is_string($file->metadata[$mark] ?? null) && $file->metadata[$mark] !== '') {
                return null;
            }
        }
        $name = is_string($file->metadata['filename'] ?? null) ? $file->metadata['filename'] : '';
        if (stripos($name, 'thumb') === 0) {
            return null;
        }
        $type = is_string($file->metadata['mime_type'] ?? null) ? $file->metadata['mime_type'] : '';
        if (class_exists(\finfo::class)) {
            $stream = $files->readStream($fileId);
            try {
                $head = (string) fread($stream, self::HEAD);
            } finally {
                fclose($stream);
            }
            $sniffed = $head === '' ? '' : (string) (new \finfo(FILEINFO_MIME_TYPE))->buffer($head);
            if (!str_starts_with($sniffed, 'image/')) {
                return null;
            }
            // A picture stored without its type (`application/octet-stream`) gets the type its bytes have
            $type = str_starts_with($type, 'image/') ? $type : $sniffed;
        } elseif (!str_starts_with($type, 'image/')) {
            return null;
        }

        return ['type' => $type, 'length' => $file->size, 'name' => $name];
    }

    /**
     * Gives the post its attachment, if it is still emptied, and checks it reads back. True when written; null when the post had changed since (nothing is
     * written); false when the store refused it or it did not read back.
     *
     * @param array{_id: string, mime-type: string, length: int, filename: string} $entry the attachment entry to store on the post, describing the picture's file
     */
    private function write(RecordStore $store, string $id, array $entry): ?bool
    {
        $current = $store->findById('entities', $id);
        if ($current === null || !EmptiedAttachments::isEmptied($current)) {
            return null;
        }
        $current['attachments'] = [$entry];
        // A record whose document has no `created` is saved with the time of the save: its column is put back as it was (as the MongoDB import's conversion does)
        $table = JsonRecordStore::tableName('entities');
        $connection = empty($current['created']) && $table !== null ? ($this->connection)() : null;
        $created = $connection !== null ? $connection->fetchOne('select created from ' . $table . ' where id = ?', [$id]) : false;
        if ($store->save('entities', $current) !== $id) {
            return false;
        }
        if ($connection !== null && $created !== false) {
            $connection->executeStatement('update ' . $table . ' set created = ? where id = ? and created <> ?', [(string) $created, $id, (string) $created]);
        }
        $stored = $store->findById('entities', $id);

        return $stored !== null && json_encode($stored['attachments'] ?? null) === json_encode([$entry]);
    }

    /**
     * Prints how many posts were left as they are, and the first few with the reason for each.
     *
     * @param list<array{0: string, 1: string}> $left the posts left alone, each as the post's id and the reason it was left
     */
    private function listLeft(OutputInterface $output, array $left): void
    {
        $output->writeln('Posts left as they are: ' . count($left));
        foreach (array_slice($left, 0, self::LISTED) as [$id, $reason]) {
            $output->writeln('  post ' . UnresolvedReferences::printable($id, 64) . ' ' . $reason, OutputInterface::OUTPUT_PLAIN);
        }
        if (count($left) > self::LISTED) {
            $output->writeln('  and ' . (count($left) - self::LISTED) . ' more');
        }
    }
}
