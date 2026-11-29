<?php

declare(strict_types=1);

namespace Tests\Characterisation;

use Tests\Fixtures\RecordingMailTransport;
use Tests\Support\RecordedAnswers;

/**
 * What the administrator's import page answers to each kind of upload, recorded from the legacy page over HTTP on a site of the test's own (an accepted
 * import changes it): no source chosen, no file, a file over PHP's own limit (a second server of the site with `upload_max_filesize=1M` and
 * `post_max_size=8M`, so a 2 MB file is refused for its size while the request still arrives with its form token), an empty file, a file field sent as
 * a list, a file over the most an import reads (a third server that accepts uploads of that size), a good file with the synchronous queue (the redirect, the
 * page after, and the posts and the mail the job makes after the answer) and with the asynchronous queue (the job waits for a worker). Each upload is
 * recorded with the page the browser loads next, which says what happened.
 *
 * The answers are `Tests/Characterisation/fixtures/answers/import/`, kept as the status, the headers and the page's `<main>`. Mail goes through the
 * recording transport: nothing is sent.
 */
final class ImportAnswersTest extends PermalinkSiteCase
{
    use RecordedAnswers;

    protected const GROUP = 'import';

    protected const RECORD_MAIN_ONLY = true;

    /** The answers the controller gives differently from the legacy page, on purpose, each with why. */
    private const CHANGED = [
        'upload-list-of-files' => 'a file field sent as a list is no file: the page says to upload a file (it said the file was larger than the server accepts)',
        'upload-list-of-files-next' => 'the message after it is the one for no file',
    ];

    private const WORDPRESS = '<?xml version="1.0"?><rss version="2.0" xmlns:content="http://purl.org/rss/1.0/modules/content/" xmlns:wp="http://wordpress.org/export/1.2/"><channel><title>Inline</title>'
        . '<item><title>Recorded import: one post</title><wp:post_date>2024-02-10 08:30:00</wp:post_date><wp:status>publish</wp:status><wp:post_type>post</wp:post_type><content:encoded><![CDATA[<p>The only post.</p>]]></content:encoded></item>'
        . '</channel></rss>';

    public static function tearDownAfterClass(): void
    {
        try {
            self::assertRecordedAnswersComplete();
        } finally {
            parent::tearDownAfterClass();
        }
    }

    protected function setUp(): void
    {
        parent::setUp();
        RecordingMailTransport::drain();
    }

    protected function tearDown(): void
    {
        try {
            RecordingMailTransport::drain();
            parent::tearDown();
        } finally {
            RecordingMailTransport::drain();
        }
    }

    protected static function passes(): int
    {
        return 1;
    }

    private function queuedMessages(): int
    {
        return (int) $this->runInSite('return (int) \Idno\Core\Idno::site()->db()->getClient()->query("select count(*) from idno_messages")->fetchColumn();');
    }

    /** @return list<string> the ids of the uploads that wait in the file store for an import */
    private function stagedUploads(): array
    {
        $found = $this->runInSite(<<<'PHP'
            $root = rtrim((string) \Idno\Core\Idno::site()->config()->uploadpath, '/') . '/' . \Idno\Core\Idno::site()->config()->getFileBaseDirName();
            $found = [];
            foreach (glob($root . '/?/?/?/?/*.data') ?: [] as $data) {
                $metadata = json_decode((string) file_get_contents($data), true);
                if (is_array($metadata) && ($metadata['purpose'] ?? null) === 'import') {
                    $found[] = basename($data, '.data');
                }
            }
            return $found;
            PHP);
        $this->assertIsArray($found);

        return $found;
    }

    /**
     * @param array<string, string> $fields
     *
     * @return array{0: string, 1: string} the boundary and the body of a multipart/form-data request
     */
    private function multipart(array $fields, ?string $fileField, string $filename, string $content): array
    {
        $boundary = 'idno' . bin2hex(random_bytes(8));
        $body = '';
        foreach ($fields as $name => $value) {
            $body .= "--$boundary\r\nContent-Disposition: form-data; name=\"$name\"\r\n\r\n$value\r\n";
        }
        if ($fileField !== null) {
            $body .= "--$boundary\r\nContent-Disposition: form-data; name=\"$fileField\"; filename=\"$filename\"\r\nContent-Type: text/xml\r\n\r\n$content\r\n";
        }

        return [$boundary, $body . "--$boundary--\r\n"];
    }

    /** Waits (at most a minute) for the import that runs after the answer to end: the administrator is mailed. */
    private function waitForTheMail(): void
    {
        $until = microtime(true) + 60;
        do {
            if (RecordingMailTransport::drain() !== []) {
                return;
            }
            usleep(300000);
        } while (microtime(true) < $until);
        $this->fail('the import did not end within a minute');
    }

