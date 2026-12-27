<?php

declare(strict_types=1);

namespace Tests\Characterisation;

use Tests\Fixtures\RecordingMailTransport;
/**
 * What the administrator's import page (`/admin/import/`) does with an upload it refuses, over HTTP on a site of the test's own: nothing is kept in the
 * file store and nothing is queued. No source, no file, an empty file, a source the page does not handle, a good file with either queue and what the
 * import makes are `AdminPortabilityPagesTest`'s, `AdminImportWithoutPedanticModeTest`'s and `Tests\Portability\QueuedPortabilityTest`'s; a file over
 * the most an import reads is `Tests\Portability\PortabilityControllerTest`'s. Mail goes through the recording transport: nothing is sent.
 */
final class ImportUploadsTest extends PermalinkSiteCase
{
    private const WORDPRESS = '<?xml version="1.0"?><rss version="2.0" xmlns:content="http://purl.org/rss/1.0/modules/content/" xmlns:wp="http://wordpress.org/export/1.2/"><channel><title>Inline</title>'
        . '<item><title>Refused import: one post</title><wp:post_date>2024-02-10 08:30:00</wp:post_date><wp:status>publish</wp:status><wp:post_type>post</wp:post_type><content:encoded><![CDATA[<p>The only post.</p>]]></content:encoded></item>'
        . '</channel></rss>';

    /** Empties the recording mail transport. */
    protected function setUp(): void
    {
        parent::setUp();
        RecordingMailTransport::drain();
    }

    /** Empties the recording mail transport again, also when the test failed. */
    protected function tearDown(): void
    {
        try {
            RecordingMailTransport::drain();
            parent::tearDown();
        } finally {
            RecordingMailTransport::drain();
        }
    }

    /** Counts the messages waiting in the site's queue. */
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
     * Builds the body of a multipart/form-data request.
     *
     * @param array<string, string> $fields    The plain form fields, by name.
     * @param string|null           $fileField The name of the file field, or null to send no file.
     * @param string                $filename  The file name sent with the file.
     * @param string                $content   The contents of the file.
     *
     * @return array{0: string, 1: string} The boundary and the body of the request.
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

    /** One upload as the administrator's browser makes it, to the site's server or to another server of the site. */
    private function upload(?string $fileField, string $filename, string $content, ?SiteClient $server = null): SiteResponse
    {
        [$boundary, $body] = $this->multipart(['__bTk' => $this->tokenOf('admin'), 'import_type' => 'WordPress'], $fileField, $filename, $content);

        return ($server ?? $this->site())->request('POST', '/admin/import/', $this->asViewer('admin') + ['Content-Type' => 'multipart/form-data; boundary=' . $boundary], $body);
    }

    /**
     * A file field sent as a list, and a file PHP refuses for its size (from a server of the site with `upload_max_filesize=1M`, whose limit on the whole
     * request is higher, so the request arrives with its form token), send the administrator back to the page with a refusal, keep nothing in the file
     * store and queue nothing. Catches: a refused upload left in the file store, or an import started from no file.
     */
    public function testAnUploadThePageRefusesKeepsNothingAndQueuesNothing(): void
    {
        $this->seedPermalinkContent();
        $staged = $this->stagedUploads();
        $queued = $this->queuedMessages();
        $small = new HttpSiteClient($this->startExtraServer([], ['upload_max_filesize' => '1M', 'post_max_size' => '8M']));

        foreach ([
            'a file field sent as a list' => [$this->site(), 'import[]', 'export.xml', self::WORDPRESS],
            'a file over PHP\'s limit' => [$small, 'import', 'big.xml', str_repeat('x', 2 * 1048576)],
        ] as $case => [$server, $field, $filename, $content]) {
            $answer = $this->upload($field, $filename, $content, $server);
            $this->assertSame(302, $answer->status, $case);
            $this->assertSame([$server->baseUrl() . 'admin/import/'], $answer->lines('location'), $case . ': back to the import page');
            $this->assertSame($staged, $this->stagedUploads(), $case . ': nothing was kept');
            $this->assertSame($queued, $this->queuedMessages(), $case . ': nothing was queued');
            $page = $server->request('GET', '/admin/import/', $this->asViewer('admin'))->body;
            $this->assertSame(1, substr_count($page, 'idno-message-danger'), $case . ': the page says the upload was refused');
        }
        $this->assertSame([], RecordingMailTransport::drain(), 'no import ran to mail its end');
    }
}
