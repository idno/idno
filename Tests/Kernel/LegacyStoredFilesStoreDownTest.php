<?php

declare(strict_types=1);

namespace Tests\Kernel;

use Idno\Core\Idno;
use Idno\Http\Controller\File\FileOutcome;
use Idno\Legacy\LegacyStoredFiles;
use Idno\Storage\Files\FileStore;
use Tests\IdnoTestCase;

/**
 * A store that cannot be read is told apart from a file that is not there: a visitor who is sent "not found" for a file during an outage is told it is
 * gone, and a shared cache may keep that answer. Here the metadata of a stored file is made unreadable, as a refused credential or an outage makes it.
 */
final class LegacyStoredFilesStoreDownTest extends IdnoTestCase
{
    private const ID = '00000000000040008000000000000e01';

    private string $data = '';

    /**
     * Makes the stored file's data readable again and deletes the file.
     */
    protected function tearDown(): void
    {
        if ($this->data !== '' && file_exists($this->data)) {
            chmod($this->data, 0644);
        }
        Idno::container()->get(FileStore::class)->delete(self::ID);
        parent::tearDown();
    }

    public function testAFileWhoseStoreCannotBeReadIsUnavailableNotMissingAndTheLegacyLookupIsStillFalse(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            $this->markTestSkipped('A file mode does not stop the superuser.');
        }
        $store  = Idno::container()->get(FileStore::class);
        $stream = fopen('php://memory', 'w+');
        fwrite($stream, 'bytes');
        rewind($stream);
        $store->storeAs(self::ID, $stream, ['mime_type' => 'image/png']);
        $this->data = rtrim((string) Idno::site()->config()->uploadpath, '/') . '/' . substr($store->path(self::ID), 0, -strlen('.file')) . '.data';
        $this->assertSame(FileOutcome::Served, (new LegacyStoredFiles())->lookUp(self::ID)->outcome);

        chmod($this->data, 0000);

        $this->assertSame(FileOutcome::Unavailable, (new LegacyStoredFiles())->lookUp(self::ID)->outcome);
        // Every other caller keeps the answer it always had: no file, and it never throws (a caller that deletes what it finds deletes nothing)
        $this->assertFalse(\Idno\Entities\File::getByID(self::ID));
        $this->assertSame(FileOutcome::Missing, (new LegacyStoredFiles())->lookUp('00000000000040008000000000000e02')->outcome);
    }
}
