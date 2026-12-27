<?php

declare(strict_types=1);

namespace Tests\Storage;

use AsyncAws\S3\S3Client;
use Idno\Config\BootConfig;
use Idno\Console\FilesMoveCommand;
use Idno\Storage\Files\FilesystemFactory;
use Idno\Storage\Files\FileStore;
use League\Flysystem\Filesystem;
use League\Flysystem\Local\LocalFilesystemAdapter;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpClient\HttpClient;

/**
 * The file store on a REAL S3-compatible service (Tests/rig/s3.sh names it), reached the way a site's boot configuration
 * reaches one: `uploadpath = s3://<bucket>/<prefix>/` with `aws_endpoint`, `aws_path_style`, `aws_key` and `aws_secret`
 * (and no ACL, the default). What the in-memory and mock-client tests cannot show: that the service accepts what the
 * site sends (a write with no ACL header), that the bytes and the metadata come back as they went in, that a file of
 * many megabytes is streamed rather than held in memory, and that a stored file is not readable by anyone who asks the
 * service for it without the site's credentials.
 *
 * Not covered here: the refusal of a private post's file to a visitor through `/file/<id>` when the site runs on the
 * bucket. That check is the file page's (`LegacyStoredFiles`), made before the store is asked for a byte and the same
 * on any store, and `Tests/Characterisation/FileServingTest` proves it; running a whole site on the service would test
 * the page again, not the service.
 *
 * It runs only in `composer test:s3` (Tests/rig/s3.sh, in Docker, where the service is on a network of its own), and in the CI
 * job `s3`. It skips without IDNO_TEST_S3_ENDPOINT, IDNO_TEST_S3_KEY and IDNO_TEST_S3_SECRET, and the runner
 * (Tests/rig/s3-check.php) fails a run in which it skipped. The bucket is made for the run and removed at its end.
 */
final class S3ServiceTest extends TestCase
{
    private const ID = 'abcd0123456789abcdef0123456789ab';

    private string $endpoint = '';

    private string $key = '';

    private string $secret = '';

    private string $bucket = '';

    private ?S3Client $admin = null;

    /** Read the S3 service's address and keys from the environment (skip the test when they are missing), and make a bucket of its own. */
    protected function setUp(): void
    {
        $this->endpoint = (string) getenv('IDNO_TEST_S3_ENDPOINT');
        $this->key      = (string) getenv('IDNO_TEST_S3_KEY');
        $this->secret   = (string) getenv('IDNO_TEST_S3_SECRET');
        if ($this->endpoint === '' || $this->key === '' || $this->secret === '') {
            $this->markTestSkipped('IDNO_TEST_S3_ENDPOINT, IDNO_TEST_S3_KEY and IDNO_TEST_S3_SECRET name the S3 service: composer test:s3 runs this test.');
        }
        $this->bucket = 'idno-test-' . bin2hex(random_bytes(6));
        $this->admin  = new S3Client([
            'region' => 'us-east-1', 'endpoint' => $this->endpoint, 'pathStyleEndpoint' => true,
            'accessKeyId' => $this->key, 'accessKeySecret' => $this->secret,
        ]);
        $this->admin->createBucket(['Bucket' => $this->bucket])->resolve();
    }

    /** Delete the objects and the bucket the test made, if they are still there. */
    protected function tearDown(): void
    {
        if ($this->admin === null) {
            return;
        }
        try {
            foreach ($this->admin->listObjectsV2(['Bucket' => $this->bucket]) as $object) {
                $this->admin->deleteObject(['Bucket' => $this->bucket, 'Key' => (string) $object->getKey()]);
            }
            $this->admin->deleteBucket(['Bucket' => $this->bucket]);
        } catch (\Throwable) {
            // The container is removed with its data at the end of the run.
        }
    }

    /**
     * A file store on the test bucket.
     *
     * @param array<string, mixed> $extra Settings that replace the defaults (the bucket path, the region, the endpoint and the keys)
     */
    private function store(array $extra = []): FileStore
    {
        $config = $extra + [
            'uploadpath' => 's3://' . $this->bucket . '/up/', 'aws_region' => 'us-east-1',
            'aws_endpoint' => $this->endpoint, 'aws_path_style' => '1', 'aws_key' => $this->key, 'aws_secret' => $this->secret,
        ];

        return new FileStore(FilesystemFactory::fromConfig($config), 'example.com');
    }

    /**
     * A readable stream of the bytes.
     *
     * @return resource An in-memory stream at its start
     */
    private function stream(string $bytes)
    {
        $s = fopen('php://memory', 'w+');
        fwrite($s, $bytes);
        rewind($s);

        return $s;
    }

