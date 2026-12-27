<?php

declare(strict_types=1);

namespace IdnoPlugins\Photo\Tests;

use Idno\Core\Idno;
use IdnoPlugins\Photo\Photo;

/**
 * Each picture of a photo post keeps the alt text its author gave it. A post with several pictures that gave them all one text, or lost the text
 * of the first when a second was added, would describe the wrong picture to someone who cannot see it.
 */
final class PhotoAltTextTest extends \Tests\IdnoTestCase
{
    /** A 1x1 PNG. */
    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';

    private mixed $previousPage = null;
    /** @var list<string> */
    private array $temporary = [];

    /** Signs in as an administrator and remembers the current page so tearDown can put it back. */
    protected function setUp(): void
    {
        $this->previousPage = Idno::site()->currentPage();
        $this->swapUser($this->admin());
    }

    /** Restores the current page, deletes the temporary picture files and discards queued session messages. */
    protected function tearDown(): void
    {
        Idno::site()->setCurrentPage($this->previousPage ?: new \Idno\Legacy\BarePage());
        array_map(static fn (string $path) => is_file($path) && unlink($path), $this->temporary);
        Idno::site()->session()->getAndFlushMessages();
    }

    /** A page that is the photo form sent with these pictures chosen (by name) and these other fields. */
    private function form(array $pictures, array $fields): void
    {
        $page = new \Idno\Legacy\BarePage();
        $page->setInput('title', 'Two views');
        $page->setInput('access', 'PUBLIC');
        foreach ($fields as $name => $value) {
            $page->setInput($name, $value);
        }
        foreach ($pictures as $n => $name) {
            $path = tempnam(sys_get_temp_dir(), 'idno-photo-') ?: '';
            file_put_contents($path, base64_decode(self::PNG) . str_repeat('x', $n));
            $this->temporary[] = $path;
            $page->attachUpload('photo', \Idno\Http\Page\Upload::serverFile($path, $name, 'image/png'));
        }
        Idno::site()->setCurrentPage($page);
    }

    // The alt text of each picture is its own, survives an edit that adds a picture, can be changed and removed, and is what other servers are told
    public function testEachPictureKeepsItsOwnAltTextThroughEditsAndOtherServersGetIt(): void
    {
        $this->form(['hill.png', 'sea.png'], ['photo_alt' => ["A green hill\nunder cloud", '  ']]);
        $post = new Photo();
        $this->assertTrue($post->saveDataFromInput());
        try {
            [$hill, $sea] = $post->getAttachments();
            $this->assertSame('A green hill under cloud', $post->altFor($hill), 'kept as one line of plain text');
            $this->assertSame('', $post->altFor($sea), 'a picture with none has none: the first one\'s is not shared');

            // The edit form sends the text of each stored picture under the file's id, and one for the picture added now
            $this->form(['boat.png'], ['attachment_alt' => [(string) $sea['_id'] => 'Grey sea'], 'photo_alt' => ['A red boat']]);
            $this->assertTrue($post->saveDataFromInput());
            $stored = Photo::getByID($post->getID());
            $alts = array_map(static fn (array $attachment): string => $stored->altFor($attachment), $stored->getAttachments());
            $this->assertSame(['A green hill under cloud', 'Grey sea', 'A red boat'], $alts, 'a picture the form did not name keeps its text');

            $object = $stored->asActivityPubObject(['content' => '']);
            $this->assertSame(['A green hill under cloud', 'Grey sea', 'A red boat'], array_column($object['attachment'], 'name'));
            $this->assertSame($alts, array_column($stored->asAtProtoSource([])['images'], 'alt'));

            // Emptied in the form, the text is gone, and the picture goes out with no name
            $this->form([], ['attachment_alt' => [(string) $hill['_id'] => '']]);
            $this->assertTrue($post->saveDataFromInput());
            $object = Photo::getByID($post->getID())->asActivityPubObject(['content' => '']);
            $this->assertArrayNotHasKey('name', $object['attachment'][0]);
            $this->assertSame('Grey sea', $object['attachment'][1]['name']);
        } finally {
            $post->delete();
        }
    }
}
