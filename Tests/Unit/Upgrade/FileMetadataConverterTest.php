<?php

declare(strict_types=1);

namespace Tests\Unit\Upgrade;

use Idno\Storage\Files\FilesystemFactory;
use Idno\Storage\Files\FileStore;
use Idno\Upgrade\References\FileMetadataConverter;
use PHPUnit\Framework\TestCase;

/** Converting the metadata of stored files: which post a file is given to, and when its record is written, left alone, or left to another post. */
final class FileMetadataConverterTest extends TestCase
{
    private string $directory = '';

    /** Makes a private temporary directory for the stored files. */
    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/idno-file-marks-' . bin2hex(random_bytes(6)) . '/';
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
     * Stores a file with the given metadata under the test directory and returns the store.
     *
     * @param array<string, mixed> $metadata The metadata saved with the file, such as `attached_entity`.
     */
    private function store(string $id, array $metadata): FileStore
    {
        $store = new FileStore(FilesystemFactory::fromConfig(['uploadpath' => $this->directory]), 'example.test');
        $stream = fopen('php://memory', 'r+');
        fwrite($stream, 'bytes');
        rewind($stream);
        $store->storeAs($id, $stream, $metadata);

        return $store;
    }

    // Catches: a file a development build marked for one post being given to another post that also attaches it (the one that attaches it first), against its own mark.
    public function testAFileBelongsToThePostItsOwnMarkNamesWhenThatPostExists(): void
    {
        $id = str_repeat('a', 32);
        $converter = new FileMetadataConverter($this->store($id, ['attached_entity' => 'https://example.test/view/second']));

        self::assertSame(FileMetadataConverter::ELSEWHERE, $converter->outcome($id, 'first-id', 'https://example.test/view/first', static fn (string $uuid): bool => $uuid === 'https://example.test/view/second'));
        self::assertSame(FileMetadataConverter::WRITTEN, $converter->outcome($id, 'first-id', 'https://example.test/view/first', static fn (string $uuid): bool => false), 'a mark that names no post does not hold the file back');
        self::assertSame(FileMetadataConverter::UNCHANGED, $converter->outcome($id, 'first-id', 'https://example.test/view/first', static fn (string $uuid): bool => true));
    }

    // Catches: an imported file (a MongoDB 1.x file names no post) that the reader and the way back to the old release cannot tell the post of: both marks are written, and an existing address is never replaced.
    public function testAFileThatNamesNoPostIsMarkedWithTheIdAndTheAddressAndAnAddressItHasStays(): void
    {
        $bare = str_repeat('b', 24);
        $named = str_repeat('c', 24);
        $store = $this->store($bare, ['mime_type' => 'image/png']);
        $this->store($named, ['attached_entity' => 'https://example.test/view/gone']);
        $converter = new FileMetadataConverter($store);

        self::assertSame(FileMetadataConverter::WRITTEN, $converter->outcome($bare, 'post-id', 'https://example.test/view/post', null, true));
        self::assertSame(['mime_type' => 'image/png', 'attached_entity_id' => 'post-id', 'attached_entity' => 'https://example.test/view/post'], $store->find($bare)?->metadata);
        self::assertSame(FileMetadataConverter::UNCHANGED, $converter->outcome($bare, 'post-id', 'https://example.test/view/post', null, true));
        self::assertSame(FileMetadataConverter::WRITTEN, $converter->outcome($named, 'post-id', 'https://example.test/view/post', static fn (string $uuid): bool => false, true));
        self::assertSame(['attached_entity' => 'https://example.test/view/gone', 'attached_entity_id' => 'post-id'], $store->find($named)?->metadata);
    }
}
