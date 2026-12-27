<?php

declare(strict_types=1);

namespace Tests\Unit\Storage\Files;

use Idno\Storage\Files\FilesMover;
use Idno\Storage\Files\FilesMoveResult;
use Idno\Storage\Files\FilesystemFactory;
use Idno\Storage\Files\FileStore;
use League\Flysystem\FilesystemOperator;
use League\Flysystem\Local\LocalFilesystemAdapter;
use League\Flysystem\UnableToListContents;
use PHPUnit\Framework\TestCase;

/**
 * Moving a site's files to another store: what a site owner would notice afterwards (a file missing, a byte changed, a second run that copies it all
 * again, a source file gone though its copy was bad). Directories on disk and the in-memory object service stand for the two stores.
 */
final class FilesMoverTest extends TestCase
{
    private const FOLDER = 'example.com';

    /** @var list<string> */
    private array $directories = [];

    /** Removes the temporary directories the test made. */
    protected function tearDown(): void
    {
        foreach ($this->directories as $directory) {
            if (is_dir($directory)) {
                $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
                foreach ($it as $file) {
                    $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
                }
                rmdir($directory);
            }
        }
    }

    /** Makes a new temporary directory that is removed after the test. */
    private function directory(): string
    {
        $directory = sys_get_temp_dir() . '/idno-files-move-' . bin2hex(random_bytes(6));
        mkdir($directory);

        return $this->directories[] = $directory;
    }

    /** A store on a new temporary directory whose reads, writes, listings and deletes the given callbacks can watch or break. */
    private function disk(?\Closure $onWrite = null, ?\Closure $onRead = null, ?\Closure $onList = null, ?\Closure $onDelete = null): TamperedFilesystem
    {
        return new TamperedFilesystem(new LocalFilesystemAdapter($this->directory()), $onWrite, $onRead, $onList, $onDelete);
    }

    /** The 32-character id of the nth test file. */
    private static function id(int $n): string
    {
        return substr(md5('file' . $n), 0, 32);
    }

    /**
     * Stores a file as the site does (bytes, then metadata) and returns its id.
     */
    private function store(FilesystemOperator $filesystem, int $n, string $bytes, string $folder = self::FOLDER): string
    {
        $id = self::id($n);
        (new FileStore($filesystem, $folder))->storeAs($id, TamperedFilesystem::stream($bytes), ['filename' => 'f' . $n . '.bin', 'mime_type' => 'application/octet-stream', 'access' => 'PUBLIC']);

        return $id;
    }

    /**
     * Reads every file of a store.
     *
     * @return array<string, string> the paths of the objects of a filesystem and their bytes
     */
    private function contents(FilesystemOperator $filesystem): array
    {
        $found = [];
        foreach ($filesystem->listContents('', true) as $item) {
            if ($item->isFile()) {
                $found[$item->path()] = $filesystem->read($item->path());
            }
        }
        ksort($found);

        return $found;
    }

    /** The path of a stored file's bytes (by extension) below its folder, as the file store lays it out. */
    private static function path(string $id, string $extension, string $folder = self::FOLDER): string
    {
        return $folder . '/' . $id[0] . '/' . $id[1] . '/' . $id[2] . '/' . $id[3] . '/' . $id . '.' . $extension;
    }

    /** Moves the files of the site's folder from one store to the other, with the dry-run and delete options, and returns what was done. */
    private function move(FilesystemOperator $from, FilesystemOperator $to, bool $dryRun = false, bool $delete = false): FilesMoveResult
    {
        return (new FilesMover($from, $to, self::FOLDER, $dryRun, $delete))->run();
    }

    public function testEveryFileOfTheFolderArrivesByteForByteAndAnotherSitesFolderIsLeftAlone(): void
    {
        $from = $this->disk();
        $to   = $this->disk();
        $this->store($from, 1, "first \0 bytes");
        $this->store($from, 2, str_repeat('x', 300000));
        $this->store($from, 3, '');
        $this->store($from, 4, 'someone else', 'other.org');

        $result = $this->move($from, $to);

        $this->assertTrue($result->ok());
        $this->assertSame(3, $result->pairs);
        $wanted = array_filter($this->contents($from), static fn (string $path): bool => str_starts_with($path, self::FOLDER . '/'), ARRAY_FILTER_USE_KEY);
        $this->assertCount(6, $wanted);
        $this->assertSame($wanted, $this->contents($to), 'both objects of every file, with the same paths and bytes, and nothing of the other site');
        $this->assertCount(8, $this->contents($from), 'the source is as it was');
    }