    public function testAFileIsStoredReadAndDeleted(): void
    {
        $store = $this->store();
        $this->assertFalse($store->has(self::ID));
        $this->assertNull($store->find(self::ID));

        $store->storeAs(self::ID, $this->stream("hello \0 bytes"), ['filename' => 'hello.txt', 'mime_type' => 'text/plain']);

        $this->assertTrue($store->has(self::ID));
        $found = $store->find(self::ID);
        $this->assertNotNull($found);
        $this->assertSame(strlen("hello \0 bytes"), $found->size);
        $this->assertSame("hello \0 bytes", stream_get_contents($store->readStream(self::ID)));

        $store->delete(self::ID);
        $this->assertFalse($store->has(self::ID));
        $this->assertNull($store->find(self::ID));
    }

    public function testMetadataComesBackAsItWentInAndCanBeUpdated(): void
    {
        $store    = $this->store();
        $metadata = ['filename' => 'caf' . "\u{e9}" . ' "quoted".png', 'mime_type' => 'image/png', 'attached_entity_id' => 'abc123', 'nested' => ['a' => [1, 2]]];
        $store->storeAs(self::ID, $this->stream('x'), $metadata);

        $this->assertEquals($metadata, $store->find(self::ID)?->metadata);

        $this->assertTrue($store->updateMetadata(self::ID, ['restricted' => true]));
        $this->assertEquals($metadata + ['restricted' => true], $store->find(self::ID)?->metadata);
        $this->assertSame('x', stream_get_contents($store->readStream(self::ID)));
    }

    public function testALargeFileIsStreamedBothWaysWithoutBeingLoadedIntoMemory(): void
    {
        $megabytes = 24;
        $source    = fopen('php://temp/maxmemory:1048576', 'w+');
        $chunk     = str_repeat('0123456789abcdef', 65536);
        $hash      = hash_init('sha256');
        for ($i = 0; $i < $megabytes; ++$i) {
            fwrite($source, $chunk);
            hash_update($hash, $chunk);
        }
        rewind($source);
        $expected = hash_final($hash);

        $store = $this->store();
        $base  = memory_get_usage();
        memory_reset_peak_usage();
        $store->storeAs(self::ID, $source, ['filename' => 'big.bin']);
        $uploadPeak = memory_get_peak_usage() - $base;

        $this->assertSame($megabytes * 1048576, $store->find(self::ID)?->size);

        $base = memory_get_usage();
        memory_reset_peak_usage();
        $stream = $store->readStream(self::ID);
        $hash   = hash_init('sha256');
        hash_update_stream($hash, $stream);
        $downloadPeak = memory_get_peak_usage() - $base;

        $this->assertSame($expected, hash_final($hash));

        // The last megabyte, asked of the service as a range: its bytes, and a few buffers of memory again
        $base = memory_get_usage();
        memory_reset_peak_usage();
        $tail = $store->readRange(self::ID, ($megabytes - 1) * 1048576, null);
        $hash = hash_init('sha256');
        hash_update_stream($hash, $tail);
        $this->assertSame(hash('sha256', $chunk), hash_final($hash));
        $rangePeak = memory_get_peak_usage() - $base;
        $this->assertLessThan(16 * 1048576, $rangePeak, 'The range held the file in memory.');

        // A body held in memory would take the 24 MiB (and a copy of it); streamed, it takes a few buffers.
        $this->assertLessThan(16 * 1048576, $uploadPeak, 'The upload held the file in memory.');
        $this->assertLessThan(16 * 1048576, $downloadPeak, 'The download held the file in memory.');
    }

    public function testARangeIsReadFromTheServiceAsThoseBytesOnly(): void
    {
        $store = $this->store();
        $bytes = '';
        for ($i = 0; $i < 1000; ++$i) {
            $bytes .= sprintf('%08d', $i);
        }
        $store->storeAs(self::ID, $this->stream($bytes), ['mime_type' => 'video/mp4']);

        $this->assertSame(substr($bytes, 4000, 100), stream_get_contents($store->readRange(self::ID, 4000, 4099)));
        $this->assertSame(substr($bytes, 7990), stream_get_contents($store->readRange(self::ID, 7990, null)));
        $this->assertSame($bytes, stream_get_contents($store->readRange(self::ID, 0, null)));
        $this->assertSame(strlen($bytes), $store->find(self::ID)?->size);
    }

    public function testBytesWrittenWithNoMetadataAreNotAFileOnTheService(): void
    {
        $filesystem = FilesystemFactory::fromConfig([
            'uploadpath' => 's3://' . $this->bucket . '/up/', 'aws_region' => 'us-east-1',
            'aws_endpoint' => $this->endpoint, 'aws_path_style' => '1', 'aws_key' => $this->key, 'aws_secret' => $this->secret,
        ]);
        $filesystem->write('example.com/a/b/c/d/' . self::ID . '.file', 'private bytes');

        $store = new FileStore($filesystem, 'example.com');
        $this->assertNull($store->find(self::ID));
        $this->assertFalse($store->has(self::ID));
    }

