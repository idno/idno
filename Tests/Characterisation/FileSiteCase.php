<?php

declare(strict_types=1);

namespace Tests\Characterisation;

/**
 * A site with stored files: `PermalinkSiteCase`'s (Ada, Bob and Carol, and Bob's note in each state a viewer's rights differ by) and, beside it, files
 * with fixed ids: a public image, a PDF, an HTML file (which is sent as a download), a file attached to each of Bob's notes (public, members only,
 * private to Bob, draft), an archive carrying the `restricted` mark, one carrying the mark an earlier build used (`site_export`), and an archive that
 * carries no mark but is the one the settings record as the export (`export_file_id`, written in capital letters: the comparison ignores letter case).
 * Every file holds 300 bytes (the letters A to Z in turn), so that the bytes of a range can be told, and is dated `WRITTEN`.
 *
 * The viewers are `visitor` (nobody), `member` (Carol), `owner` (Bob) and `admin` (Ada).
 */
abstract class FileSiteCase extends PermalinkSiteCase
{
    /** The size of every file the site holds. */
    protected const SIZE = 300;

    /** When every seeded file was last written (2026-03-20 12:00:00 UTC), which is its `Last-Modified` */
    protected const WRITTEN = 1773921600;

    /** @var array<string, string> the id of each seeded file by name: the files of a site, by class and site (`siteKey()`) */
    private static array $files = [];

    /**
     * The ids of the seeded files, by name: `image`, `pdf`, `html`, `attached-public`, `attached-site`, `attached-owner`, `attached-draft`, `restricted`,
     * `site-export`, `recorded`.
     *
     * @return array<string, string>
     */
    protected function seedFiles(): array
    {
        $key = static::class . '|' . $this->siteKey();
        if (isset(self::$files[$key])) {
            return self::$files[$key];
        }
        $this->seedPermalinkContent();
        $code = <<<'PHP'
        $site = \Idno\Core\Idno::site();
        // (the administrator's API key is made here: a signed request of hers is asked for in a test)
        \Idno\Entities\User::getByHandle('ada')->getAPIkey();
        // (a script has no request to name the site's host, which is the directory a file is stored under: the web server serves the files of its own host)
        $site->config()->host = (string) parse_url($site->config()->getURL(), PHP_URL_HOST);
        $store = \Idno\Core\Idno::container()->get(\Idno\Storage\Files\FileStore::class);
        $records = \Idno\Core\Idno::container()->get(\Idno\Storage\RecordStore::class);
        $bytes = '';
        for ($i = 0; $i < 300; $i++) {
            $bytes .= chr(65 + $i % 26);
        }
        $uuidOf = static fn (string $id): string => (string) $records->findById('entities', $id)['uuid'];
        $files = [
            'image' => ['00000000000040008000000000000f01', ['filename' => 'photo.png', 'mime_type' => 'image/png']],
            'pdf' => ['00000000000040008000000000000f02', ['filename' => 'paper.pdf', 'mime_type' => 'application/pdf']],
            'html' => ['00000000000040008000000000000f03', ['filename' => 'page.html', 'mime_type' => 'text/html']],
            'attached-public' => ['00000000000040008000000000000f04', ['filename' => 'public.png', 'mime_type' => 'image/png', 'attached_entity' => $uuidOf('00000000000040008000000000000041')]],
            'attached-site' => ['00000000000040008000000000000f05', ['filename' => 'members.png', 'mime_type' => 'image/png', 'attached_entity' => $uuidOf('00000000000040008000000000000042')]],
            'attached-owner' => ['00000000000040008000000000000f06', ['filename' => 'private.png', 'mime_type' => 'image/png', 'attached_entity' => $uuidOf('00000000000040008000000000000043')]],
            'attached-draft' => ['00000000000040008000000000000f07', ['filename' => 'draft.png', 'mime_type' => 'image/png', 'attached_entity' => $uuidOf('00000000000040008000000000000044')]],
            'restricted' => ['00000000000040008000000000000f08', ['filename' => 'archive.zip', 'mime_type' => 'application/zip', 'restricted' => 'admin']],
            'site-export' => ['00000000000040008000000000000f09', ['filename' => 'old-archive.zip', 'mime_type' => 'application/zip', 'site_export' => true]],
            'recorded' => ['00000000000040008000000000000f0a', ['filename' => 'recorded.zip', 'mime_type' => 'application/zip']],
        ];
        $ids = [];
        foreach ($files as $name => [$id, $metadata]) {
            $stream = fopen('php://memory', 'w+');
            fwrite($stream, $bytes);
            rewind($stream);
            $store->storeAs($id, $stream, $metadata + ['length' => strlen($bytes)]);
            $ids[$name] = $id;
        }
        // (every file is dated by its own modification time: a fixed one, so that its Last-Modified is the same in every run)
        foreach ($ids as $id) {
            touch(rtrim((string) $site->config()->uploadpath, '/') . '/' . ltrim($store->path($id), '/'), 1773921600);
        }
        $site->config()->export_file_id = strtoupper($ids['recorded']);
        $site->config()->save();

        return $ids;
        PHP;
        $ids = $this->runInSite($code);
        $this->assertIsArray($ids);

        return self::$files[$key] = $ids;
    }

    /** The bytes every file holds: the letters A to Z in turn. */
    protected static function bytes(): string
    {
        $bytes = '';
        for ($i = 0; $i < self::SIZE; $i++) {
            $bytes .= chr(65 + $i % 26);
        }

        return $bytes;
    }

    /** The file tests need none of Bob's posts of each content type. */
    protected function seedsOwnedPosts(): bool
    {
        return false;
    }

    /**
     * A request whose path is sent exactly as written (the harness's client removes the slashes a path starts with, so it cannot ask for `//file/<id>`).
     *
     * @param array<string, string> $headers
     */
    protected function rawRequest(string $method, string $path, array $headers = []): SiteResponse
    {
        $lines = [];
        $requestHeaders = [];
        foreach ($headers as $name => $value) {
            $requestHeaders[] = $name . ': ' . $value;
        }
        $curl = curl_init(rtrim($this->baseUrl(), '/') . $path);
        curl_setopt_array($curl, [
            CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false, CURLOPT_TIMEOUT => 30,
            CURLOPT_HTTPHEADER => $requestHeaders, CURLOPT_NOBODY => $method === 'HEAD',
            CURLOPT_HEADERFUNCTION => static function ($curl, string $line) use (&$lines): int {
                $lines[] = $line;

                return strlen($line);
            },
        ]);
        $content = curl_exec($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        curl_close($curl);
        $this->assertNotFalse($content, 'the request was answered');

        return new SiteResponse($status, HttpSiteClient::parseHeaderLines($lines), (string) $content, HttpSiteClient::finalLines($lines));
    }

    /** A file test asserts its answers itself and records none (the permalink's site case asks every class for the method). */
    protected function assertRecordedAnswer(string $group, string $case, SiteResponse $response): void
    {
        throw new \LogicException(static::class . ' records no answer.');
    }

    /** The address of a seeded file: `/file/<id>` and the rest. */
    protected function fileAddress(string $name, string $rest = ''): string
    {
        return '/file/' . $this->seedFiles()[$name] . $rest;
    }

    public static function tearDownAfterClass(): void
    {
        foreach (array_keys(self::$files) as $key) {
            if (str_starts_with($key, static::class . '|')) {
                unset(self::$files[$key]);
            }
        }
        parent::tearDownAfterClass();
    }
}
