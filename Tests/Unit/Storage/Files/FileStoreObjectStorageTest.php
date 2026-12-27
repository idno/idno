<?php

declare(strict_types=1);

namespace Tests\Unit\Storage\Files;

use Idno\Storage\Files\FilesystemFactory;
use Idno\Storage\Files\FileStore;
use Idno\Storage\Files\FileStoreException;
use League\Flysystem\Filesystem;
use League\Flysystem\InMemory\InMemoryFilesystemAdapter;
use League\Flysystem\Local\LocalFilesystemAdapter;
use PHPUnit\Framework\TestCase;

/**
 * What reading and writing a stored file costs, and what a reader sees of a half-written one, on object storage (a fake service that counts its
 * requests) and on a local directory.
 */
final class FileStoreObjectStorageTest extends TestCase
{
    private const ID = 'abcd0123456789abcdef0123456789ab';

    private const BYTES = 'ABCDEFGHIJKLMNOPQRSTUVWXYZABCDEFGHIJKLMNOPQRSTUVWXYZABCDEFGHIJKLM';

    private const FILE = 'up/example.com/a/b/c/d/' . self::ID . '.file';

    private const DATA = 'up/example.com/a/b/c/d/' . self::ID . '.data';

    private ?string $tmp = null;

    /** Removes the temporary directory the test made, if any. */
    protected function tearDown(): void
    {
        if ($this->tmp !== null && is_dir($this->tmp)) {
            $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->tmp, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
            foreach ($it as $f) {
                $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
            }
            rmdir($this->tmp);
        }
    }

    /** @return array{0: FakeS3, 1: FileStore} */
    private function s3(): array
    {
        $fake  = new FakeS3();
        $store = new FileStore(FilesystemFactory::fromConfig(['uploadpath' => 's3://' . FakeS3::BUCKET . '/up/', 'aws_region' => 'us-east-1', 'aws_endpoint' => 'http://s3.test', 'aws_path_style' => '1', 'aws_key' => 'k', 'aws_secret' => 's'], $fake->client()), 'example.com');

        return [$fake, $store];
    }

    /** A file store on a new temporary local directory, removed in tearDown(). */
    private function local(): FileStore
    {
        $this->tmp = sys_get_temp_dir() . '/idno-filestore-objects-' . bin2hex(random_bytes(6));
        mkdir($this->tmp);

        return new FileStore(new Filesystem(new LocalFilesystemAdapter($this->tmp)), 'example.com');
    }

    /**
     * A readable in-memory stream holding the bytes, rewound.
     *
     * @return resource the stream, positioned at its start
     */
    private function stream(string $bytes)
    {
        $s = fopen('php://memory', 'w+');
        fwrite($s, $bytes);
        rewind($s);

        return $s;
    }

    /** The size and date, and the metadata, of a file are four requests when asked of the store one at a time: a page that is slow on a bucket for it. */
    public function testLoadingAFileCostsAtMostTwoStoreRequests(): void
    {
        [$fake, $store] = $this->s3();
        $store->storeAs(self::ID, $this->stream(self::BYTES), ['filename' => 'a.txt', 'mime_type' => 'text/plain']);
        $fake->requests = [];

        $found = $store->find(self::ID);

        $this->assertNotNull($found);
        $this->assertSame(65, $found->size);
        $this->assertSame(FakeS3::MODIFIED, $found->lastModified);
        $this->assertSame(['filename' => 'a.txt', 'mime_type' => 'text/plain'], $found->metadata);
        $this->assertLessThanOrEqual(2, count($fake->requests), implode(', ', $fake->lines()));
        $this->assertSame(['GET ' . self::DATA, 'HEAD ' . self::FILE], $fake->lines());
    }

    /** A file that is not there is told with one request: the answer to every address that is not a file. */
    public function testALookForAFileThatIsNotThereCostsOneRequest(): void
    {
        [$fake, $store] = $this->s3();

        $this->assertNull($store->find(self::ID));

        $this->assertSame(['GET ' . self::DATA], $fake->lines());
    }