    public function testAFileComesOutOfTheNewStoreAsTheSiteWouldRead(): void
    {
        $from = $this->disk();
        $to   = $this->disk();
        $id   = $this->store($from, 1, 'the picture');

        $this->move($from, $to);

        $file = (new FileStore($to, self::FOLDER))->find($id);
        $this->assertNotNull($file);
        $this->assertSame('f1.bin', $file->metadata['filename']);
        $this->assertSame(strlen('the picture'), $file->size);
    }

    public function testObjectsThatAreNotAWholeFileAreCopiedAndNamedButNeverRemoved(): void
    {
        $from = $this->disk();
        $to   = $this->disk();
        $whole = $this->store($from, 1, 'whole');
        $bytesOnly = self::id(2);
        $from->write(self::path($bytesOnly, 'file'), 'bytes with no metadata');
        $metadataOnly = self::id(3);
        $from->write(self::path($metadataOnly, 'data'), '{"filename":"x"}');
        $from->write(self::FOLDER . '/notes.txt', 'a stray file');
        $from->write(self::FOLDER . '/a/b/c/d/' . self::id(4) . '.file', 'in a folder that is not its own');

        $result = $this->move($from, $to, delete: true);

        $this->assertTrue($result->ok());
        $this->assertSame(1, $result->pairs);
        $this->assertSame(1, $result->orphanFiles);
        $this->assertSame(1, $result->orphanData);
        $this->assertSame(2, $result->others);
        $this->assertSame(1, $result->deleted);
        $this->assertSame([self::path($bytesOnly, 'file')], $result->names('bytes with no metadata'));
        $this->assertCount(6, $this->contents($to), 'every object that was in the folder is on the target');
        $this->assertFalse($from->fileExists(self::path($whole, 'file')));
        $this->assertFalse($from->fileExists(self::path($whole, 'data')));
        $this->assertTrue($from->fileExists(self::path($bytesOnly, 'file')), 'bytes that may be an upload under way are never removed');
        $this->assertTrue($from->fileExists(self::path($metadataOnly, 'data')));
        $this->assertTrue($from->fileExists(self::FOLDER . '/notes.txt'));
    }

    public function testASecondRunCopiesNothingAgain(): void
    {
        $from = $this->disk();
        $to   = $this->disk();
        foreach ([1, 2, 3] as $n) {
            $this->store($from, $n, 'file number ' . $n);
        }
        $first = $this->move($from, $to);
        $this->assertSame(6, $first->copied);
        $written = count($to->writes);

        $second = $this->move($from, $to);

        $this->assertTrue($second->ok());
        $this->assertSame(0, $second->copied);
        $this->assertSame(6, $second->alreadyThere);
        $this->assertCount($written, $to->writes, 'nothing was written the second time');
    }

    public function testAnInterruptedMoveContinuesAndReplacesTheHalfWrittenObject(): void
    {
        $from = $this->disk();
        $to   = $this->disk();
        $one = $this->store($from, 1, str_repeat('one ', 1000));
        $two = $this->store($from, 2, str_repeat('two ', 1000));
        // The first run was killed: file one is whole, file two has half its bytes and no metadata
        $to->write(self::path($one, 'file'), str_repeat('one ', 1000));
        $to->write(self::path($one, 'data'), $from->read(self::path($one, 'data')));
        $to->write(self::path($two, 'file'), str_repeat('two ', 500));

        $result = $this->move($from, $to);

        $this->assertTrue($result->ok());
        $this->assertSame(2, $result->alreadyThere);
        $this->assertSame(2, $result->copied);
        $this->assertSame(1, $result->replaced);
        $this->assertSame($this->contents($from), $this->contents($to));
    }

    public function testNothingIsRemovedFromTheSourceUnlessAsked(): void
    {
        $from = $this->disk();
        $to   = $this->disk();
        $this->store($from, 1, 'kept');

        $result = $this->move($from, $to);

        $this->assertSame(0, $result->deleted);
        $this->assertSame([], $from->deletes);
        $this->assertCount(2, $this->contents($from));
    }

    public function testASourceFileIsRemovedOnlyAfterBothObjectsAreOnTheTargetAndItsMetadataGoesFirst(): void
    {
        $from = $this->disk();
        $to   = $this->disk();
        $id   = $this->store($from, 1, 'moved');

        $result = $this->move($from, $to, delete: true);

        $this->assertTrue($result->ok());
        $this->assertSame(1, $result->deleted);
        $this->assertSame([self::path($id, 'data'), self::path($id, 'file')], $from->deletes, 'the metadata first, so a half removed file is a file that is not there, never bytes with no metadata');
        $this->assertSame([], $this->contents($from));
        $this->assertCount(2, $this->contents($to));
    }

