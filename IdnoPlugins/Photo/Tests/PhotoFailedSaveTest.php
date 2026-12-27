<?php

declare(strict_types=1);

namespace IdnoPlugins\Photo\Tests;

use Idno\Core\Idno;
use IdnoPlugins\Photo\Photo;

/**
 * A photo post whose final save fails leaves no files behind: the picture and its thumbnails were already stored when the save was refused, and nothing
 * points at them, so each failed attempt would otherwise keep them on the site for good.
 */
final class PhotoFailedSaveTest extends \Tests\IdnoTestCase
{
    /** A 1x1 PNG. */
    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';

    private mixed $previousPage = null;
    private string $temporary = '';

    /** Signs in as an administrator, remembers the current page and writes a temporary PNG to upload. */
    protected function setUp(): void
    {
        $this->previousPage = Idno::site()->currentPage();
        $this->swapUser($this->admin());
        $this->temporary = tempnam(sys_get_temp_dir(), 'idno-photo-') ?: '';
        file_put_contents($this->temporary, base64_decode(self::PNG));
    }

    /** Restores the current page, deletes the temporary PNG and discards queued session messages. */
    protected function tearDown(): void
    {
        Idno::site()->setCurrentPage($this->previousPage ?: new \Idno\Legacy\BarePage());
        if (is_file($this->temporary)) {
            unlink($this->temporary);
        }
        Idno::site()->session()->getAndFlushMessages();
    }

    /** Counts the stored files (with a .file name) under the upload path. */
    private function files(): int
    {
        $files = 0;
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator((string) Idno::site()->config()->uploadpath, \FilesystemIterator::SKIP_DOTS)) as $file) {
            $files += str_ends_with($file->getFilename(), '.file') ? 1 : 0;
        }

        return $files;
    }

    /** A new photo post, with the current page set to a form that uploads the temporary PNG with a title and public access. */
    private function newPhoto(): Photo
    {
        $page = new \Idno\Legacy\BarePage();
        $page->setInput('title', 'A picture');
        $page->setInput('access', 'PUBLIC');
        $page->attachUpload('photo', \Idno\Http\Page\Upload::serverFile($this->temporary, 'picture.png', 'image/png'));
        Idno::site()->setCurrentPage($page);

        return new Photo();
    }

    public function testAPostThatCannotBeSavedLeavesNoStoredFiles(): void
    {
        $before = $this->files();
        $post = $this->newPhoto();
        $veto = static function ($event): void {
            if ($event->data()['object'] instanceof Photo) {
                $event->setResponse(false);
            }
        };
        Idno::site()->events()->addListener('save', $veto);
        try {
            $saved = $post->saveDataFromInput();
        } finally {
            Idno::site()->events()->removeListener('save', $veto);
        }

        $this->assertFalse($saved);
        $this->assertSame($before, $this->files(), 'the picture and its thumbnails were removed again');
    }

    public function testAPostThatIsSavedKeepsItsFiles(): void
    {
        $before = $this->files();
        $post = $this->newPhoto();

        $this->assertTrue($post->saveDataFromInput());
        try {
            $this->assertGreaterThan($before, $this->files());
        } finally {
            $post->delete();
        }
    }

    // A failed edit of a published photo post leaves the picture the post already had in place, and drops only the new one
    public function testAFailedEditKeepsTheFilesTheStoredPostHad(): void
    {
        $post = $this->newPhoto();
        $this->assertTrue($post->saveDataFromInput());
        try {
            $firstId = (string) $post->getAttachments()[0]['_id'];
            $before = $this->files();

            $other = tempnam(sys_get_temp_dir(), 'idno-photo-') ?: '';
            file_put_contents($other, base64_decode(self::PNG) . 'x');
            $page = new \Idno\Legacy\BarePage();
            $page->setInput('title', 'A picture');
            $page->attachUpload('photo', \Idno\Http\Page\Upload::serverFile($other, 'second.png', 'image/png'));
            Idno::site()->setCurrentPage($page);
            $veto = static function ($event): void {
                if ($event->data()['object'] instanceof Photo) {
                    $event->setResponse(false);
                }
            };
            Idno::site()->events()->addListener('save', $veto);
            try {
                $saved = $post->saveDataFromInput();
            } finally {
                Idno::site()->events()->removeListener('save', $veto);
                unlink($other);
            }

            $this->assertFalse($saved);
            $this->assertNotEmpty(\Idno\Entities\File::getByID($firstId), 'the first picture is still stored');
            $this->assertSame($before, $this->files(), 'and the picture of the failed edit was removed');
        } finally {
            $post->delete();
        }
    }
}