    /** A visitor who asks for a whole file is sent its bytes by one request for them, after the two that say who may have it. */
    public function testServingAWholeFileIsOneBodyRequestAfterItsMetadata(): void
    {
        [$fake, $store] = $this->s3();
        $store->storeAs(self::ID, $this->stream(self::BYTES), []);
        $fake->requests = [];

        $this->assertNotNull($store->find(self::ID));
        $this->assertSame(self::BYTES, stream_get_contents($store->readStream(self::ID)));

        $this->assertSame(['GET ' . self::DATA, 'HEAD ' . self::FILE, 'GET ' . self::FILE], $fake->lines());
    }

    /** A video that cannot be seeked without downloading all of it behind the position: a range must reach the store as a range. */
    public function testARangeRequestAsksTheStoreForThatRangeOnly(): void
    {
        [$fake, $store] = $this->s3();
        $store->storeAs(self::ID, $this->stream(self::BYTES), []);
        $fake->requests = [];

        $range = $store->readRange(self::ID, 10, 19);

        $this->assertSame(substr(self::BYTES, 10, 10), stream_get_contents($range));
        $this->assertSame(['GET ' . self::FILE . ' bytes=10-19'], $fake->lines());
    }

    public function testARangeToTheEndOfTheFileIsAnOpenRangeAtTheStore(): void
    {
        [$fake, $store] = $this->s3();
        $store->storeAs(self::ID, $this->stream(self::BYTES), []);
        $fake->requests = [];

        $this->assertSame(substr(self::BYTES, 40), stream_get_contents($store->readRange(self::ID, 40, null)));
        $this->assertSame(['GET ' . self::FILE . ' bytes=40-'], $fake->lines());
    }

    /** The same range of a file on the site's own disk is the same bytes, however far in it is. */
    public function testARangeOfAFileOnALocalDirectoryIsThosePositionsOnly(): void
    {
        $store = $this->local();
        $store->storeAs(self::ID, $this->stream(self::BYTES), []);

        $this->assertSame(substr(self::BYTES, 10, 10), stream_get_contents($store->readRange(self::ID, 10, 19), 10));
        $this->assertSame(substr(self::BYTES, 60), stream_get_contents($store->readRange(self::ID, 60, null)));
        $this->assertSame(self::BYTES, stream_get_contents($store->readRange(self::ID, 0, null)));
    }

    /** A store that cannot seek (a service of another make) is read up to the position: the bytes are still the right ones. */
    public function testARangeOnAStoreWithoutRangedReadsIsReadFromThePosition(): void
    {
        $store = new FileStore(new Filesystem(new InMemoryFilesystemAdapter()), 'example.com');
        $store->storeAs(self::ID, $this->stream(self::BYTES), []);

        $this->assertSame(substr(self::BYTES, 5, 4), stream_get_contents($store->readRange(self::ID, 5, 8), 4));
    }

    public function testARangeOfAFileThatIsNotThereIsAnErrorNotAnEmptyAnswer(): void
    {
        [, $store] = $this->s3();

        $this->expectException(FileStoreException::class);
        $store->readRange(self::ID, 0, 9);
    }

    /** A private file served as a public one: bytes that were written with no metadata to say who may read them are no file at all. */
    public function testAFileWhoseMetadataWasNeverWrittenIsNotServed(): void
    {
        [$fake, $store] = $this->s3();
        $fake->objects[self::FILE] = self::BYTES;

        $this->assertNull($store->find(self::ID));
        $this->assertFalse($store->has(self::ID));
        $this->assertFalse($store->updateMetadata(self::ID, ['a' => 1]));

        $local = $this->local();
        $this->assertNotNull($local);
        $path = $this->tmp . '/example.com/a/b/c/d';
        mkdir($path, 0777, true);
        file_put_contents($path . '/' . self::ID . '.file', self::BYTES);
        $this->assertNull($local->find(self::ID));
        $this->assertFalse($local->has(self::ID));
    }

    /** Metadata that cannot be read (a cut-off write) says nothing about who may read the file: the file is not served. */
    public function testAFileWhoseMetadataCannotBeDecodedIsNotServed(): void
    {
        [$fake, $store] = $this->s3();
        $fake->objects[self::FILE] = self::BYTES;
        foreach (['', '{not json', 'null', '"text"'] as $broken) {
            $fake->objects[self::DATA] = $broken;
            $this->assertNull($store->find(self::ID), $broken);
        }
    }