    // Catches: a move from a local disk with --delete-source reporting files it moved as "metadata with no bytes" and as vanished, because the disk lists
    // a directory in any order and a file's metadata can be listed after its pair was moved and removed
    public function testTheOrderOfTheListingDoesNotMakeMovedFilesLookLikeOrphans(): void
    {
        $from = $this->disk();
        $to   = $this->disk();
        foreach ([1, 2, 3] as $n) {
            $this->store($from, $n, 'bytes ' . $n);
        }
        $from->order = static function (array $items): array {
            usort($items, static fn ($a, $b): int => [dirname($a->path()), substr($a->path(), -4) === 'file' ? 0 : 1] <=> [dirname($b->path()), substr($b->path(), -4) === 'file' ? 0 : 1]);

            return $items;
        };

        $result = $this->move($from, $to, delete: true);

        $this->assertTrue($result->ok());
        $this->assertSame(3, $result->pairsDone);
        $this->assertSame(3, $result->deleted);
        $this->assertSame(0, $result->orphanData);
        $this->assertSame(0, $result->vanished);
        $this->assertSame([], $this->contents($from));
        $this->assertCount(6, $this->contents($to));
    }

    public function testACopyThatDoesNotMatchIsRemovedFromTheTargetAndTheSourceKept(): void
    {
        $from = $this->disk();
        // Same length, other bytes: only reading the copy back tells
        $to   = $this->disk(static fn (string $path, $stream) => str_ends_with($path, '.file') ? TamperedFilesystem::stream(str_repeat('X', strlen((string) stream_get_contents($stream)))) : null);
        $id   = $this->store($from, 1, 'the real bytes');
        $other = $this->store($from, 2, 'the real bytes of another');

        $result = $this->move($from, $to, delete: true);

        $this->assertFalse($result->ok(), 'the run says it did not go well');
        $this->assertSame(2, $result->mismatched);
        $this->assertSame(0, $result->deleted);
        $this->assertSame([], $from->deletes);
        $this->assertTrue($from->fileExists(self::path($id, 'file')));
        $this->assertTrue($from->fileExists(self::path($other, 'data')));
        $this->assertSame([], $this->contents($to), 'the bad copy is removed, and the metadata was never written for bytes that were wrong');
    }

    public function testAFileThatChangedWhileItWasBeingMovedIsNotRemovedFromTheSource(): void
    {
        $id = null;
        $from = $this->disk(null, function (string $path, int $read, TamperedFilesystem $self) use (&$id) {
            // The site renames the file just after its metadata was read for the check: what was copied is the old metadata
            if ($id !== null && $path === self::path($id, 'data') && $read === 2) {
                $old = $self->read($path);
                $self->write($path, '{"filename":"renamed.bin","edited":true}');

                return TamperedFilesystem::stream($old);
            }

            return null;
        });
        $to = $this->disk();
        $id = $this->store($from, 1, 'bytes');

        $result = $this->move($from, $to, delete: true);

        $this->assertSame(0, $result->deleted);
        $this->assertSame(1, $result->keptChanged);
        $this->assertTrue($from->fileExists(self::path($id, 'file')));
        $this->assertTrue($from->fileExists(self::path($id, 'data')));
    }

    public function testADryRunWritesAndRemovesNothingAndSaysWhatWouldBeCopied(): void
    {
        $from = $this->disk();
        $to   = $this->disk();
        $this->store($from, 1, str_repeat('a', 1000));
        $this->store($from, 2, str_repeat('b', 2000));
        // One of the objects is on the target already
        $to->write(self::path(self::id(1), 'file'), str_repeat('a', 1000));
        $to->writes = [];

        $result = $this->move($from, $to, dryRun: true, delete: true);

        $this->assertTrue($result->ok());
        $this->assertSame(1, $result->alreadyThere);
        $this->assertSame(3, $result->wouldCopy);
        $this->assertGreaterThanOrEqual(2000 + 1, $result->bytesToCopy);
        $this->assertSame(0, $result->copied);
        $this->assertSame([], $to->writes);
        $this->assertSame([], $from->deletes);
        $this->assertCount(1, $this->contents($to));
    }

