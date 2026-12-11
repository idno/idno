<?php

declare(strict_types=1);

namespace Tests\Unit\Upgrade;

use Idno\Storage\Files\FilesystemFactory;
use Idno\Storage\Files\FileStore;
use Idno\Upgrade\References\FileMetadataConverter;
use PHPUnit\Framework\TestCase;

final class FileMetadataConverterTest extends TestCase
{
    private string $directory = '';

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/idno-file-marks-' . bin2hex(random_bytes(6)) . '/';
        mkdir($this->directory, 0700);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->directory . 'example.test/*/*/*/*/*') ?: [] as $file) {
            unlink($file);
        }
        // (the folders of the fan-out are left to the temporary directory)
    }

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
}