    /** Metadata with nothing in it is the metadata of a file with nothing recorded: the file is served. */
    public function testAFileWithEmptyMetadataIsServed(): void
    {
        [$fake, $store] = $this->s3();
        $fake->objects[self::FILE] = self::BYTES;
        $fake->objects[self::DATA] = '[]';

        $this->assertSame([], $store->find(self::ID)?->metadata);
    }

    /** Metadata that is left with no bytes (a delete that stopped half way) is no file either. */
    public function testMetadataWithoutBytesIsNotAFile(): void
    {
        [$fake, $store] = $this->s3();
        $fake->objects[self::DATA] = '{"filename":"a"}';

        $this->assertNull($store->find(self::ID));
        $this->assertFalse($store->has(self::ID));
    }

    /** The file shows up when its metadata does: nobody who asks while it is being written is given bytes with no access rule. */
    public function testAReaderBetweenTheTwoWritesFindsNothing(): void
    {
        [$fake, $store] = $this->s3();
        $seen = [];
        $fake->beforePut = function (string $method, string $key) use ($store, &$seen): void {
            $seen[] = $key;
            // (asked from inside the write of the second object: the first one is there, the second is not yet)
            if ($key === self::DATA) {
                $this->assertNull($store->find(self::ID), 'the bytes alone are not a file');
            }
        };

        $store->storeAs(self::ID, $this->stream(self::BYTES), ['filename' => 'a']);

        $this->assertSame([self::FILE, self::DATA], $seen);
        $this->assertSame(['filename' => 'a'], $store->find(self::ID)?->metadata);
    }

    /** An upload that fails on its second write leaves no bytes in the bucket, and trying again works. */
    public function testAFailedMetadataWriteLeavesNothingBehindAndARetrySucceeds(): void
    {
        [$fake, $store] = $this->s3();
        $fake->failWith = static fn (string $method, string $key): ?int => $method === 'PUT' && $key === self::DATA ? 403 : null;

        try {
            $store->storeAs(self::ID, $this->stream(self::BYTES), ['filename' => 'a']);
            $this->fail('the failure was swallowed');
        } catch (FileStoreException) {
            $this->addToAssertionCount(1);
        }
        $this->assertSame([], $fake->objects, 'nothing of the failed upload stays in the bucket');
        $this->assertNull($store->find(self::ID));

        $fake->failWith = null;
        $store->storeAs(self::ID, $this->stream(self::BYTES), ['filename' => 'a']);

        $this->assertSame(self::BYTES, stream_get_contents($store->readStream(self::ID)));
        $this->assertSame(['filename' => 'a'], $store->find(self::ID)?->metadata);
    }

    /** An upload that fails on its first write has written no metadata, so no file is announced. */
    public function testAFailedBodyWriteLeavesNothingBehind(): void
    {
        [$fake, $store] = $this->s3();
        $fake->failWith = static fn (string $method, string $key): ?int => $method === 'PUT' && $key === self::FILE ? 403 : null;

        try {
            $store->storeAs(self::ID, $this->stream(self::BYTES), []);
            $this->fail('the failure was swallowed');
        } catch (FileStoreException) {
            $this->addToAssertionCount(1);
        }

        $this->assertSame([], $fake->objects);
        $this->assertNull($store->find(self::ID));
    }

    /** A delete while the service cannot be reached says so and leaves the file whole, so it can be deleted once the service is back. */
    public function testDeletingWhileTheServiceIsDownThrowsAndLeavesTheFileWhole(): void
    {
        [$fake, $store] = $this->s3();
        $store->storeAs(self::ID, $this->stream(self::BYTES), ['filename' => 'a']);
        $fake->failWith = static fn (string $method): ?int => $method === 'DELETE' ? 503 : null;

        try {
            $store->delete(self::ID);
            $this->fail('the failure was swallowed');
        } catch (FileStoreException) {
            $this->addToAssertionCount(1);
        }

        $this->assertSame([self::DATA, self::FILE], array_values(array_intersect([self::DATA, self::FILE], array_keys($fake->objects))), 'nothing was removed');
        $fake->failWith = null;
        $store->delete(self::ID);
        $this->assertSame([], $fake->objects);
    }