    public function testAFileTheSiteRemovesWhileTheMoveRunsIsLeftOutNotReportedAsAFailure(): void
    {
        $id = null;
        $from = $this->disk(null, function (string $path, int $read, TamperedFilesystem $self) use (&$id): ?bool {
            // The listing has the file; by the time it is read the site has deleted it
            if ($id !== null && $path === self::path($id, 'file') && $read === 1) {
                $self->delete(self::path($id, 'file'));
                $self->delete(self::path($id, 'data'));
            }

            return null;
        });
        $to = $this->disk();
        $id = $this->store($from, 1, 'bytes');

        $result = $this->move($from, $to);

        $this->assertTrue($result->ok());
        $this->assertSame(1, $result->vanished);
        $this->assertSame([], $this->contents($to));
    }

    public function testAStoreThatFailsEveryObjectStopsTheMoveInsteadOfTryingThemAll(): void
    {
        $from = $this->disk();
        $to   = $this->disk(static function (string $path, $stream): void {
            throw new \RuntimeException('disk full');
        });
        foreach (range(1, 20) as $n) {
            $this->store($from, $n, 'file ' . $n);
        }

        $result = $this->move($from, $to);

        $this->assertFalse($result->ok());
        $this->assertTrue($result->aborted);
        $this->assertSame(FilesMover::MOST_FAILURES_IN_A_ROW, $result->failed);
        $this->assertSame([], $from->deletes);
    }

    public function testASourceThatCannotBeListedIsReportedAndNothingIsRemoved(): void
    {
        $listed = false;
        $from = $this->disk(null, null, static function () use (&$listed): void {
            if ($listed) {
                throw UnableToListContents::atLocation('example.com', true, new \RuntimeException('connection refused'));
            }
        });
        $this->store($from, 1, 'bytes');
        $listed = true;
        $to = $this->disk();

        $result = $this->move($from, $to, delete: true);

        $this->assertFalse($result->ok());
        $this->assertNotNull($result->listingFailed);
        $this->assertSame([], $from->deletes);
        $this->assertSame([], $this->contents($to));
    }

    public function testFilesGoToObjectStorageAndComeBackUnchanged(): void
    {
        $fake = new FakeS3();
        $fake->pageSize = 3;
        $bucket = FilesystemFactory::fromConfig(['uploadpath' => 's3://' . FakeS3::BUCKET . '/up/', 'aws_region' => 'us-east-1', 'aws_endpoint' => 'http://s3.test', 'aws_path_style' => '1', 'aws_key' => 'k', 'aws_secret' => 's'], $fake->client());
        $from = $this->disk();
        $back = $this->disk();
        foreach (range(1, 4) as $n) {
            $this->store($from, $n, random_bytes(1000 * $n) . "\0");
        }

        $there = $this->move($from, $bucket);
        $again = $this->move($bucket, $back);

        $this->assertTrue($there->ok());
        $this->assertTrue($again->ok());
        $this->assertSame(8, $again->objects, 'the listing of the service goes on through its pages');
        $this->assertSame($this->contents($from), $this->contents($back));
        $puts = array_values(array_filter($fake->lines(), static fn (string $line): bool => str_starts_with($line, 'PUT ')));
        $this->assertCount(8, $puts);
        for ($i = 0; $i < 8; $i += 2) {
            $this->assertStringEndsWith('.file', $puts[$i], 'the bytes first');
            $this->assertStringEndsWith('.data', $puts[$i + 1], 'the metadata last: the target never shows a file that is not whole');
            $this->assertStringStartsWith('PUT up/example.com/', $puts[$i]);
        }
        $this->assertSame(8, $this->move($from, $bucket)->alreadyThere);
    }

    public function testAnObjectStorageSourceIsRemovedFromOnlyAfterTheCopyIsVerified(): void
    {
        $fake = new FakeS3();
        $bucket = FilesystemFactory::fromConfig(['uploadpath' => 's3://' . FakeS3::BUCKET . '/up/', 'aws_region' => 'us-east-1', 'aws_endpoint' => 'http://s3.test', 'aws_path_style' => '1', 'aws_key' => 'k', 'aws_secret' => 's'], $fake->client());
        $this->store($bucket, 1, 'in the bucket');
        $to = $this->disk(static fn (string $path, $stream) => str_ends_with($path, '.file') ? TamperedFilesystem::stream('flipped') : null);

        $result = $this->move($bucket, $to, delete: true);

        $this->assertFalse($result->ok());
        $this->assertSame([], array_filter($fake->lines(), static fn (string $line): bool => str_starts_with($line, 'DELETE ')), 'the source in the bucket was not touched');
        $this->assertCount(2, $fake->objects);
    }