    public function testTheServiceAcceptsTheWriteTheSiteSendsAndLeavesTheFileUnreadableWithoutCredentials(): void
    {
        $this->store()->storeAs(self::ID, $this->stream('private bytes'), []);

        // The URL of the object, asked for with no signature: a service that kept a public ACL, or a public bucket, would answer 200.
        $url      = rtrim($this->endpoint, '/') . '/' . $this->bucket . '/up/example.com/a/b/c/d/' . self::ID . '.file';
        $response = HttpClient::create(['max_redirects' => 0])->request('GET', $url);
        $this->assertContains($response->getStatusCode(), [401, 403]);
        $this->assertStringNotContainsString('private bytes', $response->getContent(false));
    }

    public function testChangingVisibilityOnTheServiceNeitherThrowsNorMakesTheFileReadable(): void
    {
        $filesystem = FilesystemFactory::fromConfig([
            'uploadpath' => 's3://' . $this->bucket . '/up/', 'aws_region' => 'us-east-1',
            'aws_endpoint' => $this->endpoint, 'aws_path_style' => '1', 'aws_key' => $this->key, 'aws_secret' => $this->secret,
        ]);
        $filesystem->write('v.file', 'x');
        $filesystem->setVisibility('v.file', 'public');

        $this->assertSame('private', $filesystem->visibility('v.file'));
    }
    /**
     * A site moves its files from a directory to the service and back with `idno:files:move`: the bytes and the metadata of every file, one of
     * several megabytes among them, come back as they went, and a second run finds everything already there.
     */
    public function testAFolderOfFilesMovesToTheServiceAndBackByteForByte(): void
    {
        $base = sys_get_temp_dir() . '/idno-s3-move-' . bin2hex(random_bytes(5));
        $from = $base . '/from';
        $back = $base . '/back';
        mkdir($from, 0777, true);
        try {
            $local = new Filesystem(new LocalFilesystemAdapter($from));
            $store = new FileStore($local, 'example.com');
            $ids   = [];
            foreach ([1 => 'small', 2 => random_bytes(6 * 1024 * 1024), 3 => ''] as $n => $bytes) {
                $ids[$n] = substr(md5('moved' . $n), 0, 32);
                $store->storeAs($ids[$n], $this->stream($bytes), ['filename' => 'caf' . "\u{e9}" . $n . '.bin', 'access' => 'PUBLIC']);
            }
            $siteConfig = new class {
                /** The name of the directory the site keeps its files under. */
                public function getFileBaseDirName(): string
                {
                    return 'example.com';
                }
            };
            $aws = ['aws_region' => 'us-east-1', 'aws_endpoint' => $this->endpoint, 'aws_path_style' => '1', 'aws_key' => $this->key, 'aws_secret' => $this->secret];

            // The site is on the directory; the service is the target (the site's own aws_* settings reach it)
            $out = new CommandTester(new FilesMoveCommand(static fn () => $local, static fn () => $siteConfig, static fn () => new NullLogger(), new BootConfig(['uploadpath' => $from . '/'] + $aws, false), []));
            $this->assertSame(0, $out->execute(['--to' => 's3://' . $this->bucket . '/moved/']), $out->getDisplay());
            $this->assertSame(0, $out->execute(['--to' => 's3://' . $this->bucket . '/moved/']), 'a second run is a run that finds everything there');

            // The site is on the service; the directory is the target
            $service = FilesystemFactory::fromConfig(['uploadpath' => 's3://' . $this->bucket . '/moved/'] + $aws);
            $in      = new CommandTester(new FilesMoveCommand(static fn () => $service, static fn () => $siteConfig, static fn () => new NullLogger(), new BootConfig(['uploadpath' => 's3://' . $this->bucket . '/moved/'] + $aws, false), []));
            $this->assertSame(0, $in->execute(['--to' => $back]), $in->getDisplay());

            $copy = new FileStore(new Filesystem(new LocalFilesystemAdapter($back)), 'example.com');
            foreach ($ids as $n => $id) {
                $this->assertSame(stream_get_contents($store->readStream($id)), stream_get_contents($copy->readStream($id)), 'file ' . $n . ' came back byte for byte');
                $this->assertSame($store->find($id)?->metadata, $copy->find($id)?->metadata, 'and its metadata');
            }
        } finally {
            if (is_dir($base)) {
                foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($base, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $file) {
                    $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
                }
                rmdir($base);
            }
        }
    }

    public function testASiteConfiguredToSendTheOldPrivateAclStillStoresItsFiles(): void
    {
        $store = $this->store(['aws_acl' => 'private']);
        $store->storeAs(self::ID, $this->stream('x'), []);

        $this->assertSame('x', stream_get_contents($store->readStream(self::ID)));
    }
}
