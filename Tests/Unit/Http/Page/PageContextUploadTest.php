<?php

declare(strict_types=1);

namespace Tests\Unit\Http\Page;

use Idno\Http\Page\PageContext;
use Idno\Http\Page\SitePage;
use Idno\Http\Page\Upload;
use Idno\Http\Page\UploadState;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;

/** How the page context reports an uploaded file: whether one was chosen, why a refused one failed, its size, and the name it keeps. */
final class PageContextUploadTest extends TestCase
{
    private string $dir;

    /** Makes an empty directory for the files the tests store. */
    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/idno-upload-test-' . bin2hex(random_bytes(8));
        mkdir($this->dir, 0700);
    }

    /** Deletes the stored files and the directory. */
    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->dir);
    }

    /** Writes a file with this content into the test directory and returns its path. */
    private function stored(string $contents = 'hello'): string
    {
        $path = $this->dir . '/' . bin2hex(random_bytes(4));
        file_put_contents($path, $contents);

        return $path;
    }

    /**
     * Builds a page context for a request that carries these uploaded files.
     *
     * @param array<string, mixed> $files The files of the request, by field name.
     */
    private function context(array $files, string $method = 'POST'): PageContext
    {
        return new PageContext(Request::create('/x', $method, [], [], $files), new SitePage('Fixture\Page'));
    }

    // An import with nothing chosen must say so, not fail
    public function testAFieldWithNoFileIsMissing(): void
    {
        $upload = $this->context([])->file('import');

        $this->assertSame(UploadState::Missing, $upload->state);
        $this->assertFalse($upload->received());
    }

    // The "larger than this server accepts" message must be shown for both of PHP's size refusals
    public function testAFileOverTheServersLimitIsTooLarge(): void
    {
        foreach ([UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE] as $code) {
            $file = new UploadedFile($this->stored(), 'big.xml', null, $code, true);

            $this->assertSame(UploadState::TooLarge, $this->context(['import' => $file])->file('import')->state, 'error ' . $code);
        }
    }

    // A person who sees "we couldn't open the file" when the disk is full or the upload was cut off
    public function testAnInterruptedUploadFails(): void
    {
        foreach ([UPLOAD_ERR_PARTIAL, UPLOAD_ERR_NO_TMP_DIR, UPLOAD_ERR_CANT_WRITE, UPLOAD_ERR_EXTENSION] as $code) {
            $file = new UploadedFile($this->stored(), 'x.xml', null, $code, true);

            $this->assertSame(UploadState::Failed, $this->context(['import' => $file])->file('import')->state, 'error ' . $code);
        }
    }

    // A path a request names in a field must never be read as an upload (it would read any file the server can)
    public function testAFileNotUploadedThroughHttpFails(): void
    {
        $notUploaded = new UploadedFile($this->stored(), 'passwd', null, UPLOAD_ERR_OK, false);

        $upload = $this->context(['import' => $notUploaded])->file('import');

        $this->assertSame(UploadState::Failed, $upload->state);
        $this->assertSame('', $upload->path);
    }

    // import[]=x (a list) must be "nothing chosen", not a TypeError
    public function testAListOfFilesUnderTheNameIsMissing(): void
    {
        $one = new UploadedFile($this->stored(), 'a.xml', null, UPLOAD_ERR_OK, true);
        $two = new UploadedFile($this->stored(), 'b.xml', null, UPLOAD_ERR_OK, true);

        $this->assertSame(UploadState::Missing, $this->context(['import' => [$one, $two]])->file('import')->state);
    }

    // The size is read from the file, and the path is the temporary file
    public function testAReceivedFileCarriesItsPathAndItsSizeOnDisk(): void
    {
        $path = $this->stored('twelve bytes');
        $file = new UploadedFile($path, 'export.xml', null, UPLOAD_ERR_OK, true);

        $upload = $this->context(['import' => $file])->file('import');

        $this->assertTrue($upload->received());
        $this->assertSame($path, $upload->path);
        $this->assertSame(12, $upload->size);
        $this->assertSame('export.xml', $upload->name);
    }

    // A file that vanished between PHP receiving it and the page reading it is a failure, not a size of 0 received
    public function testAReceivedFileThatCannotBeReadFails(): void
    {
        $path = $this->stored();
        $file = new UploadedFile($path, 'x.xml', null, UPLOAD_ERR_OK, true);
        unlink($path);

        $this->assertSame(UploadState::Failed, $this->context(['import' => $file])->file('import')->state);
    }


    // A form posted with the file input left empty: PHP sends the raw entry, which Symfony turns into no file. "Nothing chosen", not "failed"
    public function testAnEmptyFileInputAsPhpSendsItIsMissing(): void
    {
        $raw = ['import' => ['name' => '', 'type' => '', 'tmp_name' => '', 'error' => UPLOAD_ERR_NO_FILE, 'size' => 0]];

        $this->assertSame(UploadState::Missing, $this->context($raw)->file('import')->state);
    }

    // The photo form sends ten empty photo[] slots: they must be "no files", so a new photo post says a photo is needed instead of failing on a phantom file
    public function testEmptySlotsOfAFileListAreNoFiles(): void
    {
        $slots = ['name' => ['', ''], 'type' => ['', ''], 'tmp_name' => ['', ''], 'error' => [UPLOAD_ERR_NO_FILE, UPLOAD_ERR_NO_FILE], 'size' => [0, 0]];

        $this->assertSame([], $this->context(['photo' => $slots])->files('photo'));
    }

    // A GET or PUT carries no files, whatever its Content-Length
    public function testARequestThatIsNotAFormPostHasNoFile(): void
    {
        foreach (['GET', 'PUT'] as $method) {
            $this->assertSame(UploadState::Missing, $this->context([], $method)->file('import')->state, $method);
        }
    }

    // An empty file is received with size 0: the page decides what it means
    public function testAZeroByteFileIsReceivedWithSizeZero(): void
    {
        $file = new UploadedFile($this->stored(''), 'empty.xml', null, UPLOAD_ERR_OK, true);

        $upload = $this->context(['import' => $file])->file('import');

        $this->assertTrue($upload->received());
        $this->assertSame(0, $upload->size);
    }

    /**
     * @return array<string, array{0: string, 1: string}> Each file name a client sent, named by what is odd about it, and the name the page keeps.
     */
    public static function names(): array
    {
        return [
            'a plain name' => ['export.xml', 'export.xml'],
            'a path up the tree' => ['../../etc/passwd', 'passwd'],
            'a windows path' => ['C:\\Users\\me\\export.xml', 'export.xml'],
            'a mixed path' => ['a/b\\c.xml', 'c.xml'],
            'a line break and NUL' => ["pa\r\nss\x00wd", 'passwd'],
            'controls that make dots of a name' => [".\x01.", ''],
            'only dots' => ['..', ''],
            'only spaces' => ['   ', ''],
            'nothing' => ['', ''],
            'a C1 control' => ["a\u{0085}b.xml", 'ab.xml'],
            'a direction override' => ["a\u{202E}b.xml", 'ab.xml'],
            'a direction isolate' => ["a\u{2066}b.xml", 'ab.xml'],
            'a line separator' => ["a\u{2028}b.xml", 'ab.xml'],
            'invalid UTF-8' => ["a\xFFb.xml", 'a?b.xml'],
        ];
    }

    // An upload stored under ../x, a name that is a path, or one with a line break or a text-reversing character in a message
    /**
     * Checks that the name kept for an upload is only a label: no path, no control or direction characters.
     *
     * @dataProvider names
     */
    public function testTheNameKeptIsALabelAndNeverAPath(string $sent, string $kept): void
    {
        // (a name Symfony itself would cut at a slash is given through a subclass-free route: the client name is what PHP sent)
        $file = new UploadedFile($this->stored(), $sent, null, UPLOAD_ERR_OK, true);

        $this->assertSame($kept, $this->context(['import' => $file])->file('import')->name);
    }

    // A name of a thousand characters in a log line, a header or a column
    public function testALongNameIsCutOnACharacterBoundary(): void
    {
        $file = new UploadedFile($this->stored(), str_repeat("\u{00E9}", 1000) . '.xml', null, UPLOAD_ERR_OK, true);

        $name = $this->context(['import' => $file])->file('import')->name;

        $this->assertLessThanOrEqual(255, strlen($name));
        $this->assertTrue(mb_check_encoding($name, 'UTF-8'));
    }

    // A photo post with one bad file of three must see each file's own state, not one answer for the lot
    public function testEachFileOfAListIsItsOwnUploadWithItsOwnState(): void
    {
        $good = new UploadedFile($this->stored('abc'), 'a.jpg', 'image/jpeg', UPLOAD_ERR_OK, true);
        $big = new UploadedFile($this->stored(), 'b.jpg', 'image/jpeg', UPLOAD_ERR_INI_SIZE, true);
        $other = new UploadedFile($this->stored('abcd'), 'c.jpg', 'image/jpeg', UPLOAD_ERR_OK, true);

        $uploads = $this->context(['photo' => [$good, $big, $other]])->files('photo');

        $this->assertSame([UploadState::Received, UploadState::TooLarge, UploadState::Received], array_map(static fn ($u) => $u->state, $uploads));
        $this->assertSame([3, 0, 4], array_map(static fn ($u) => $u->size, $uploads));
        $this->assertSame(UPLOAD_ERR_INI_SIZE, $uploads[1]->error);
    }

    // One file under the name is a list of one, and nothing chosen is an empty list (a new photo post then says no file was sent)
    public function testASingleFileIsAListOfOneAndNoFileIsAnEmptyList(): void
    {
        $file = new UploadedFile($this->stored(), 'a.jpg', null, UPLOAD_ERR_OK, true);

        $this->assertCount(1, $this->context(['photo' => $file])->files('photo'));
        $this->assertSame([], $this->context([])->files('photo'));
    }

    // A Micropub photo given by address is attached once and read back once, after the files the request itself carried: lost, it makes a post with
    // no photo; counted twice, a post with the same photo twice
    public function testAnAttachedUploadIsReturnedOnceWithTheRequestsFiles(): void
    {
        $sent = new UploadedFile($this->stored('sent'), 'sent.jpg', null, UPLOAD_ERR_OK, true);
        $context = $this->context(['photo' => $sent]);
        $fetched = Upload::serverFile($this->stored('fetched'), 'fetched.jpg', 'image/jpeg');

        $context->attachUpload('photo', $fetched);
        $context->attachUpload('other', Upload::serverFile($this->stored('x'), 'x.jpg', 'image/jpeg'));

        $photos = $context->files('photo');
        $this->assertCount(2, $photos);
        $this->assertSame('sent.jpg', $photos[0]->name);
        $this->assertSame($fetched, $photos[1]);
        $this->assertCount(1, $context->files('other'));
        // (the single file of a field is the request's own: an attached one is never read as it)
        $this->assertSame('sent.jpg', $context->file('photo')->name);
        $this->assertSame([], $context->files('absent'));
    }

    // A client's type with a line break, a script or a parameter must not reach a stored file's metadata
    public function testTheDeclaredTypeIsKeptOnlyWhenItIsAMediaType(): void
    {
        $cases = [
            'image/JPEG' => 'image/jpeg',
            'image/jpeg; charset=binary' => 'image/jpeg',
            "image/png\r\nX-Evil: 1" => '',
            '<script>alert(1)</script>' => '',
            'noslash' => '',
            'a/b/c' => '',
            'audio/x-m4a' => 'audio/x-m4a',
            'image/' . str_repeat('a', 300) => '',
        ];
        foreach ($cases as $sent => $kept) {
            $file = new UploadedFile($this->stored(), 'x', $sent, UPLOAD_ERR_OK, true);

            $this->assertSame($kept, $this->context(['f' => $file])->file('f')->type, $sent);
        }
    }
}
