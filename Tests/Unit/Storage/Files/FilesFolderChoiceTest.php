<?php

declare(strict_types=1);

namespace Tests\Unit\Storage\Files;

use Idno\Storage\Files\FilesFolderChoice;
use Idno\Storage\Files\FileStoreException;
use League\Flysystem\Filesystem;
use League\Flysystem\FilesystemOperator;
use League\Flysystem\InMemory\InMemoryFilesystemAdapter;
use League\Flysystem\UnableToListContents;
use PHPUnit\Framework\TestCase;

final class FilesFolderChoiceTest extends TestCase
{
    private function files(string ...$paths): Filesystem
    {
        $filesystem = new Filesystem(new InMemoryFilesystemAdapter());
        foreach ($paths as $path) {
            $filesystem->write($path, 'x');
        }

        return $filesystem;
    }

    /** Catches: a moved site whose old folder is found only while the new host has no folder at all (a folder for the new host then hides every old file). */
    public function testAFolderThatHoldsFilesBeatsOneThatIsOnlyThere(): void
    {
        $filesystem = $this->files('old.example/a/b/c/d/one.file');
        $filesystem->createDirectory('new.example');

        $choice = (new FilesFolderChoice($filesystem))->choose(['new.example', 'old.example']);

        $this->assertSame('old.example', $choice->folder);
        $this->assertSame(FilesFolderChoice::HELD, $choice->kind);
    }

    /** Catches: the host of the address being chosen over the folder that holds the files when both hold some (the address's own is first). */
    public function testTheAddressOwnFolderComesFirstWhenItHoldsFiles(): void
    {
        $choice = (new FilesFolderChoice($this->files('new.example/x.file', 'old.example/y.file')))->choose(['new.example', 'old.example']);

        $this->assertSame('new.example', $choice->folder);
    }

    /** Catches: a site whose web server named its folder otherwise (a proxy's upstream name, a port) losing its files at an upgrade: the one folder with files is the site's. */
    public function testTheOnlyFolderWithFilesIsAdoptedWhenNoCandidateHoldsFiles(): void
    {
        $choice = (new FilesFolderChoice($this->files('example.com:8080/x.file')))->choose(['example.com']);

        $this->assertSame('example.com:8080', $choice->folder);
        $this->assertSame(FilesFolderChoice::ADOPTED, $choice->kind);
    }

    /** Catches: a guess between several unknown folders (the site would show one of two sets of files, silently). */
    public function testSeveralUnknownFoldersAreNotGuessed(): void
    {
        $choice = (new FilesFolderChoice($this->files('a.example/x.file', 'b.example/y.file')))->choose(['example.com']);

        $this->assertNull($choice->folder);
        $this->assertSame(FilesFolderChoice::AMBIGUOUS, $choice->kind);
        $this->assertSame(['a.example', 'b.example'], $choice->others);
    }

    /** Catches: a site with no files being given a folder that is not its address's. */
    public function testASiteWithNoFilesHasNoFolderYet(): void
    {
        $choice = (new FilesFolderChoice($this->files('.htaccess')))->choose(['example.com']);

        $this->assertNull($choice->folder);
        $this->assertSame(FilesFolderChoice::NONE, $choice->kind);
    }

    /** Catches: a lookup that fails (a storage outage) being answered "the address's folder", which an upload then creates, switching the site to an empty folder. */
    public function testAFailingLookupDecidesNothing(): void
    {
        $filesystem = $this->createMock(FilesystemOperator::class);
        $filesystem->method('listContents')->willThrowException(UnableToListContents::atLocation('', false, new \RuntimeException('outage')));

        $this->expectException(FileStoreException::class);
        (new FilesFolderChoice($filesystem))->choose(['example.com']);
    }
}
