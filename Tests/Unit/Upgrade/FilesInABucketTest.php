<?php

declare(strict_types=1);

namespace Tests\Unit\Upgrade;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Idno\Config\BootConfig;
use Idno\Storage\Files\FilesCheck;
use Idno\Upgrade\References\ReferenceConverter;
use Idno\Upgrade\References\StoredStorageCredentials;
use Idno\Upgrade\References\UnresolvedReferences;
use Idno\Upgrade\References\UploadedFiles;
use PHPUnit\Framework\TestCase;
use Tests\Unit\Storage\Files\FakeS3;

/**
 * What the upgrade does about a bucket that cannot be used and about the credentials a 1.x site saved. (The run over a bucket: Tests/Upgrade/ReferenceConversionTest.)
 */
final class FilesInABucketTest extends TestCase
{
    private const ID = 'abcd0123456789abcdef0123456789ab';

    private const KEY = 'up/example.org/a/b/c/d/' . self::ID;

    /** An empty in-memory SQLite database with the settings table. */
    private function db(): Connection
    {
        $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $db->executeStatement('create table idno_settings (name text primary key, value text, position integer)');

        return $db;
    }

    /** A fake S3 bucket holding one stored file and its metadata, under the key the tests use. */
    private function bucket(): FakeS3
    {
        $fake = new FakeS3();
        $fake->objects[self::KEY . '.file'] = 'bytes';
        $fake->objects[self::KEY . '.data'] = json_encode(['filename' => 'a.png', 'mime_type' => 'image/png', 'attached_entity' => 'https://example.org/view/x']);

        return $fake;
    }

    /** The boot configuration of a site that keeps its uploads in the bucket; the given values replace the defaults. */
    private function boot(array $more = []): BootConfig
    {
        return new BootConfig($more + ['uploadpath' => 's3://bucket/up/', 'url' => 'https://example.org/', 'aws_key' => 'k', 'aws_secret' => 's', 'aws_region' => 'us-east-1'], false);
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
        foreach ([['aws_key', '"AKIAEXAMPLEKEY"'], ['aws_secret', '"wJalrEXAMPLESECRET"'], ['aws_s3_access_key_id', '"AKIAOLDGROUP"'], ['aws_s3_secret_access_key', '"oldgroupsecret"'], ['aws_session_token', '"FwoGZXIvYXdz"'], ['cloudcube_access_key', '"cubekey"'], ['aws_region', '"us-east-1"'], ['title', '"Notes"']] as $position => [$name, $value]) {
            $db->executeStatement('insert into idno_settings (name, value, position) values (?, ?, ?)', [$name, $value, $position]);
        }

        $removed = (new StoredStorageCredentials($db))->remove();

        $this->assertSame(['rows' => 6, 'values' => 6], $removed);
        $this->assertSame(['aws_region', 'title'], $db->fetchFirstColumn('select name from idno_settings order by name'));
        $this->assertSame(['rows' => 0, 'values' => 0], (new StoredStorageCredentials($db))->remove(), 'a second run removes nothing');
    }

    // Catches: the old key and secret surviving in the upgrade's copy of a superseded 1.x configuration (kept in its rejects), after the upgrade said it removed them
    public function testAKeptCopyOfAnOldConfigurationHasNoCredentialsAndKeepsEverythingElse(): void
    {
        $old = json_encode(['title' => 'Notes', 'aws_key' => 'AKIAEXAMPLEKEY', 'aws_secret' => 'wJalrEXAMPLESECRET', 'target_aws_session_token' => 'EXAMPLETOKEN', 'Cloudcube_secret' => 'EXAMPLECUBE', 'aws_region' => 'us-east-1', 'url' => 'https://example.org/']);

        $kept = StoredStorageCredentials::without((string) $old);

        $this->assertSame(['title' => 'Notes', 'aws_region' => 'us-east-1', 'url' => 'https://example.org/'], json_decode($kept, true));
        $this->assertStringNotContainsString('EXAMPLE', $kept);
        $this->assertSame('not json', StoredStorageCredentials::without('not json'));
        $this->assertSame('{"title":"Notes"}', StoredStorageCredentials::without('{"title":"Notes"}'));
    }
}
