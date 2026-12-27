<?php

declare(strict_types=1);

namespace IdnoPlugins\Photo\Tests;

use Idno\Core\Idno;
use IdnoPlugins\Photo\Photo;

/**
 * A photo is stored under a name the site makes up, never the name it had on the member's device: that name is in the picture's public address, and two
 * pictures of one post that share a name (every camera has an IMG_0001) would otherwise share one set of thumbnails.
 */
final class PhotoStoredNameTest extends \Tests\IdnoTestCase
{
    private mixed $previousPage = null;

    /** @var list<string> */
    private array $temporary = [];

    /**
     * Remembers the current page and signs in as an administrator.
     */
    protected function setUp(): void
    {
        $this->previousPage = Idno::site()->currentPage();
        $this->swapUser($this->admin());
    }

    /**
     * Puts the page back and deletes the temporary picture files.
     */
    protected function tearDown(): void
    {
        Idno::site()->setCurrentPage($this->previousPage ?: new \Idno\Legacy\BarePage());
        foreach ($this->temporary as $path) {
            if (is_file($path)) {
                unlink($path);
            }
        }
        Idno::site()->session()->getAndFlushMessages();
    }

    /** A PNG large enough to get a small thumbnail. */
    private function picture(int $shade): string
    {
        $path = tempnam(sys_get_temp_dir(), 'idno-photo-') ?: '';
        $image = imagecreatetruecolor(300, 240);
        imagefilledrectangle($image, 0, 0, 300, 240, imagecolorallocate($image, $shade, 120, 200));
        imagepng($image, $path);
        $this->temporary[] = $path;

        return $path;
    }

    // Two pictures sent under the same name are both kept, each with its own thumbnail, and the name they were sent under is in no address
    public function testPicturesAreStoredUnderNamesOfTheSitesOwn(): void
    {
        $page = new \Idno\Legacy\BarePage();
        $page->setInput('title', 'Two pictures');
        $page->setInput('access', 'PUBLIC');
        // The second says it is a JPEG and is a PNG: the stored name follows what the file is
        $page->attachUpload('photo', \Idno\Http\Page\Upload::serverFile($this->picture(40), 'family-holiday.png', 'image/png'));
        $page->attachUpload('photo', \Idno\Http\Page\Upload::serverFile($this->picture(90), 'family-holiday.png', 'image/jpeg'));
        Idno::site()->setCurrentPage($page);

        $post = new Photo();
        $this->assertTrue($post->saveDataFromInput());
        try {
            $attachments = $post->getAttachments();
            $this->assertCount(2, $attachments);

            $names = array_map(static fn (array $attachment): string => (string) $attachment['filename'], $attachments);
            $this->assertCount(2, array_unique($names), 'each picture has a name of its own');

            $thumbnails = [];
            foreach ($attachments as $attachment) {
                $name = (string) $attachment['filename'];
                $this->assertStringNotContainsString('family-holiday', $name . ' ' . $attachment['url']);
                $this->assertStringEndsWith('.png', $name);
                $this->assertNotEmpty($post->thumbs_small[$name]['id'] ?? '', 'the picture has a thumbnail');
                $thumbnails[] = $post->thumbs_small[$name]['id'];
                $this->assertStringNotContainsString('family-holiday', $post->thumbnailUrl('small', $name));
            }
            $this->assertCount(2, array_unique($thumbnails), 'and the thumbnail is its own');
        } finally {
            $post->delete();
        }
    }
}
