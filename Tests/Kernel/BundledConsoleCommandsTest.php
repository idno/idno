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

    /**
     * Adds an administrator with three text posts and a status update, and a temporary folder for the export files.
     */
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

    /**
     * Deletes the export files and their folder.
     */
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

    /** Catches: a post nobody but its owner can read (its stored audience is empty) appearing in an export that is for anyone to read. */
    public function testAGhostExportLeavesOutAPostWhoseAudienceIsEmpty(): void
    {
        $this->runInSite(<<<'PHP'
            $owner = \Idno\Entities\User::getByHandle('owner');
            $entry = new \IdnoPlugins\Text\Entry();
            $entry->setTitle('Empty audience');
            $entry->body = '<p>Empty audience</p>';
            $entry->setOwner($owner);
            $entry->setPublishStatus('published');
            $entry->save(true);
            $store = \Idno\Core\Idno::container()->get(\Idno\Storage\RecordStore::class);
            $record = $store->findById('entities', $entry->getID());
            $record['access'] = '';
            $store->save('entities', $record);
            return true;
            PHP);

        [$exit, $stdout] = $this->console('ghost-export', $this->directory);
        $this->assertSame(0, $exit, $stdout);
        $titles = array_column(json_decode((string) file_get_contents($this->directory . '/export-1.json'), true, 512, JSON_THROW_ON_ERROR)['data']['posts'], 'title');
        $this->assertNotContains('Empty audience', $titles);
        $this->assertContains('First post', $titles, 'a public post is still exported');
    }

    /** Catches: a private post or an unpublished draft going to Ghost as a published public post, and the posts of an account being deleted going at all. */
    public function testAGhostExportNeverPublishesAPrivatePostOrADraft(): void
    {
        $this->runInSite(<<<'PHP'
            $owner = \Idno\Entities\User::getByHandle('owner');
            $make = static function (string $title, string $access, string $status, \Idno\Entities\User $by): void {
                $entry = new \IdnoPlugins\Text\Entry();
                $entry->setTitle($title);
                $entry->body = '<p>' . $title . '</p>';
                $entry->setOwner($by);
                $entry->setAccess($access);
                $entry->setPublishStatus($status);
                $entry->save(true);
            };
            $make('Only mine', $owner->getID(), 'published', $owner);
            $make('Members only', 'SITE', 'published', $owner);
            $make('Not yet', 'PUBLIC', 'draft', $owner);
            $gone = new \Idno\Entities\User();
            $gone->handle = 'gone';
            $gone->email = 'gone@example.com';
            $gone->setTitle('Gone');
            $gone->setPassword('correct-horse-battery-9');
            $gone->save(true);
            $make('Theirs', 'PUBLIC', 'published', $gone);
            $gone->close();
            return true;
            PHP);

        [$exit, $stdout] = $this->console('ghost-export', $this->directory);
        $this->assertSame(0, $exit, $stdout);
        $posts = json_decode((string) file_get_contents($this->directory . '/export-1.json'), true, 512, JSON_THROW_ON_ERROR)['data']['posts'];
        $byTitle = array_column($posts, null, 'title');
        $this->assertArrayNotHasKey('Only mine', $byTitle);
        $this->assertArrayNotHasKey('Members only', $byTitle);
        $this->assertArrayNotHasKey('Theirs', $byTitle);
        $this->assertSame('draft', $byTitle['Not yet']['status']);
        $this->assertSame('published', $byTitle['First post']['status']);
        // the counts of what was left out are reported (two posts that are not public, one of an account being deleted)
        $this->assertMatchesRegularExpression('/\b2\b[^\n]*\n(?:[^\n]*\n)*[^\n]*\b1\b/', $stdout, 'it says how many posts were left out');

        [$exit, $stdout] = $this->console('ghost-export', $this->directory, '--force', '--include-private');
        $this->assertSame(0, $exit, $stdout);
        $byTitle = array_column(json_decode((string) file_get_contents($this->directory . '/export-1.json'), true, 512, JSON_THROW_ON_ERROR)['data']['posts'], null, 'title');
        foreach (['Only mine', 'Members only', 'Not yet'] as $title) {
            $this->assertSame('draft', $byTitle[$title]['status'], $title);
        }
        $this->assertNotSame('public', $byTitle['Only mine']['visibility']);
        $this->assertNotSame('public', $byTitle['Members only']['visibility']);
        $this->assertArrayNotHasKey('Theirs', $byTitle, 'the posts of an account being deleted are never written');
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
