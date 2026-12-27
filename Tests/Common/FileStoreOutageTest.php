<?php

declare(strict_types=1);

namespace Tests\Common;

use Idno\Common\Entity;
use Idno\Entities\GenericDataItem;
use Idno\Legacy\FlysystemFileSystem;
use Idno\Storage\Files\FileStore;
use League\Flysystem\Filesystem;
use League\Flysystem\Local\LocalFilesystemAdapter;
use Psr\Log\NullLogger;

/**
 * What a post and its files do while the file store fails.
 *
 * Catches: a private post that is saved although the link between it and its uploaded file could not be written. The file then names no post, and
 * the file page serves a file that names no post to anyone who has its address, whatever the access of the post it was uploaded for.
 */
final class FileStoreOutageTest extends \Tests\IdnoTestCase
{
    private string $directory;

    private Filesystem $disk;

    private FlysystemFileSystem $files;

    /** @var FlysystemFileSystem|null|false */
    private $original = false;

    /**
     * Builds a file store on a temporary folder whose reads, deletes and metadata writes can be made to fail, installs it as the site's file system, and logs a user on.
     */
    public function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/idno-link-failure-' . bin2hex(random_bytes(6));
        mkdir($this->directory);
        // (a store whose metadata writes can be made to fail, as an outage does while a post is being saved)
        $this->disk  = new class (new LocalFilesystemAdapter($this->directory)) extends Filesystem {
            public bool $failMetadataWrites = false;

            public bool $down = false;

            /**
             * Reads the file, or throws when the store is marked down.
             */
            public function read(string $location): string
            {
                $this->down && throw new \League\Flysystem\UnableToReadFile('The store cannot be reached.');

                return parent::read($location);
            }

            /**
             * Checks that the file exists, or throws when the store is marked down.
             */
            public function fileExists(string $location): bool
            {
                $this->down && throw new \League\Flysystem\UnableToCheckFileExistence('The store cannot be reached.');

                return parent::fileExists($location);
            }

            /**
             * Deletes the file, or throws when the store is marked down.
             */
            public function delete(string $location): void
            {
                $this->down && throw new \League\Flysystem\UnableToDeleteFile('The store cannot be reached.');
                parent::delete($location);
            }

            /**
             * Writes the file, or throws when the store is set to fail metadata writes and the file is a `.data` record.
             */
            public function write(string $location, string $contents, array $config = []): void
            {
                if ($this->failMetadataWrites && str_ends_with($location, '.data')) {
                    throw new \League\Flysystem\UnableToWriteFile('The store cannot be written.');
                }
                parent::write($location, $contents, $config);
            }
        };
        $logger      = new NullLogger();
        $this->files = new FlysystemFileSystem(fn () => new FileStore($this->disk, 'example.com'), fn () => $logger, $this->directory);
        $reference   = &\Idno\Core\Idno::site()->filesystem();
        $this->original = $reference;
        $reference   = $this->files;
        \Idno\Core\Idno::site()->session()->logUserOn($this->user());
    }

    /**
     * Puts back the site's own file system, logs the user off and removes the temporary folder.
     */
    public function tearDown(): void
    {
        $reference = &\Idno\Core\Idno::site()->filesystem();
        $reference = $this->original;
        \Idno\Core\Idno::site()->session()->logUserOff();
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->directory, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $f) {
            $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
        }
        rmdir($this->directory);
    }

    /**
     * Stores a small file and returns a post with the given access that has the file attached.
     *
     * @param string $access The access setting to give the post: an access group id or the owner's id for a private post
     */
    private function post(string $access): GenericDataItem
    {
        $id = $this->files->storeContent('the bytes', ['filename' => 'a.txt', 'mime_type' => 'text/plain']);
        $this->assertNotEmpty($id);
        $post = new GenericDataItem();
        $post->setDatatype('link-failure-test');
        $post->setOwner($this->user());
        $post->setAccess($access);
        $post->title = 'A post with a file';
        $post->attachFile($this->files->findOne($id));

        return $post;
    }

    public function testAPrivatePostIsNotSavedWhenItsFileCannotBeLinked(): void
    {
        $post = $this->post($this->user()->getID());
        $fileId = $post->getAttachedFileIDs()[0];
        $this->disk->failMetadataWrites = true;

        $this->assertFalse($post->save(), 'a save that cannot protect its file must say so');

        $this->disk->failMetadataWrites = false;
        $this->assertEmpty(Entity::getByID((string) $post->getID()), 'and leave no post that names a file nothing ties to it');
        $this->assertEmpty($this->files->findOne($fileId)->file['attached_entity_id'] ?? null);
    }

    public function testAPrivatePostChangedWhenItsNewFileCannotBeLinkedIsNotSaved(): void
    {
        $post = $this->post($this->user()->getID());
        $this->assertNotEmpty($post->save());
        $second = $this->files->storeContent('more', ['filename' => 'b.txt', 'mime_type' => 'text/plain']);
        $post->title = 'Changed';
        $post->attachFile($this->files->findOne($second));
        $this->disk->failMetadataWrites = true;

        $this->assertFalse($post->save());

        $this->disk->failMetadataWrites = false;
        $this->assertSame('A post with a file', Entity::getByID((string) $post->getID())->title);
        $post->delete();
    }

    public function testAPublicPostIsStillSavedWhenItsFileCannotBeLinked(): void
    {
        $post = $this->post('PUBLIC');
        $this->disk->failMetadataWrites = true;

        $this->assertNotEmpty($post->save(), 'a public post shows its file to everyone anyway');

        $this->disk->failMetadataWrites = false;
        $post->delete();
    }

    public function testAnAttachmentWhoseFileIsGoneDoesNotStopAPrivatePostBeingSaved(): void
    {
        $post = $this->post($this->user()->getID());
        $fileId = $post->getAttachedFileIDs()[0];
        $this->files->findOne($fileId)->delete();

        $this->assertNotEmpty($post->save(), 'there is nothing left to protect');

        $post->delete();
    }

    public function testDeletingAFileWhileTheStoreIsDownLosesNothingAndSaysSo(): void
    {
        $id = $this->files->storeContent('keep me', ['filename' => 'a.txt', 'mime_type' => 'text/plain']);
        $file = $this->files->findOne($id);
        $this->disk->down = true;

        $this->assertFalse($file->delete(), 'a delete that did not happen says so');

        $this->disk->down = false;
        $this->assertSame('keep me', $this->files->findOne($id)->getBytes());
    }

    public function testDeletingAPostWhileTheStoreIsDownLeavesItsFilesForALaterDelete(): void
    {
        $post = $this->post('PUBLIC');
        $fileId = $post->getAttachedFileIDs()[0];
        $this->assertNotEmpty($post->save());
        $this->disk->down = true;

        $post->delete();

        $this->disk->down = false;
        $this->assertNotEmpty($this->files->findOne($fileId), 'the file is still in the store: the outage deleted nothing');
        $this->files->findOne($fileId)->delete();
    }

    public function testTheMemberIsToldWhyAPrivatePostWasNotSaved(): void
    {
        $post = $this->post($this->user()->getID());
        $this->disk->failMetadataWrites = true;
        \Idno\Core\Idno::site()->session()->flushMessages();

        $post->save();

        $this->assertNotEmpty(\Idno\Core\Idno::site()->session()->getAndFlushMessages(), 'a refused save says so on the page the form is redrawn on');
    }

    public function testAFilesystemWithNothingToLinkDoesNotStopAPrivatePostBeingSaved(): void
    {
        $inner = $this->files;
        $plain = new class ($inner) extends \Idno\Files\FileSystem {
            /**
             * Keeps the file system the test wraps.
             *
             * @param mixed $inner The file system whose files this one hands out
             */
            public function __construct(private $inner)
            {
            }

            /**
             * Looks the file up in the wrapped file system.
             *
             * @param mixed $_id The id the store gave the file
             * @return mixed The file, or a false value when there is none
             */
            public function findOne($_id)
            {
                return $this->inner->findOne($_id);
            }

            /**
             * Stores a file in the wrapped file system.
             *
             * @param string $file_path The file to store
             * @param array $metadata What to record about it
             * @param array $options Store-specific options
             * @return mixed The id the store gave the file, or false when it could not be stored
             */
            public function storeFile($file_path, $metadata, $options = [])
            {
                return $this->inner->storeFile($file_path, $metadata, $options);
            }

            /**
             * Stores content in the wrapped file system.
             *
             * @param string $content The file's bytes
             * @param array $metadata What to record about it
             * @param array $options Store-specific options
             * @return mixed The id the store gave the file, or false when it could not be stored
             */
            public function storeContent($content, $metadata, $options = [])
            {
                return $this->inner->storeContent($content, $metadata, $options);
            }
        };
        $post = $this->post($this->user()->getID());
        $reference = &\Idno\Core\Idno::site()->filesystem();
        $reference = $plain;

        $this->assertNotEmpty($post->save(), 'a store that cannot link files is not a store that failed to');

        $reference = $this->files;
        $post->delete();
    }
}
