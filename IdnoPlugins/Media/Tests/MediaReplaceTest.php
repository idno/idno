<?php

declare(strict_types=1);

namespace IdnoPlugins\Media\Tests;

use Idno\Core\Idno;
use Idno\Entities\File;
use IdnoPlugins\Media\Media;

/**
 * Replacing the file of an audio or video post must not cost the member the file they had: when the post cannot be saved, the old file is
 * still served and the new one is not left behind.
 */
final class MediaReplaceTest extends \Tests\IdnoTestCase
{
    private ?Media $post = null;
    private mixed $previousPage = null;
    private string $temporary = '';

    /** Remembers the current page and acts as the administrator, with a scratch file for the upload. */
    protected function setUp(): void
    {
        $this->previousPage = Idno::site()->currentPage();
        $this->swapUser($this->admin());
        $this->temporary = tempnam(sys_get_temp_dir(), 'idno-media-') ?: '';
    }

    /** Puts the current page back, deletes the post and the scratch file, and clears the session's messages. */
    protected function tearDown(): void
    {
        Idno::site()->setCurrentPage($this->previousPage ?: new \Idno\Legacy\BarePage());
        if ($this->post !== null) {
            $this->post->delete();
        }
        if ($this->temporary !== '' && is_file($this->temporary)) {
            unlink($this->temporary);
        }
        Idno::site()->session()->getAndFlushMessages();
    }

    /** Store a file with the given name and return it. */
    private function storedFile(string $name): object
    {
        $path = tempnam(sys_get_temp_dir(), 'idno-media-seed-') ?: '';
        file_put_contents($path, 'old recording');
        $file = File::createFromFile($path, $name, 'audio/mpeg', true);
        unlink($path);
        $this->assertNotEmpty($file);

        return $file;
    }

    /**
     * Save the post with the given file as its replacement upload and report whether the save went through. With `$fileVanishes` the upload is
     * removed first, so the site cannot store it.
     */
    private function replaceWith(string $name, bool $fileVanishes = false): bool
    {
        file_put_contents($this->temporary, 'new recording');
        $page = new \Idno\Legacy\BarePage();
        $page->setInput('title', 'Renamed');
        $page->attachUpload('media', \Idno\Http\Page\Upload::serverFile($this->temporary, $name, 'audio/mpeg'));
        if ($fileVanishes) {
            // The upload arrived, but the site cannot store it
            unlink($this->temporary);
        }
        Idno::site()->setCurrentPage($page);

        return $this->post->saveDataFromInput();
    }

    /** Save a post that has a stored file, and return the id of that file. */
    private function postWithAFile(): string
    {
        $old = $this->storedFile('before.mp3');
        $this->post = new Media();
        $this->post->title = 'Earlier recording';
        $this->post->media_type = 'audio/mpeg';
        $this->post->setAccess('PUBLIC');
        $this->post->attachFile($old);
        $this->assertNotFalse($this->post->save(true));

        return (string) $old->file["_id"];
    }

    /** Count the files in the upload folder. */
    private function countFiles(): int
    {
        $files = 0;
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator((string) Idno::site()->config()->uploadpath, \FilesystemIterator::SKIP_DOTS)) as $file) {
            $files += str_ends_with($file->getFilename(), ".file") ? 1 : 0;
        }

        return $files;
    }

    // The old file is deleted only once the replacement saved: a veto of the save leaves the old file served and no new file behind
    public function testAReplacementWhoseSaveFailsKeepsTheOldFileAndLeavesNoNewOne(): void
    {
        $oldId = $this->postWithAFile();
        $before = $this->countFiles();
        $veto = static function ($event): void {
            if ($event->data()['object'] instanceof Media) {
                $event->setResponse(false);
            }
        };
        Idno::site()->events()->addListener('save', $veto);
        try {
            $saved = $this->replaceWith('after.mp3');
        } finally {
            Idno::site()->events()->removeListener('save', $veto);
        }

        $this->assertFalse($saved);
        $this->assertNotEmpty(File::getByID($oldId), 'the old file is still stored');
        $this->assertSame($before, $this->countFiles(), 'and the new file was removed');
        $stored = Media::getByID((string) $this->post->getID());
        $this->assertSame($oldId, (string) $stored->getAttachments()[0]['_id'], 'the stored post still points at the old file');
    }

    // A replacement that saves removes the old file
    public function testAReplacementThatSavesRemovesTheOldFile(): void
    {
        $oldId = $this->postWithAFile();

        $this->assertTrue($this->replaceWith('after.mp3'));

        $this->assertFalse(File::getByID($oldId), 'the old file is gone');
        $stored = Media::getByID((string) $this->post->getID());
        $this->assertCount(1, $stored->getAttachments());
        $this->assertNotSame($oldId, (string) $stored->getAttachments()[0]['_id']);
    }

    // A stored post given a file that is not audio or video is refused as a whole: the other edits are not saved either
    public function testAFileOfTheWrongKindRefusesTheWholeSaveOfAStoredPost(): void
    {
        $oldId = $this->postWithAFile();

        $this->assertFalse($this->replaceWith('notes.txt'));

        $this->assertSame('Earlier recording', Media::getByID((string) $this->post->getID())->title);
        $this->assertNotEmpty(File::getByID($oldId));
        Idno::site()->session()->getAndFlushMessages();
    }

    // A stored post whose new file cannot be stored is refused as a whole: the rename is not published next to the old file
    public function testAFileThatCannotBeStoredRefusesTheWholeSaveOfAStoredPost(): void
    {
        $oldId = $this->postWithAFile();

        $this->assertFalse($this->replaceWith('after.mp3', true));

        $this->assertSame('Earlier recording', Media::getByID((string) $this->post->getID())->title);
        $this->assertNotEmpty(File::getByID($oldId));
        Idno::site()->session()->getAndFlushMessages();
    }

    // An edit of a post that is not marked published (copied from 1.x, say) keeps the new file the saved post points at
    public function testAnEditOfAPostThatIsNotPublishedKeepsItsNewFile(): void
    {
        $oldId = $this->postWithAFile();
        $this->post->setPublishStatus('draft');
        $this->assertNotFalse($this->post->save(true));

        $this->replaceWith('after.mp3');

        $stored = Media::getByID((string) $this->post->getID());
        $this->assertSame('Renamed', $stored->title);
        $this->assertNotEmpty(File::getByID((string) $stored->getAttachments()[0]['_id']), 'the file the saved post points at is still stored');
        $this->assertNotSame($oldId, (string) $stored->getAttachments()[0]['_id']);
    }
}
