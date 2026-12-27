<?php

declare(strict_types=1);

namespace Tests\Unit\Storage\Files;

use Idno\Storage\Files\FilesFolderChoice;
use Idno\Storage\Files\FileStore;
use Idno\Storage\Files\FileStoreException;
use League\Flysystem\Filesystem;
use League\Flysystem\FilesystemOperator;
use League\Flysystem\InMemory\InMemoryFilesystemAdapter;
use League\Flysystem\UnableToListContents;
use PHPUnit\Framework\TestCase;

/** How the file store picks the folder of the upload directory that holds the site's files: the address's own folder, a folder that holds files, one adopted by a proof, or none, and what is said of a split site. */
final class FilesFolderChoiceTest extends TestCase
{
    private const ID = '0123456789abcdef0123456789abcdef';

    private const OTHER = 'fedcba9876543210fedcba9876543210';

    /** An in-memory file system with a file at each path given. */
    private function filesystem(string ...$paths): Filesystem
    {
        $filesystem = new Filesystem(new InMemoryFilesystemAdapter());
        foreach ($paths as $path) {
            $filesystem->write($path, 'x');
        }

        return $filesystem;
    }

    /** The path of a file with the id in the folder. */
    private function file(string $folder, string $id = self::ID): string
    {
        return (string) FileStore::pathIn($folder, $id);
    }

    /**
     * The proofs the choice may ask for.
     *
     * @param list<string> $ids The ids of files the site attaches, which the closure returns.
     */
    private static function proofs(array $ids): \Closure
    {
        return static fn (): array => $ids;
    }

    /** Catches: a moved site whose old folder is found only while the new host has no folder at all (a folder for the new host then hides every old file). */
    public function testAFolderThatHoldsFilesBeatsOneThatIsOnlyThere(): void
    {
        $filesystem = $this->filesystem($this->file('old.example'));
        $filesystem->createDirectory('new.example');

        $result = (new FilesFolderChoice($filesystem))->choose(['new.example', 'old.example'], true, self::proofs([]));

        $this->assertSame('old.example', $result->folder);
        $this->assertSame(FilesFolderChoice::HELD, $result->kind);
    }

    /** Catches: a site that has been split by an earlier move not saying which of its folders it uses (the address's own comes first). */
    public function testTheFirstOfSeveralFoldersOfTheSiteIsUsedAndTheOthersNamed(): void
    {
        $result = (new FilesFolderChoice($this->filesystem($this->file('new.example'), $this->file('old.example', self::OTHER))))
            ->choose(['new.example', 'old.example'], true, self::proofs([]));

        $this->assertSame('new.example', $result->folder);
        $this->assertSame(['old.example'], $result->others);
    }

    /** Catches: a site whose web server named its folder otherwise (a proxy's upstream name, a port) losing its files at an upgrade: the folder that holds a file its posts attach is the site's. */
    public function testTheOnlyFolderHoldingAFileTheSiteAttachesIsAdopted(): void
    {
        $result = (new FilesFolderChoice($this->filesystem($this->file('example.com:8080'))))->choose(['example.com'], false, self::proofs([self::ID]));

        $this->assertSame('example.com:8080', $result->folder);
        $this->assertSame(FilesFolderChoice::ADOPTED, $result->kind);
    }

    /** Catches: a new site on an upload directory it shares adopting another site's folder, and then serving and writing into that site's files. */
    public function testAFolderThatHoldsNoFileOfTheSiteIsNeverAdopted(): void
    {
        $filesystem = $this->filesystem($this->file('other.example', self::OTHER));

        $this->assertSame(FilesFolderChoice::NONE, (new FilesFolderChoice($filesystem))->choose(['example.com'], false, self::proofs([]))->kind, 'a site with no files of its own');
        $result = (new FilesFolderChoice($filesystem))->choose(['example.com'], false, self::proofs([self::ID]));
        $this->assertNull($result->folder, 'a site whose file is in no folder');
        $this->assertSame(FilesFolderChoice::NONE, $result->kind);
    }

    /** Catches: a guess between two unknown folders that each hold a file of the site. */
    public function testSeveralFoldersHoldingTheSitesFilesAreNotGuessed(): void
    {
        $result = (new FilesFolderChoice($this->filesystem($this->file('a.example'), $this->file('b.example'))))->choose(['example.com'], false, self::proofs([self::ID]));

        $this->assertNull($result->folder);
        $this->assertSame(FilesFolderChoice::AMBIGUOUS, $result->kind);
        $this->assertSame(['a.example', 'b.example'], $result->others);
    }

    /** Catches: a site that has no files being made to list its upload directory (a store that allows no listing) on every request. */
    public function testNothingIsListedForASiteWithNoFilesToFind(): void
    {
        $filesystem = $this->createMock(FilesystemOperator::class);
        $filesystem->expects($this->never())->method('listContents');
        $filesystem->expects($this->never())->method('fileExists');

        $this->assertSame(FilesFolderChoice::NONE, (new FilesFolderChoice($filesystem))->choose(['example.com'], false, self::proofs([]))->kind);
    }