    /** A file that is stored again under its id and fails leaves the id empty, not the old metadata over the half of new bytes. */
    public function testAFailedReplacementLeavesNoFile(): void
    {
        [$fake, $store] = $this->s3();
        $store->storeAs(self::ID, $this->stream('old bytes'), ['filename' => 'old']);
        $fake->failWith = static fn (string $method, string $key): ?int => $method === 'PUT' && $key === self::DATA ? 403 : null;

        try {
            $store->storeAs(self::ID, $this->stream(self::BYTES), ['filename' => 'new']);
            $this->fail('the failure was swallowed');
        } catch (FileStoreException) {
            $this->addToAssertionCount(1);
        }

        $this->assertNull($store->find(self::ID));
        $this->assertSame([], $fake->objects);
    }

    /** An upload read from a pipe or a download (a stream that cannot seek) reaches the bucket: the service client needs to read it twice. */
    public function testAStreamThatCannotSeekIsStillStored(): void
    {
        [$fake, $store] = $this->s3();
        [$write, $read] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        fwrite($write, self::BYTES);
        fclose($write);
        $this->assertFalse(stream_get_meta_data($read)['seekable']);

        $store->storeAs(self::ID, $read, ['filename' => 'a']);

        $this->assertSame(self::BYTES, $fake->objects[self::FILE]);
        $this->assertSame(65, $store->find(self::ID)?->size);
    }

    /** The MongoDB import hands the store a stream from a wrapper that says it can seek and cannot: on object storage that was a failed import. */
    public function testAStreamFromAWrapperThatCannotReallySeekIsStoredOnObjectStorage(): void
    {
        [$fake, $store] = $this->s3();
        $stream = OneWayWrapper::open(self::BYTES);
        $this->assertTrue(stream_get_meta_data($stream)['seekable'], 'the wrapper says it can seek');

        $store->storeAs(self::ID, $stream, ['filename' => 'a']);

        $this->assertSame(self::BYTES, $fake->objects[self::FILE]);
        $this->assertSame(65, $store->find(self::ID)?->size);
    }

    /** A file that goes to the site's own disk is written from the stream as it is: the bytes are not copied first. */
    public function testAWriteToALocalDirectoryIsNotCopiedFirst(): void
    {
        $this->tmp = sys_get_temp_dir() . '/idno-filestore-spool-' . bin2hex(random_bytes(6));
        mkdir($this->tmp);
        $received = [];
        $filesystem = new class(new LocalFilesystemAdapter($this->tmp), $received) extends Filesystem {
            /**
             * A filesystem that adds each stream it is asked to write to the list.
             *
             * @param list<mixed> $received The list the streams are added to, by reference.
             */
            public function __construct(LocalFilesystemAdapter $adapter, private array &$received)
            {
                parent::__construct($adapter);
            }

            /**
             * Keeps the stream it was given, then writes it as the parent does.
             *
             * @param string $location The path to write to.
             * @param resource $contents The stream to write, which is kept for the test to compare.
             * @param array $config Options of the write, passed on.
             */
            public function writeStream(string $location, $contents, array $config = []): void
            {
                $this->received[] = $contents;
                parent::writeStream($location, $contents, $config);
            }
        };
        $stream = OneWayWrapper::open(self::BYTES);

        (new FileStore($filesystem, 'example.com'))->storeAs(self::ID, $stream, []);

        $this->assertSame($stream, $received[0]);
    }

    /** A service that ignores the Range header sends the whole object: a video must not get bytes from the start of the file under the range it asked for. */
    public function testAServiceThatIgnoresTheRangeStillGivesTheBytesFromThePosition(): void
    {
        [$fake, $store] = $this->s3();
        $store->storeAs(self::ID, $this->stream(self::BYTES), []);
        $fake->ignoresRange = true;

        $this->assertSame(substr(self::BYTES, 10, 10), stream_get_contents($store->readRange(self::ID, 10, 19), 10));
        $this->assertSame(substr(self::BYTES, 60), stream_get_contents($store->readRange(self::ID, 60, null)));
        $this->assertSame(self::BYTES, stream_get_contents($store->readRange(self::ID, 0, null)));
    }

