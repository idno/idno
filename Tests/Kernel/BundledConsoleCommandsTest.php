<?php

declare(strict_types=1);

namespace Tests\Kernel;

use Tests\Support\PrivateSiteTestCase;

/**
 * The bundled `export` and `ghost-export` commands, run against a site with posts.
 */
final class BundledConsoleCommandsTest extends PrivateSiteTestCase
{
    private string $directory = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->addUser('owner', admin: true);
        $this->runInSite(<<<'PHP'
            $owner = \Idno\Entities\User::getByHandle('owner');
            foreach (['First post', 'Second post', 'Path C:\temp and <info>markup</info>'] as $title) {
                $entry = new \IdnoPlugins\Text\Entry();
                $entry->setTitle($title);
                $entry->body = '<p>' . $title . '</p>';
                $entry->setOwner($owner);
                $entry->save(true);
            }
            $status = new \IdnoPlugins\Status\Status();
            $status->body = 'A status update';
            $status->setOwner($owner);
            $status->save(true);
            return true;
            PHP);
        $this->directory = sys_get_temp_dir() . '/idno-ghost-' . bin2hex(random_bytes(6));
        mkdir($this->directory, 0700);
    }

    protected function tearDown(): void
    {
        try {
            parent::tearDown();
        } finally {
            foreach (glob($this->directory . '/*') ?: [] as $file) {
                unlink($file);
            }
            @rmdir($this->directory);
        }
    }

    /** Catches: a site with fewer than 500 posts getting no file at all, and a success exit, from `ghost-export`. */
    public function testGhostExportWritesTheGroupOfFewerThanAFullFile(): void
    {
        [$exit, $stdout, $stderr] = $this->console('ghost-export', $this->directory);

        $this->assertSame(0, $exit, $stdout . $stderr);
        $file = $this->directory . '/export-1.json';
        $this->assertStringContainsString($file, $stdout, 'the path written is printed');
        $this->assertFileExists($file);
        $this->assertSame('0600', substr(sprintf('%o', fileperms($file)), -4), 'the file holds members\' email addresses');
        $data = json_decode((string) file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
        $this->assertCount(3, $data['data']['posts'], 'the three posts, not the status update');
        $this->assertSame('owner@example.com', $data['data']['users'][0]['email']);
    }

    /** Catches: a second export silently overwriting the files of an earlier one. */
    public function testGhostExportDoesNotReplaceEarlierFilesWithoutForce(): void
    {
        $this->assertSame(0, $this->console('ghost-export', $this->directory)[0]);
        file_put_contents($this->directory . '/export-1.json', 'earlier');

        $this->assertSame(1, $this->console('ghost-export', $this->directory)[0]);
        $this->assertSame('earlier', file_get_contents($this->directory . '/export-1.json'));
        $this->assertSame(0, $this->console('ghost-export', $this->directory, '--force')[0]);
        $this->assertNotSame('earlier', file_get_contents($this->directory . '/export-1.json'));
    }

    /** Catches: `export` stripping the text `\t` out of a post (`C:\temp`), or reading `<info>` in a post as formatting. */
    public function testExportPrintsEveryPostAsOneJsonDocument(): void
    {
        [$exit, $stdout, $stderr] = $this->console('export');

        $this->assertSame(0, $exit, $stderr);
        $data = json_decode(trim($stdout), true, 512, JSON_THROW_ON_ERROR);
        $this->assertCount(4, $data['posts']);
        $titles = array_column($data['posts'], 'title');
        $this->assertContains('Path C:\temp and <info>markup</info>', $titles);
        $this->assertSame('owner', $data['users'][0]['username']);
    }
}
