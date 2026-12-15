<?php

declare(strict_types=1);

namespace Tests\Unit\Upgrade;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Idno\Config\BootConfig;
use Idno\Config\LegacyConfigLoader;
use Idno\Storage\Files\FilesCheck;
use Idno\Upgrade\References\FileMetadataConverter;
use Idno\Upgrade\References\ReferenceConverter;
use Idno\Upgrade\References\StoredStorageCredentials;
use Idno\Upgrade\References\UnresolvedReferences;
use Idno\Upgrade\References\UploadedFiles;
use PHPUnit\Framework\TestCase;
use Tests\Unit\Storage\Files\FakeS3;

/**
 * A 1.x site whose files are in a bucket (`s3://` upload path, the layout `<prefix>/<host>/a/b/c/d/<id>.file` and `.data`): the upgrade reads and marks them
 * where they are, and tells the upgrader why it cannot when the bucket cannot be used.
 */
final class FilesInABucketTest extends TestCase
{
    private const ID = 'abcd0123456789abcdef0123456789ab';

    private const KEY = 'up/example.org/a/b/c/d/' . self::ID;

    private function db(): Connection
    {
        $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $db->executeStatement('create table idno_settings (name text primary key, value text, position integer)');

        return $db;
    }

    private function bucket(): FakeS3
    {
        $fake = new FakeS3();
        $fake->objects[self::KEY . '.file'] = 'bytes';
        $fake->objects[self::KEY . '.data'] = json_encode(['filename' => 'a.png', 'mime_type' => 'image/png', 'attached_entity' => 'https://example.org/view/x']);

        return $fake;
    }

    private function boot(array $more = []): BootConfig
    {
        return new BootConfig($more + ['uploadpath' => 's3://bucket/up/', 'url' => 'https://example.org/', 'aws_key' => 'k', 'aws_secret' => 's', 'aws_region' => 'us-east-1'], false);
    }

    // Catches: an upgrade of a site on a bucket that looks for its files on the disk (finds none and stops), or copies or moves them: they are marked where they are
    public function testAFileInTheBucketIsMarkedInPlaceAndNothingIsCopiedOrMoved(): void
    {
        $fake = $this->bucket();
        $before = $fake->objects;
        $uploaded = new UploadedFiles($this->boot(), $fake->client());

        $this->assertTrue($uploaded->isObjectStorage());
        $this->assertNull($uploaded->problem());
        $directory = $uploaded->directory($this->db());
        $this->assertSame('example.org', $directory);
        $outcome = (new FileMetadataConverter($uploaded->store((string) $directory)))->outcome(self::ID, 'record-id');

        $this->assertSame(FileMetadataConverter::WRITTEN, $outcome);
        $marked = json_decode($fake->objects[self::KEY . '.data'], true);
        $this->assertSame('record-id', $marked['attached_entity_id']);
        $this->assertSame('https://example.org/view/x', $marked['attached_entity'], 'the 1.x mark stays');
        $this->assertSame($before[self::KEY . '.file'], $fake->objects[self::KEY . '.file']);
        $this->assertSame(array_keys($before), array_keys($fake->objects), 'no object was added, moved or removed (the check\'s own is gone)');
        foreach ($fake->requests as $request) {
            $this->assertFalse($request['method'] === 'DELETE' && !str_contains($request['key'], '.idno-files-check-'), 'only the check\'s own object is ever deleted');
            $this->assertFalse($request['method'] === 'PUT' && str_ends_with($request['key'], '.file'), 'the bytes are not written');
        }
    }

    // Catches: a 1.x site that set its bucket by the old variable names (IDNO_AWS_S3_*) being read as a site with a directory and no files
    public function testTheOldEnvironmentNamesOfAOneXSiteNameTheBucket(): void
    {
        $fake = $this->bucket();
        $boot = (new LegacyConfigLoader())->load('/no/such/project', ['IDNO_URL' => 'https://example.org/'], [
            'IDNO_AWS_S3_BUCKET' => 'bucket', 'IDNO_AWS_S3_PATH_PREFIX' => 'up', 'IDNO_AWS_S3_ACCESS_KEY_ID' => 'k', 'IDNO_AWS_S3_SECRET_ACCESS_KEY' => 's', 'IDNO_AWS_S3_REGION' => 'us-east-1',
        ]);
        $uploaded = new UploadedFiles($boot, $fake->client());

        $this->assertTrue($uploaded->isObjectStorage());
        $this->assertTrue($uploaded->suppliesCredentials());
        $this->assertTrue((new FileMetadataConverter($uploaded->store('example.org')))->has(self::ID));
    }

    // Catches: a bucket that cannot be used reported as "your files were not found in the folder", which sends the upgrader to file_path_host
    public function testABucketThatCannotBeReachedIsAReasonAndNotAMissingFolder(): void
    {
        $fake = $this->bucket();
        $fake->failWith = fn (): string => 'Connection refused';
        $uploaded = new UploadedFiles($this->boot(), $fake->client());
        $converter = new ReferenceConverter($this->db(), new UnresolvedReferences($this->db()), $uploaded);

        $problem = $converter->storeProblem();

        $this->assertNotNull($problem);
        $this->assertSame(FilesCheck::UNREACHABLE, $problem->kind);
        $this->assertFalse($converter->filesPresent([self::ID]), 'nothing is read from it');
        $this->assertNull((new UploadedFiles(new BootConfig(['uploadpath' => sys_get_temp_dir()], false)))->problem(), 'a directory has no such problem');
    }

    // Catches: a secret saved in the database by 1.x staying there after the upgrade (in backups and exports), or the upgrade removing other settings
    public function testStoredStorageCredentialsAreRemovedAndNothingElseIs(): void
    {
        $db = $this->db();
        foreach ([['aws_key', '"AKIAEXAMPLEKEY"'], ['aws_secret', '"wJalrEXAMPLESECRET"'], ['aws_region', '"us-east-1"'], ['title', '"Notes"']] as $position => [$name, $value]) {
            $db->executeStatement('insert into idno_settings (name, value, position) values (?, ?, ?)', [$name, $value, $position]);
        }

        $removed = (new StoredStorageCredentials($db))->remove();

        $this->assertSame(['rows' => 2, 'values' => 2], $removed);
        $this->assertSame(['aws_region', 'title'], $db->fetchFirstColumn('select name from idno_settings order by name'));
        $this->assertSame(['rows' => 0, 'values' => 0], (new StoredStorageCredentials($db))->remove(), 'a second run removes nothing');
    }
}