    public function testALargeFileIsCopiedWithoutHoldingItInMemory(): void
    {
        $root = $this->directory();
        $from = new TamperedFilesystem(new LocalFilesystemAdapter($root));
        $to   = $this->disk();
        $id   = self::id(1);
        $size = 40 * 1024 * 1024;
        mkdir(dirname($root . '/' . self::path($id, 'file')), 0777, true);
        $handle = fopen($root . '/' . self::path($id, 'file'), 'wb');
        for ($written = 0; $written < $size; $written += 1048576) {
            fwrite($handle, str_repeat(chr(65 + intdiv($written, 1048576) % 26), 1048576));
        }
        fclose($handle);
        $from->write(self::path($id, 'data'), '{}');
        memory_reset_peak_usage();
        $before = memory_get_peak_usage();

        $result = $this->move($from, $to);

        $this->assertTrue($result->ok());
        $this->assertSame($size, $to->fileSize(self::path($id, 'file')));
        $this->assertLessThan(12 * 1024 * 1024, memory_get_peak_usage() - $before, 'a 40 MB file did not pass through memory');
    }
    public function testAnObjectOfTheSameSizeButOtherBytesOnTheTargetIsReplacedNotSkipped(): void
    {
        $from = $this->disk();
        $to   = $this->disk();
        $id   = $this->store($from, 1, 'the real bytes');
        $to->write(self::path($id, 'file'), 'XXXXXXXXXXXXXX');
        $to->write(self::path($id, 'data'), $from->read(self::path($id, 'data')));

        $result = $this->move($from, $to);

        $this->assertTrue($result->ok());
        $this->assertSame(1, $result->replaced);
        $this->assertSame($this->contents($from), $this->contents($to), 'the target holds the source\'s bytes, not what happened to be there');
    }

    public function testASourceFileIsRemovedOnlyAfterTheOtherBytesOnTheTargetAreReplacedAndVerified(): void
    {
        $from = $this->disk();
        $to   = $this->disk();
        $id   = $this->store($from, 1, 'the real bytes');
        $to->write(self::path($id, 'file'), 'XXXXXXXXXXXXXX');
        $to->write(self::path($id, 'data'), $from->read(self::path($id, 'data')));
        $kept = $this->contents($from);

        $result = $this->move($from, $to, delete: true);

        $this->assertTrue($result->ok());
        $this->assertSame(1, $result->deleted);
        $this->assertSame('the real bytes', $to->read(self::path($id, 'file')), 'what the source had is what the target has when the source goes');
        $this->assertSame($kept, $this->contents($to));
        $this->assertSame([], $this->contents($from));
    }

    public function testASourceFileIsKeptWhenTheReplacementOfOtherBytesDoesNotVerify(): void
    {
        $from = $this->disk();
        $to   = $this->disk(static fn (string $path, $stream) => str_ends_with($path, '.file') ? TamperedFilesystem::stream('YYYYYYYYYYYYYY') : null);
        $id   = $this->store($from, 1, 'the real bytes');
        $to->write(self::path($id, 'file'), 'XXXXXXXXXXXXXX');
        $to->write(self::path($id, 'data'), $from->read(self::path($id, 'data')));

        $result = $this->move($from, $to, delete: true);

        $this->assertFalse($result->ok());
        $this->assertSame(0, $result->deleted);
        $this->assertSame([], $from->deletes);
        $this->assertTrue($from->fileExists(self::path($id, 'file')));
    }

    public function testDeletingAfterAResumedRunRemovesTheFilesThatWereAlreadyThere(): void
    {
        $from = $this->disk();
        $to   = $this->disk();
        foreach ([1, 2, 3] as $n) {
            $this->store($from, $n, 'file number ' . $n);
        }
        $kept = $this->contents($from);
        $this->move($from, $to);

        $result = $this->move($from, $to, delete: true);

        $this->assertTrue($result->ok());
        $this->assertSame(6, $result->alreadyThere);
        $this->assertSame(3, $result->deleted);
        $this->assertSame([], $this->contents($from));
        $this->assertSame($kept, $this->contents($to), 'everything that left the source is on the target');
    }

