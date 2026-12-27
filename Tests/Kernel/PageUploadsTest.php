<?php

declare(strict_types=1);

namespace Tests\Kernel;

use Idno\Http\Page\PageContext;
use Idno\Http\Page\SitePage;
use Idno\Http\Page\Upload;
use Idno\Http\Page\UploadState;
use Idno\Legacy\BarePage;
use Idno\Legacy\ControllerPage;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;

/**
 * Entities read the files of a request from the page being served, so a legacy page and a controller's page must answer alike.
 */
final class PageUploadsTest extends TestCase
{
    private string $dir;

    /** @var array<string, mixed> */
    private array $previousFiles = [];

    /**
     * Makes a temporary directory for the uploaded files and keeps the current $_FILES to put back.
     */
    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/idno-page-uploads-' . bin2hex(random_bytes(6));
        mkdir($this->dir, 0700);
        $this->previousFiles = $_FILES;
    }

    /**
     * Puts $_FILES back and removes the temporary directory and the files in it.
     */
    protected function tearDown(): void
    {
        $_FILES = $this->previousFiles;
        foreach (glob($this->dir . '/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->dir);
    }

    /**
     * Writes a file with the contents into the temporary directory.
     *
     * @param string $contents What the file holds.
     * @return string The path of the file.
     */
    private function stored(string $contents): string
    {
        $path = $this->dir . '/' . bin2hex(random_bytes(4));
        file_put_contents($path, $contents);

        return $path;
    }

    // An avatar or a photo read one way on the shell and another on a controller
    public function testALegacyPageAndAControllerPageGiveTheSameUploadsForTheSameFields(): void
    {
        $a = $this->stored('aaa');
        $b = $this->stored('bbbb');
        $_FILES = [
            'photo' => [
                'name' => ['a.jpg', 'b.jpg'],
                'type' => ['image/jpeg', 'image/png'],
                'tmp_name' => [$a, $b],
                'error' => [UPLOAD_ERR_OK, UPLOAD_ERR_OK],
                'size' => [3, 4],
            ],
            'avatar' => ['name' => '', 'type' => '', 'tmp_name' => '', 'error' => UPLOAD_ERR_NO_FILE, 'size' => 0],
        ];
        $legacy = new BarePage();
        // is_uploaded_file() is false for these, as for any path a request merely names: both pages read them as not received
        $controller = new ControllerPage(new PageContext(Request::create('/x', 'POST', [], [], $_FILES), new SitePage('Fixture\Page')));

        foreach (['photo', 'avatar'] as $field) {
            $this->assertEquals($legacy->uploads($field), $controller->uploads($field), $field);
        }
        $this->assertCount(2, $legacy->uploads('photo'));
        $this->assertSame([], $legacy->uploads('avatar'));
        $this->assertSame([UploadState::Failed, UploadState::Failed], array_map(static fn (Upload $u) => $u->state, $legacy->uploads('photo')));
    }

    // A path named in a field read as an upload, and a Micropub file fetched from an address lost
    public function testAFileTheSiteWroteItselfIsReceivedOnlyWhenAttached(): void
    {
        $_FILES = [];
        $named = $this->stored('secret');
        $page = new BarePage();
        $controller = new ControllerPage(new PageContext(Request::create('/x', 'POST', ['photo' => $named]), new SitePage('Fixture\Page')));

        $this->assertSame([], $page->uploads('photo'), 'a path in a field is no upload');
        $this->assertSame([], $controller->uploads('photo'));

        foreach ([$page, $controller] as $current) {
            $current->attachUpload('photo', Upload::serverFile($named, 'fetched.png', 'image/png'));

            $uploads = $current->uploads('photo');
            $this->assertCount(1, $uploads);
            $this->assertSame(UploadState::Received, $uploads[0]->state);
            $this->assertSame(6, $uploads[0]->size);
            $this->assertSame('image/png', $uploads[0]->type);
            $this->assertSame([], $current->uploads('video'));
        }
    }
}
