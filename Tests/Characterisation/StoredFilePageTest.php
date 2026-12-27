<?php

declare(strict_types=1);

namespace Tests\Characterisation;

use Idno\Http\Page\HttpDate;

/**
 * The page of a stored file (`/file/<id>` and `/file/<id>/<name>`) over HTTP: who is given each seeded file, a range, a HEAD, a conditional request, an
 * XHR request, the spellings of the address it answers, and the headers that keep an uploaded file from being run as a page of the site. The files and
 * viewers are `FileSiteCase`'s. The rules a request decides alone (how a range is read, which types are shown, how a download is named, the caching
 * profiles) are held by `Tests\Unit\Http\Controller\File\FileControllerTest` and `ByteRangeTest`; who may have a file by what it is attached to, by
 * `Tests\Kernel\LegacyStoredFilesTest`.
 */
final class StoredFilePageTest extends FileSiteCase
{
    protected const SHARED_SITE = true;

    private const MISSING = '/file/00000000000000000000000000000000';

    /**
     * Stores the files, with their different access settings, that the tests ask for.
     */
    protected function seedSharedSite(): void
    {
        $this->seedFiles();
    }

    /** A private post's picture must not reach anyone the post is hidden from, and an archive of the site no one but an administrator. */
    public function testEachViewerIsGivenWhatTheFilesAccessAllows(): void
    {
        $given = [
            ['image', 'visitor', 200], ['image', 'admin', 200], ['pdf', 'visitor', 200], ['html', 'visitor', 200],
            ['attached-public', 'visitor', 200], ['attached-site', 'visitor', 404], ['attached-site', 'member', 200],
            ['attached-owner', 'visitor', 404], ['attached-owner', 'member', 404], ['attached-owner', 'owner', 200], ['attached-owner', 'admin', 200],
            ['attached-draft', 'visitor', 404], ['attached-draft', 'member', 404], ['attached-draft', 'owner', 200], ['attached-draft', 'admin', 200],
            ['restricted', 'visitor', 403], ['restricted', 'member', 403], ['restricted', 'owner', 403], ['restricted', 'admin', 200],
            ['site-export', 'visitor', 403], ['site-export', 'admin', 200],
            ['recorded', 'visitor', 403], ['recorded', 'member', 403], ['recorded', 'admin', 200],
        ];
        foreach ($given as [$file, $viewer, $status]) {
            $answer = $this->site()->request('GET', $this->fileAddress($file, '/x.bin'), $this->asViewer($viewer));
            $this->assertSame($status, $answer->status, $viewer . ' ' . $file);
            if ($status === 200) {
                $this->assertSame(self::bytes(), $answer->body, $viewer . ' ' . $file);
            } else {
                $this->assertStringNotContainsString(substr(self::bytes(), 0, 10), $answer->body, $viewer . ' ' . $file);
                $this->assertNull($answer->header('Content-Disposition'), $viewer . ' ' . $file . ': nothing names the file');
            }
            if ($status === 403) {
                $this->assertSame(['private, no-store'], $answer->lines('cache-control'), $viewer . ' ' . $file . ': no cache keeps the refusal');
            }
        }
    }

    /** A signed API request acts as its member: Bob's private file is his, and his signed request is refused an archive. */
    public function testASignedApiRequestActsAsItsMember(): void
    {
        $key = $this->bobsKey();
        $address = $this->fileAddress('attached-owner');
        $answer = $this->site()->request('GET', $address, self::signedHeadersFor('bob', $key, $address));
        $this->assertSame(200, $answer->status);
        $this->assertSame(self::bytes(), $answer->body);

        $restricted = $this->fileAddress('restricted');
        $this->assertSame(403, $this->site()->request('GET', $restricted, self::signedHeadersFor('bob', $key, $restricted))->status);
    }

    /** An administrator's SIGNED request is an API request, and an API request is never an administrator: an archive is refused. */
    public function testASignedRequestOfAnAdministratorIsRefusedAnArchive(): void
    {
        $address = $this->fileAddress('restricted');
        $answer = $this->site()->request('GET', $address, self::signedHeadersFor('ada', $this->storedKeyOf('ada'), $address));

        $this->assertSame(403, $answer->status);
        $this->assertSame('', $answer->body);
        $this->assertSame(['private, no-store'], $answer->lines('cache-control'));
    }