    /**
     * One upload as the administrator's browser makes it, then the page it loads next, each recorded as `<case>` and `<case>-next`.
     *
     * @param ?string $server another server of the site to post to (its address is replaced by the site's in what it answers)
     * @param bool    $record false for a case the legacy page cannot be recorded for
     */
    private function upload(string $case, ?string $type, ?string $fileField, string $filename, string $content, ?string $server = null, bool $record = true): SiteResponse
    {
        $headers = $this->asViewer('admin');
        $fields = ['__bTk' => $this->tokenOf('admin')] + ($type === null ? [] : ['import_type' => $type]);
        [$boundary, $body] = $this->multipart($fields, $fileField, $filename, $content);
        $client = $server === null ? $this->site() : new HttpSiteClient($server);
        $answer = $client->request('POST', '/admin/import/', $headers + ['Content-Type' => 'multipart/form-data; boundary=' . $boundary], $body);
        $answer = $server === null ? $answer : $this->rebased($answer, $server);
        if ($record) {
            $this->assertRecordedAnswer(self::GROUP, $case, $answer);
        }

        return $answer;
    }

    private function next(string $case): SiteResponse
    {
        return $this->record($case, 'GET', '/admin/import/', [], 'admin');
    }

    private function scenario(): void
    {
        $this->seedPermalinkContent();
        $staged = $this->stagedUploads();

        // refused before anything is stored: no source, no file
        $this->upload('upload-no-type', null, 'import', 'export.xml', self::WORDPRESS);
        $this->next('upload-no-type-next');
        $this->upload('upload-no-file', 'WordPress', null, '', '');
        $this->next('upload-no-file-next');

        // a file PHP refuses for its size (the request still arrives: the limit on the whole request is higher)
        $small = $this->startExtraServer([], ['upload_max_filesize' => '1M', 'post_max_size' => '8M']);
        $this->upload('upload-too-large-for-php', 'WordPress', 'import', 'big.xml', str_repeat('x', 2 * 1048576), $small);
        $this->next('upload-too-large-for-php-next');

        $this->upload('upload-empty-file', 'WordPress', 'import', 'empty.xml', '');
        $this->next('upload-empty-file-next');
        $this->upload('upload-list-of-files', 'WordPress', 'import[]', 'export.xml', self::WORDPRESS);
        $page = $this->next('upload-list-of-files-next');
        $this->assertStringContainsString('You need to upload an import file to continue.', html_entity_decode($page->body, ENT_QUOTES), 'a file field sent as a list is answered as no file');

        // a file larger than the most an import reads, from a server that takes uploads that large. The legacy page answered this with a server
        // error (its message was handed to the translator without the number it holds), so there is no answer to record: the page's own is asserted.
        $large = $this->startExtraServer([], ['upload_max_filesize' => '64M', 'post_max_size' => '80M', 'memory_limit' => '256M']);
        $answer = $this->upload('upload-over-max', 'WordPress', 'import', 'huge.xml', str_repeat('x', 33 * 1048576), $large, false);
        $this->assertSame(302, $answer->status, 'a file over the most an import reads sends the administrator back to the page');
        $page = html_entity_decode($this->site()->request('GET', '/admin/import/', $this->asViewer('admin'))->body, ENT_QUOTES);
        $this->assertStringContainsString('larger than 32 MB', $page, 'the page tells the administrator the file is too large for an import');
        $this->assertSame($staged, $this->stagedUploads(), 'nothing was stored for a refused upload');

        // a good file, the synchronous queue: the redirect is the answer, the import runs after it and the administrator is mailed
        $this->upload('upload-sync', 'WordPress', 'import', 'export.xml', self::WORDPRESS);
        $this->waitForTheMail();
        $this->next('upload-sync-next');
        $this->assertSame($staged, $this->stagedUploads(), 'the upload is removed when the import ends');

        // a good file, the asynchronous queue: the same redirect, and the job waits for a worker, which this test never runs
        $queued = $this->startExtraServer(['IDNO_EVENT_QUEUE' => 'AsynchronousQueue']);
        $before = $this->queuedMessages();
        $this->upload('upload-queued', 'Blogger', 'import', 'blog.xml', self::WORDPRESS, $queued);
        $this->assertSame($before + 1, $this->queuedMessages(), 'the import is queued for the worker');
        $this->next('upload-queued-next');
    }

    /**
     * An import changes the site, so a capture that is verified records each case on a site of its own: the scenario is run once, and when a capture
     * is verified a second time on a fresh site.
     */
    public function testEachKindOfUploadIsRecordedWithThePageAfter(): void
    {
        $this->scenario();
        if (self::captureMode() === 'verify') {
            $this->tearDown();
            $this->setUp();
            $this->scenario();
        }
    }
}