    public function testAStrandedFileWhoseMetadataWasRemovedIsFinishedByTheNextRunNotLeftForever(): void
    {
        $failing = true;
        $from = $this->disk(null, null, null, static function (string $path) use (&$failing): void {
            if ($failing && str_ends_with($path, '.file')) {
                throw new \RuntimeException('permission denied');
            }
        });
        $to = $this->disk();
        $id = $this->store($from, 1, 'bytes');

        $first = $this->move($from, $to, delete: true);

        $this->assertFalse($first->ok(), 'the half removal is a failure');
        $this->assertSame(1, $first->deleteFailed);
        $this->assertFalse($from->fileExists(self::path($id, 'data')));
        $this->assertTrue($from->fileExists(self::path($id, 'file')), 'the bytes without metadata are all that is left of it');

        $failing = false;
        $second  = $this->move($from, $to, delete: true);

        $this->assertTrue($second->ok());
        $this->assertSame([], $this->contents($from), 'the stranded bytes are removed, the file having been verified on the target');
        $this->assertCount(2, $this->contents($to));
    }

    public function testStrandedBytesAreKeptWhenTheTargetDoesNotHoldTheWholeFile(): void
    {
        $from = $this->disk();
        $to   = $this->disk();
        $id   = self::id(1);
        $from->write(self::path($id, 'file'), 'an upload under way');

        $result = $this->move($from, $to, delete: true);

        $this->assertSame(1, $result->orphanFiles);
        $this->assertTrue($from->fileExists(self::path($id, 'file')), 'bytes with no metadata anywhere are never removed');
    }

    public function testAFileWhoseBytesChangedDuringTheMoveIsKeptAndTheRunIsNotASuccess(): void
    {
        $id   = null;
        $from = $this->disk(null, function (string $path, int $read, TamperedFilesystem $self) use (&$id) {
            // After the bytes were read for the check, the site replaces them with a longer file
            if ($id !== null && $path === self::path($id, 'file') && $read === 2) {
                $old = $self->read($path);
                $self->write($path, $old . ' and more');

                return TamperedFilesystem::stream($old);
            }

            return null;
        });
        $to = $this->disk();
        $id = $this->store($from, 1, 'the first version');

        $result = $this->move($from, $to, delete: true);

        $this->assertSame(0, $result->deleted);
        $this->assertSame(1, $result->keptChanged);
        $this->assertFalse($result->ok(), 'a file that still has to be moved is not a clean run');
        $this->assertSame('the first version and more', $from->read(self::path($id, 'file')));
    }

    public function testARunThatLooksAtNoObjectIsNotASuccess(): void
    {
        $result = $this->move($this->disk(), $this->disk());

        $this->assertSame(0, $result->objects);
        $this->assertFalse($result->ok(), 'a folder that holds nothing may be the wrong folder');
    }

    public function testASecondNameForTheSameStoreNeverLeadsToTheOnlyCopyBeingRemoved(): void
    {
        $root  = $this->directory();
        $from  = new TamperedFilesystem(new LocalFilesystemAdapter($root));
        $alias = new TamperedFilesystem(new LocalFilesystemAdapter($root));
        $this->store($from, 1, 'the only copy');
        $kept = $this->contents($from);

        $result = $this->move($from, $alias, delete: true);

        $this->assertTrue($result->sameStore);
        $this->assertFalse($result->ok());
        $this->assertSame([], $from->deletes);
        $this->assertSame($kept, $this->contents($from), 'the files are all there, and the probe left nothing');
    }

    public function testTheProbeThatTellsTwoStoresApartLeavesNothingInEitherAndIsAskedOnlyWhenRemoving(): void
    {
        $from = $this->disk();
        $to   = $this->disk();
        $this->store($from, 1, 'bytes');

        $plain = $this->move($from, $to);
        $this->assertSame(2, count($to->writes), 'a plain run writes the two objects of the file and no probe');

        $removing = $this->move($from, $to, delete: true);

        $this->assertTrue($removing->ok());
        $this->assertFalse($removing->sameStore);
        $this->assertCount(3, $to->writes, 'one object more, the probe');
        $this->assertSame([self::path(self::id(1), 'data'), self::path(self::id(1), 'file')], array_slice($from->deletes, 0, 2));
        $this->assertCount(2, $this->contents($to), 'the probe is gone from the target');
    }

    public function testAnUnexpectedErrorOnOneObjectIsCountedAndTheRunStillEndsWithASummary(): void
    {
        $from = $this->disk();
        $to   = $this->disk(static function (string $path, $stream): void {
            throw new \TypeError('something the code did not expect');
        });
        $this->store($from, 1, 'bytes');

        $result = $this->move($from, $to);

        $this->assertSame(1, $result->failed);
        $this->assertFalse($result->ok());
    }
}