    /**
     * A file of a post the viewer may not read is a file that is not there, for every request and requester, a conditional one and an XHR one too:
     * nothing in the answer tells someone guessing addresses that the file exists.
     */
    public function testAHiddenFileIsAMissingFileForEveryRequest(): void
    {
        $date = HttpDate::format(self::WRITTEN);
        $requests = [
            ['GET', []], ['HEAD', []], ['GET', ['Range' => 'bytes=0-9']], ['GET', ['Range' => 'bytes=999999-']],
            ['GET', ['If-Modified-Since' => $date]], ['HEAD', ['If-Modified-Since' => $date]], ['GET', ['X-Requested-With' => 'XMLHttpRequest']],
            ['GET', ['X-Requested-With' => 'XMLHttpRequest', 'If-Modified-Since' => $date]],
        ];
        $hidden = [['visitor', 'attached-owner'], ['visitor', 'attached-draft'], ['visitor', 'attached-site'], ['member', 'attached-owner'], ['member', 'attached-draft']];
        foreach ($requests as [$method, $headers]) {
            $absent = [];
            foreach (['visitor', 'member'] as $viewer) {
                $absent[$viewer] = $this->site()->request($method, self::MISSING, $this->asViewer($viewer, $headers));
            }
            foreach ($hidden as [$viewer, $file]) {
                $why = $viewer . ' ' . $file . ' ' . $method . ' ' . json_encode($headers);
                $answer = $this->site()->request($method, '/file/' . $this->seedFiles()[$file], $this->asViewer($viewer, $headers));
                $this->assertSame(404, $answer->status, $why);
                $this->assertSame(strlen($absent[$viewer]->body), strlen($answer->body), $why);
                $this->assertStringNotContainsString(substr(self::bytes(), 0, 10), $answer->body, $why);
                foreach (['Content-Type', 'Content-Disposition', 'Content-Range', 'Accept-Ranges', 'Last-Modified', 'Expires', 'Content-Security-Policy'] as $header) {
                    $this->assertSame($absent[$viewer]->header($header), $answer->header($header), $why . ' ' . $header);
                }
            }
        }
    }

    /** A player that seeks asks for a range: it is sent exactly those bytes, and a range past the end is refused with the size and no body. */
    public function testARangeIsSentAsItsBytesOrRefused(): void
    {
        $ranges = [
            ['image', 'visitor', 'bytes=0-9', 206, 'bytes 0-9/300', substr(self::bytes(), 0, 10)],
            ['image', 'visitor', 'bytes=290-9999', 206, 'bytes 290-299/300', substr(self::bytes(), 290)],
            ['image', 'visitor', 'bytes=-5', 206, 'bytes 295-299/300', substr(self::bytes(), -5)],
            ['image', 'visitor', 'bytes=0-4,10-14', 200, null, self::bytes()],
            ['image', 'visitor', 'bytes=999999-', 416, 'bytes */300', ''],
            ['attached-owner', 'owner', 'bytes=0-9', 206, 'bytes 0-9/300', substr(self::bytes(), 0, 10)],
            ['restricted', 'admin', 'bytes=-5', 206, 'bytes 295-299/300', substr(self::bytes(), -5)],
            ['restricted', 'visitor', 'bytes=0-9', 403, null, ''],
            ['restricted', 'visitor', 'bytes=999999-', 403, null, ''],
        ];
        foreach ($ranges as [$file, $viewer, $range, $status, $contentRange, $body]) {
            $why = $viewer . ' ' . $file . ' ' . $range;
            $answer = $this->site()->request('GET', $this->fileAddress($file, '/x.bin'), $this->asViewer($viewer, ['Range' => $range]));
            $this->assertSame($status, $answer->status, $why);
            $this->assertSame($contentRange, $answer->header('Content-Range'), $why);
            $this->assertSame($body, $answer->body, $why);
            if ($status === 416) {
                $this->assertSame('0', $answer->header('Content-Length'), $why . ': the refusal says it has no body');
            }
        }
    }

    /** A HEAD says what a GET would send, without the body: the length, the range, the refusal. */
    public function testAHeadAnswersAsAGetWouldWithNoBody(): void
    {
        $heads = [
            ['image', 'visitor', [], 200, '300'], ['image', 'visitor', ['Range' => 'bytes=0-9'], 206, '10'],
            ['image', 'visitor', ['Range' => 'bytes=999999-'], 416, '0'], ['attached-owner', 'owner', [], 200, '300'],
            ['restricted', 'admin', [], 200, '300'], ['restricted', 'visitor', [], 403, null], ['restricted', 'visitor', ['Range' => 'bytes=0-9'], 403, null],
        ];
        foreach ($heads as [$file, $viewer, $headers, $status, $length]) {
            $why = $viewer . ' ' . $file . ' ' . json_encode($headers);
            $answer = $this->site()->request('HEAD', $this->fileAddress($file, '/x.bin'), $this->asViewer($viewer, $headers));
            $this->assertSame($status, $answer->status, $why);
            $this->assertSame('', $answer->body, $why);
            if ($length !== null) {
                $this->assertSame($length, $answer->header('Content-Length'), $why);
            }
        }
    }