    /** A site owner whose metadata was cut off sees 404s: the log says which file, once. */
    public function testMetadataThatCannotBeReadIsLoggedOncePerFile(): void
    {
        $logged = [];
        $logger = new class($logged) extends \Psr\Log\AbstractLogger {
            /** @param list<array{string, string}> $logged */
            public function __construct(private array &$logged)
            {
            }

            /**
             * Keeps the level and message of each line logged.
             *
             * @param mixed $level The severity of the line (a PSR-3 level name).
             */
            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->logged[] = [(string) $level, (string) $message];
            }
        };
        $fake  = new FakeS3();
        $store = new FileStore(FilesystemFactory::fromConfig(['uploadpath' => 's3://' . FakeS3::BUCKET . '/up/', 'aws_region' => 'us-east-1', 'aws_endpoint' => 'http://s3.test', 'aws_path_style' => '1', 'aws_key' => 'k', 'aws_secret' => 's'], $fake->client()), 'example.com', null, static fn () => $logger);
        $fake->objects[self::FILE] = self::BYTES;
        $fake->objects[self::DATA] = '{not json';

        $this->assertNull($store->find(self::ID));
        $this->assertNull($store->find(self::ID));
        $this->assertNull($store->find('0123456789abcdef0123456789abcdef'));

        $this->assertCount(1, $logged);
        $this->assertSame('warning', $logged[0][0]);
        $this->assertStringContainsString(self::ID, $logged[0][1]);
        $this->assertStringNotContainsString('not json', $logged[0][1]);
    }

    /** A download that fills the server's memory: a file of many megabytes is read, and a range of it, a piece at a time. */
    public function testALargeFileIsReadAsAStreamAndNotLoadedIntoMemory(): void
    {
        $store = $this->local();
        $source = fopen('php://temp/maxmemory:1048576', 'w+');
        $chunk  = str_repeat('0123456789abcdef', 65536);
        $hash   = hash_init('sha256');
        for ($i = 0; $i < 32; ++$i) {
            fwrite($source, $chunk);
            hash_update($hash, $chunk);
        }
        unset($chunk);
        rewind($source);
        $expected = hash_final($hash);
        $store->storeAs(self::ID, $source, []);
        fclose($source);

        gc_collect_cycles();
        memory_reset_peak_usage();
        $before = memory_get_peak_usage();
        $whole  = $store->readStream(self::ID);
        $hash   = hash_init('sha256');
        hash_update_stream($hash, $whole);
        fclose($whole);
        $tail = $store->readRange(self::ID, 31 * 1048576, null);
        $last = 0;
        while (!feof($tail)) {
            $last += strlen((string) fread($tail, 8192));
        }
        fclose($tail);

        $this->assertSame($expected, hash_final($hash));
        $this->assertSame(1048576, $last);
        $this->assertLessThan(4 * 1048576, memory_get_peak_usage() - $before, 'a 32 MiB file was held in memory');
    }
}

/**
 * A stream from a wrapper written in PHP that reads forward only. PHP says such a stream is seekable until a seek is tried and fails.
 */
final class OneWayWrapper
{
    /** @var resource|null */
    public $context;

    private static string $bytes = '';

    private int $position = 0;

    /**
     * Registers the wrapper (once) and opens a stream that reads the bytes forward only.
     *
     * @return resource the stream, which reports itself seekable though it cannot seek
     */
    public static function open(string $bytes)
    {
        if (!in_array('idno-oneway', stream_get_wrappers(), true)) {
            stream_wrapper_register('idno-oneway', self::class);
        }
        self::$bytes = $bytes;

        return fopen('idno-oneway://file', 'rb');
    }

    /** Accepts any path and mode. */
    public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
    {
        return true;
    }

    /** Reads the next bytes from the bytes the wrapper was opened with. */
    public function stream_read(int $count): string
    {
        $piece = substr(self::$bytes, $this->position, $count);
        $this->position += strlen($piece);

        return $piece;
    }

    /** Whether all the bytes have been read. */
    public function stream_eof(): bool
    {
        return $this->position >= strlen(self::$bytes);
    }

    /** @return array<string, int> */
    public function stream_stat(): array
    {
        return ['size' => strlen(self::$bytes)];
    }
}