    /** Catches: a site whose files are in its own folder listing the whole upload directory to learn it. */
    public function testTheAddressOwnFolderIsFoundWithoutListingTheDirectory(): void
    {
        $inner = $this->filesystem($this->file('example.com'));
        $filesystem = $this->createMock(FilesystemOperator::class);
        $filesystem->expects($this->never())->method('listContents');
        $filesystem->method('fileExists')->willReturnCallback(fn (string $path): bool => $inner->fileExists($path));

        $this->assertSame('example.com', (new FilesFolderChoice($filesystem))->choose(['example.com'], false, self::proofs([self::ID]))->folder);
    }

    /** Catches: a lookup that fails (a storage outage) being answered "the address's folder", which an upload then creates, switching the site to an empty folder. */
    public function testAFailingLookupDecidesNothing(): void
    {
        $filesystem = $this->createMock(FilesystemOperator::class);
        $filesystem->method('fileExists')->willReturn(false);
        $filesystem->method('listContents')->willThrowException(UnableToListContents::atLocation('', false, new \RuntimeException('outage')));

        $this->expectException(FileStoreException::class);
        (new FilesFolderChoice($filesystem))->choose(['example.com'], false, self::proofs([self::ID]));
    }

    /** Catches: a site that has files in its address's folder AND in another one being served from one with nothing to say about the other. */
    public function testAFileOfTheSiteInAnotherFolderAsWellIsReportedAsASplit(): void
    {
        $filesystem = $this->filesystem($this->file('example.com'), $this->file('proxy-upstream', self::OTHER));

        $result = (new FilesFolderChoice($filesystem))->choose(['example.com'], false, self::proofs([self::ID, self::OTHER]));

        $this->assertSame('example.com', $result->folder);
        $this->assertSame(['proxy-upstream'], $result->others);
    }

    /** Catches: a site whose files are all in its address's folder listing the whole upload directory to be sure. */
    public function testNothingIsListedWhenEveryFileIsInTheAddressOwnFolder(): void
    {
        $inner = $this->filesystem($this->file('example.com'), $this->file('example.com', self::OTHER));
        $filesystem = $this->createMock(FilesystemOperator::class);
        $filesystem->expects($this->never())->method('listContents');
        $filesystem->method('fileExists')->willReturnCallback(fn (string $path): bool => $inner->fileExists($path));

        $this->assertSame([], (new FilesFolderChoice($filesystem))->choose(['example.com'], false, self::proofs([self::ID, self::OTHER]))->others);
    }

    /** Catches: a site on a directory with hundreds of folders making hundreds of checks for every request until it has stored an answer. */
    public function testMoreUnknownFoldersThanTheBoundAreNotChecked(): void
    {
        $paths = [];
        for ($i = 0; $i <= FilesFolderChoice::MOST_FOLDERS; $i++) {
            $paths[] = $this->file('folder' . $i, self::OTHER);
        }
        $paths[] = $this->file('folder-with-the-file');

        $result = (new FilesFolderChoice($this->filesystem(...$paths)))->choose(['example.com'], false, self::proofs([self::ID]));

        $this->assertSame(FilesFolderChoice::AMBIGUOUS, $result->kind);
        $this->assertNull($result->folder);
    }

    /** Catches: a site whose own folder is right, on an upload directory shared with many others, being refused uploads because one file its records name is missing from disk. */
    public function testTheAddressOwnFolderIsHeldWhateverElseIsInTheUploadDirectory(): void
    {
        $paths = [$this->file('example.com')];
        for ($i = 0; $i <= FilesFolderChoice::MOST_FOLDERS; $i++) {
            $paths[] = $this->file('folder' . $i, self::OTHER);
        }

        $result = (new FilesFolderChoice($this->filesystem(...$paths)))->choose(['example.com'], false, self::proofs([self::ID, 'abababababababababababababababab']));

        $this->assertSame(FilesFolderChoice::HELD, $result->kind);
        $this->assertSame('example.com', $result->folder);
    }

    /** Catches: a site whose own folder is right being refused uploads because the upload directory cannot be listed to look for a split. */
    public function testTheAddressOwnFolderIsHeldWhenTheDirectoryCannotBeListed(): void
    {
        $inner = $this->filesystem($this->file('example.com'));
        $filesystem = $this->createMock(FilesystemOperator::class);
        $filesystem->method('fileExists')->willReturnCallback(fn (string $path): bool => $inner->fileExists($path));
        $filesystem->method('listContents')->willThrowException(UnableToListContents::atLocation('', false, new \RuntimeException('outage')));

        $result = (new FilesFolderChoice($filesystem))->choose(['example.com'], false, self::proofs([self::ID, self::OTHER]));

        $this->assertSame(FilesFolderChoice::HELD, $result->kind);
    }
}