    /**
     * A HEAD answers with the headers and reads nothing of the file: the stored bytes are made unreadable, the file is still found (it is a stat), and
     * a GET (which must read them) says in the site's log that it could not, where a HEAD says nothing.
     */
    public function testAHeadReadsNothing(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            $this->markTestSkipped('A file cannot be made unreadable to root.');
        }
        $id = $this->seedFiles()['pdf'];
        $stored = glob($this->uploadDirectory() . '/*/0/0/0/0/' . $id . '.file');
        $this->assertCount(1, $stored ?: [], 'the file is in the upload directory');
        $before = $this->logOffset();
        chmod($stored[0], 0000);
        try {
            $head = $this->site()->request('HEAD', $this->fileAddress('pdf'));
            $this->assertSame(200, $head->status);
            $this->assertSame('300', $head->header('Content-Length'));
            $this->assertSame('', $head->body);
            $this->assertStringNotContainsString('Could not read a file', $this->logSince($before), 'a HEAD read nothing');

            try {
                $this->site()->request('GET', $this->fileAddress('pdf'));
            } catch (\RuntimeException) {
                // (the answer announces 300 bytes and holds none: the client says so)
            }
            $this->assertStringContainsString('Could not read a file', $this->logSince($before), 'a GET reads the file');
        } finally {
            chmod($stored[0], 0644);
        }
    }

    /** A file is dated by its own modification time, and a revalidation with the date it was sent with is a 304 that carries its caching lines. */
    public function testARevalidationIsAnswered304WithTheFilesCachingLinesForEveryProfile(): void
    {
        $cases = [
            ['image', 'visitor', ['Cache-Control' => 'public', 'Pragma' => 'public']],
            ['attached-owner', 'owner', ['Cache-Control' => 'private, no-cache', 'Pragma' => 'no-cache']],
            ['restricted', 'admin', ['Cache-Control' => 'private, no-store', 'Pragma' => 'no-cache']],
        ];
        foreach ($cases as [$file, $viewer, $lines]) {
            $first = $this->site()->request('GET', $this->fileAddress($file), $this->asViewer($viewer));
            $this->assertSame(200, $first->status, $file);
            $date = $first->header('Last-Modified');
            $this->assertSame(HttpDate::format(self::WRITTEN), $date, $file . ': the file\'s own modification time, not the time of the request');

            $again = $this->site()->request('GET', $this->fileAddress($file), $this->asViewer($viewer, ['If-Modified-Since' => (string) $date]));
            $this->assertSame(304, $again->status, $file);
            $this->assertSame('', $again->body);
            $this->assertSame($date, $again->header('Last-Modified'), $file);
            foreach ($lines as $name => $value) {
                $this->assertSame([$value], $again->lines($name), $file . ' ' . $name);
            }
            $this->assertNull($again->header('Content-Length'));

            // a copy from before the file was written is sent the file, a range of it a range
            $older = ['If-Modified-Since' => HttpDate::format(self::WRITTEN - 1)];
            $this->assertSame(200, $this->site()->request('GET', $this->fileAddress($file), $this->asViewer($viewer, $older))->status, $file);
            $this->assertSame(206, $this->site()->request('GET', $this->fileAddress($file), $this->asViewer($viewer, $older + ['Range' => 'bytes=0-9']))->status, $file);
            // and a satisfied one with a range is still a 304
            $this->assertSame(304, $this->site()->request('GET', $this->fileAddress($file), $this->asViewer($viewer, ['If-Modified-Since' => (string) $date, 'Range' => 'bytes=0-9']))->status, $file);
        }
    }

    /** A conditional request never gets past the file's access, and a date that is not an HTTP date is ignored. */
    public function testAConditionalRequestKeepsTheFilesAccess(): void
    {
        $future = ['If-Modified-Since' => HttpDate::format(time() + 86400)];
        $this->assertSame(403, $this->site()->request('GET', $this->fileAddress('restricted'), $future)->status, 'an archive to a visitor');
        $this->assertSame(404, $this->site()->request('GET', self::MISSING, $future)->status, 'a file that is not there');
        $this->assertSame(200, $this->site()->request('GET', $this->fileAddress('image'), ['If-Modified-Since' => 'not a date at all'])->status, 'a date that is no date');
        // beside an If-None-Match the date is ignored
        $this->assertSame(200, $this->site()->request('GET', $this->fileAddress('image'), $future + ['If-None-Match' => '"x"'])->status);
    }

    /** An uploaded HTML file must never run as a page of the site: it is a download, in a sandbox, and no browser may guess another type. */
    public function testAFileIsSentAsItsTypeInASandboxAndAPageIsADownload(): void
    {
        $image = $this->site()->request('GET', $this->fileAddress('image'));
        $this->assertSame('image/png', $image->header('Content-Type'));
        $this->assertSame('sandbox', $image->header('Content-Security-Policy'));
        $this->assertSame('nosniff', $image->header('X-Content-Type-Options'));
        $this->assertNull($image->header('Content-Disposition'), 'an image is shown, not downloaded');

        foreach ([[], ['Range' => 'bytes=0-9'], ['Range' => 'bytes=999999-']] as $headers) {
            $html = $this->site()->request('GET', $this->fileAddress('html', '/page.html'), $headers);
            $this->assertSame('attachment; filename="page.html"', $html->header('Content-Disposition'), json_encode($headers));
            $this->assertSame('sandbox', $html->header('Content-Security-Policy'), json_encode($headers));
            $this->assertSame('nosniff', $html->header('X-Content-Type-Options'), json_encode($headers));
        }
        $this->assertSame('sandbox', $this->site()->request('GET', $this->fileAddress('image'), ['Range' => 'bytes=0-9'])->header('Content-Security-Policy'));

        $pdf = $this->site()->request('GET', $this->fileAddress('pdf'));
        $this->assertSame('application/pdf', $pdf->header('Content-Type'));
        $this->assertNull($pdf->header('Content-Security-Policy'), 'the browser\'s own viewer shows a PDF');
        $this->assertSame('nosniff', $pdf->header('X-Content-Type-Options'));

        $zip = $this->site()->request('GET', $this->fileAddress('recorded'), $this->asViewer('admin'));
        $this->assertSame('attachment; filename="download"', $zip->header('Content-Disposition'));
    }

    /** A download is called after the last segment of the address it is asked for at, whatever the file's id; a hostile name cannot add a header. */
    public function testADownloadIsNamedAfterItsAddress(): void
    {
        $id = $this->seedFiles()['html'];
        $names = [
            '/page.html' => 'page.html', '' => 'download', '/' => 'download', '/a/b/c.zip' => 'c.zip', '/some%20name.html' => 'some_name.html',
            '/%22%3Bx%3D%22%3C%3E%0D%0AX-A:b.html' => '__x______X-A_b.html',
        ];
        foreach ($names as $rest => $name) {
            $answer = $this->site()->request('GET', '/file/' . $id . $rest);
            $this->assertSame(200, $answer->status, $rest);
            $this->assertSame(self::bytes(), $answer->body, $rest);
            $this->assertSame('attachment; filename="' . $name . '"', $answer->header('Content-Disposition'), $rest);
            $this->assertNull($answer->header('X-A'), $rest);
        }
    }

    /** What a public file's `Expires` is: an HTTP date in GMT, thirty days after the request. */
    public function testAPublicFilesExpiresIsAnHttpDate(): void
    {
        $answer = $this->site()->request('GET', $this->fileAddress('image'));

        $expires = (string) $answer->header('Expires');
        $this->assertMatchesRegularExpression('/^[A-Z][a-z]{2}, \d{2} [A-Z][a-z]{2} \d{4} \d{2}:\d{2}:\d{2} GMT$/', $expires);
        $this->assertNotNull(HttpDate::parse($expires), 'a recipient reads it');
        $date = HttpDate::parse((string) $answer->header('Date'));
        $this->assertNotNull($date);
        $this->assertEqualsWithDelta($date + 30 * 86400, HttpDate::parse($expires), 5);
        $this->assertSame('public', $answer->header('Cache-Control'));
        $this->assertSame('public', $answer->header('Pragma'));
    }

    /** The addresses a post's markup or an old link may hold for a file: each that names one is served it, and one that names none is a 404. */
    public function testEachSpellingOfTheAddressThatNamesAFileIsServedIt(): void
    {
        $id = $this->seedFiles()['image'];
        $served = [
            $this->fileAddress('image'), $this->fileAddress('image', '/'), $this->fileAddress('image', '/photo.png'),
            $this->fileAddress('image', '/some%20name.html'), $this->fileAddress('image', '/a/b/c.png'),
            $this->fileAddress('image') . '?_t=json', $this->fileAddress('image') . '?_t=rss',
        ];
        foreach ($served as $path) {
            $answer = $this->site()->request('GET', $path);
            $this->assertSame(200, $answer->status, $path);
            $this->assertSame('image/png', $answer->header('Content-Type'), $path);
            $this->assertSame(self::bytes(), $answer->body, $path);
        }
        $doubled = $this->rawRequest('GET', '/' . $this->fileAddress('image'));
        $this->assertSame(200, $doubled->status, 'a doubled slash before the address');
        $this->assertSame(self::bytes(), $doubled->body);
        $this->assertSame(403, $this->rawRequest('GET', '/' . $this->fileAddress('restricted'))->status, 'a doubled slash keeps the file\'s access');
        $this->assertSame('', $this->rawRequest('HEAD', '/' . $this->fileAddress('image'))->body);

        foreach (['/file/abc123', '/file/0000-0000', '/file/' . str_repeat('0', 24), '/file/ab_cd', '/file//' . $id, self::MISSING . '/x.bin'] as $path) {
            $answer = $this->site()->request('GET', $path);
            $this->assertSame(404, $answer->status, $path);
            $this->assertNull($answer->header('Content-Disposition'), $path);
        }
        $this->assertSame(404, $this->site()->request('GET', self::MISSING . '/x.bin', $this->asViewer('admin'))->status, 'an administrator too');
        $this->assertSame(404, $this->site()->request('HEAD', self::MISSING)->status);
        $this->assertSame(404, $this->site()->request('GET', self::MISSING, ['Range' => 'bytes=0-9'])->status);
    }

    /** A file is only read: another method is not served it, and an OPTIONS request is answered with no body for any file. */
    public function testAFileIsOnlyRead(): void
    {
        foreach (['PUT', 'POST', 'DELETE'] as $method) {
            $answer = $this->site()->request($method, $this->fileAddress('image'), [], $method === 'POST' ? ['x' => 'y'] : null);
            $this->assertSame(404, $answer->status, $method);
            $this->assertStringNotContainsString(substr(self::bytes(), 0, 10), $answer->body, $method);
        }
        foreach (['image', 'restricted', 'attached-owner'] as $file) {
            $answer = $this->site()->request('OPTIONS', $this->fileAddress($file));
            $this->assertSame(204, $answer->status, $file);
            $this->assertSame('', $answer->body, $file);
        }
        $this->assertSame(204, $this->site()->request('OPTIONS', self::MISSING)->status);
    }

    /** A request whose Host is malformed is refused before the file is looked at. */
    public function testAMalformedHostIsRefused(): void
    {
        foreach (['GET', 'HEAD'] as $method) {
            $answer = $this->site()->request($method, $this->fileAddress('image'), ['Host' => 'bad host!']);
            $this->assertSame(400, $answer->status, $method);
            $this->assertStringNotContainsString(substr(self::bytes(), 0, 10), $answer->body, $method);
            $this->assertNull($answer->header('Content-Disposition'), $method);
        }
    }

    /** A script that fetches a file (XHR) is given what a link is given: the same status, headers that matter and bytes, with one Cache-Control line. */
    public function testAnXhrRequestIsAnsweredAsAPlainOne(): void
    {
        $xhr = ['X-Requested-With' => 'XMLHttpRequest'];
        $requests = [
            ['GET', 'image', 'visitor', []], ['HEAD', 'image', 'visitor', []], ['GET', 'image', 'visitor', ['Range' => 'bytes=0-9']],
            ['GET', 'restricted', 'visitor', []], ['GET', 'restricted', 'admin', []],
        ];
        foreach ($requests as [$method, $file, $viewer, $headers]) {
            $why = $method . ' ' . $file . ' ' . $viewer . ' ' . json_encode($headers);
            $plain = $this->site()->request($method, $this->fileAddress($file), $this->asViewer($viewer, $headers));
            $answer = $this->site()->request($method, $this->fileAddress($file), $this->asViewer($viewer, $headers + $xhr));
            $this->assertSame($plain->status, $answer->status, $why);
            foreach (['Content-Type', 'Content-Length', 'Content-Range', 'Content-Disposition', 'Cache-Control', 'Content-Security-Policy', 'X-Content-Type-Options'] as $header) {
                $this->assertSame($plain->header($header), $answer->header($header), $why . ' ' . $header);
            }
            $this->assertCount(1, $answer->lines('cache-control'), $why);
            if ($plain->status !== 403) {
                $this->assertSame($plain->body, $answer->body, $why);
            }
        }
        $this->assertSame(404, $this->site()->request('GET', self::MISSING, $xhr)->status);
    }
}
