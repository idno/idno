<?php

declare(strict_types=1);

namespace Tests\Unit\Console;

use Idno\Console\RepairPhotoAttachmentsCommand;
use Idno\Storage\Criteria;
use Idno\Storage\Files\FilesystemFactory;
use Idno\Storage\Files\FileStore;
use Idno\Storage\RecordStore;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * What the command that repairs photo posts does to the records and stored files of a site: which posts it fills with a picture, which it leaves alone, and that a second run changes nothing.
 */
final class RepairPhotoAttachmentsCommandTest extends TestCase
{
    private const PHOTO = 'IdnoPlugins\Photo\Photo';

    private string $directory = '';

    /** Makes a temporary directory for the file store. */
    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/idno-photo-repair-' . bin2hex(random_bytes(6)) . '/';
        mkdir($this->directory, 0700);
    }

    /** Deletes the files the test stored. */
    protected function tearDown(): void
    {
        foreach (glob($this->directory . 'example.test/*/*/*/*/*') ?: [] as $file) {
            unlink($file);
        }
        // (the folders of the fan-out are left to the temporary directory)
    }

    /**
     * Stores a file in the file store under an id, with its metadata.
     *
     * @param string $id the id the file is stored under
     * @param string $bytes the content of the file
     * @param array<string, mixed> $metadata what is kept about the file (name, MIME type and so on)
     */
    private function put(FileStore $files, string $id, string $bytes, array $metadata): void
    {
        $stream = fopen('php://memory', 'r+');
        fwrite($stream, $bytes);
        rewind($stream);
        $files->storeAs($id, $stream, $metadata);
        fclose($stream);
    }

    /**
     * A record store that holds the given records in memory, for the command to read and update.
     *
     * @param array<string, array<string, mixed>> $records the `entities` records, by id
     */
    private function recordStore(array $records): RecordStore
    {
        return new class ($records) implements RecordStore {
            /** @param array<string, array<string, mixed>> $records */
            public function __construct(public array $records)
            {
            }

            /** Stores the record by its id. */
            public function save(string $collection, array $record): string|false
            {
                $this->records[$record['_id']] = $record;

                return $record['_id'];
            }

            /** Reads a record of the `entities` collection by id; null for any other collection or an unknown id. */
            public function findById(string $collection, string $id): ?array
            {
                return $collection === 'entities' ? ($this->records[$id] ?? null) : null;
            }

            /** Always finds nothing; the test needs no lookup by UUID. */
            public function findByUuid(string $collection, string $uuid): ?array
            {
                return null;
            }

            /** Always finds nothing; the test needs no latest-record lookup. */
            public function findLatest(string $collection): ?array
            {
                return null;
            }

            /**
             * Returns the records of the `entities` collection that have the entity subtype the criteria ask for, a page at a time; nothing for other collections.
             */
            public function find(string $collection, Criteria $criteria, int $limit, int $offset): array
            {
                if ($collection !== 'entities') {
                    return [];
                }
                $subtype = $criteria->toLegacyArray()['entity_subtype'] ?? null;
                $matching = array_values(array_filter($this->records, static fn (array $record): bool => $subtype === null || ($record['entity_subtype'] ?? null) === $subtype));

                return array_slice($matching, $offset, $limit);
            }

            /** Always counts zero; the test needs no count. */
            public function count(string $collection, Criteria $criteria): int
            {
                return 0;
            }

            /** Always refuses; the test needs no deletion. */
            public function delete(string $collection, string $id): bool
            {
                return false;
            }

            /** Always refuses; the test needs no claim. */
            public function claim(string $collection, string $id): bool
            {
                return false;
            }

            /** Always refuses; the test needs no deletion. */
            public function deleteAll(string $collection): bool
            {
                return false;
            }
        };
    }

    // Catches: an old photo post of a site that came from MongoDB still showing no picture after the repair; a post given a file another record uses or a file
    // that is no picture; the picture left unmarked, so a members-only photo is served to anyone; a second run changing a post that was repaired.
    public function testAnEmptiedPhotoPostGetsThePictureUploadedBeforeItsThumbnailAndNothingElseChanges(): void
    {
        $jpeg = (string) base64_decode('/9j/4AAQSkZJRgABAQEASABIAAD/2wBDAP//////////////////////////////////////////////////////////////////////////////////////wgALCAABAAEBAREA/8QAFBABAAAAAAAAAAAAAAAAAAAAAP/aAAgBAQABPxA=', true);
        $picture = '580623e2bed7de835208c646';
        $thumbnail = '580623e2bed7de835208c648';
        $post = '580623e2bed7de835208c64c';
        // Made in the same second by the same process, nearer the thumbnail: one is a member's icon, one is not a picture
        $icon = '580623e2bed7de835208c647';
        $text = '580623e2bed7de835208c645';
        $lonely = '5219415cbed7deb5510aa755';

        $files = new FileStore(FilesystemFactory::fromConfig(['uploadpath' => $this->directory]), 'example.test');
        $this->put($files, $picture, $jpeg, ['filename' => 'igWwkaJQ.jpg', 'mime_type' => 'application/octet-stream']);
        $this->put($files, $thumbnail, $jpeg, ['filename' => 'thumb_400.jpg', 'mime_type' => 'image/jpeg', 'attached_entity_id' => $post]);
        $this->put($files, $icon, $jpeg, ['filename' => 'me.jpg', 'mime_type' => 'image/jpeg']);
        $this->put($files, $text, 'plain words, no picture', ['filename' => 'notes.jpg', 'mime_type' => 'image/jpeg']);

        $working = ['_id' => 'aaaaaaaaaaaaaaaaaaaaaaaa', 'entity_subtype' => self::PHOTO, 'attachments' => [['_id' => 'bbbbbbbbbbbbbbbbbbbbbbbb', 'url' => 'http://example.test/file/bbbbbbbbbbbbbbbbbbbbbbbb']]];
        $store = $this->recordStore([
            $post => ['_id' => $post, 'uuid' => 'http://example.test/2016/a-post', 'entity_subtype' => self::PHOTO, 'attachments' => [[]], 'thumbnail_medium_id' => $thumbnail, 'created' => 1476796849, 'updated' => 1490805297],
            $lonely => ['_id' => $lonely, 'entity_subtype' => self::PHOTO, 'attachments' => [[]], 'created' => 1377386844],
            $working['_id'] => $working,
            'cccccccccccccccccccccccc' => ['_id' => 'cccccccccccccccccccccccc', 'entity_subtype' => 'Idno\Entities\User', 'icon' => 'http://example.test/file/' . $icon . '/me.jpg', 'created' => 1],
        ]);
        $tester = new CommandTester(new RepairPhotoAttachmentsCommand(
            static fn (): RecordStore => $store,
            static fn (): FileStore => $files,
            static fn () => self::fail('a post that has its `created` needs no database'),
        ));

        self::assertSame(0, $tester->execute(['--dry-run' => true]));
        self::assertSame([[]], $store->findById('entities', $post)['attachments'], 'a dry run writes nothing');

        self::assertSame(0, $tester->execute([]), $tester->getDisplay());
        $repaired = $store->findById('entities', $post);
        self::assertSame([['_id' => $picture, 'mime-type' => 'image/jpeg', 'length' => strlen($jpeg), 'filename' => 'igWwkaJQ.jpg']], $repaired['attachments']);
        self::assertSame(1490805297, $repaired['updated'], 'the post is not made to look edited');
        self::assertSame($post, $files->find($picture)->metadata['attached_entity_id'], 'the picture answers to its post');
        self::assertSame([[]], $store->findById('entities', $lonely)['attachments'], 'a post with no picture near it is left');
        self::assertSame($working, $store->findById('entities', $working['_id']));
        self::assertArrayNotHasKey('attached_entity_id', $files->find($icon)->metadata);
        self::assertStringContainsString($lonely, $tester->getDisplay(), 'the post that was left is named');

        $before = $store->findById('entities', $post);
        self::assertSame(0, $tester->execute([]));
        self::assertSame($before, $store->findById('entities', $post), 'a second run changes nothing');
    }
}
