<?php

declare(strict_types=1);

namespace IdnoPlugins\Media\Tests;

use Tests\Support\PostsFiles;
use Tests\Support\PrivateSiteTestCase;

/**
 * An audio or video file the server refused (here, anything over 1 KB) is reported and saves nothing, for a new post and for an existing
 * one whose file was being replaced: before, the post's other changes were saved and the file was silently dropped.
 */
final class MediaUploadErrorTest extends PrivateSiteTestCase
{
    use PostsFiles;

    private string $cookie = '';

    protected function siteIni(): array
    {
        return ['upload_max_filesize' => '1K'];
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->cookie = $this->registerUser('ada');
    }

    private function bigFile(): array
    {
        return ['name' => 'talk.mp3', 'type' => 'audio/mpeg', 'content' => str_repeat('x', 4096)];
    }

    public function testARefusedFileIsReportedNotDropped(): void
    {
        $response = $this->postFiles($this->cookie, 'media/edit', ['title' => 'Too big'], ['media' => $this->bigFile()]);

        $this->assertSame(302, $response->status, $this->serverLog());
        $this->assertSame(0, (int) $this->runInSite('return count(\IdnoPlugins\Media\Media::get([], [], 50) ?: []);'), 'no post was made');
        $this->assertStringContainsString('idno-message', $this->followRedirect($this->cookie, $response)->body, 'the member is told why');
    }

    public function testAReplacementFileThatWasRefusedChangesNothing(): void
    {
        $id = $this->runInSite('$m = new \IdnoPlugins\Media\Media(); $m->title = "Earlier recording"; $m->setAccess("PUBLIC"); $m->save(true); return $m->getID();');

        $response = $this->postFiles($this->cookie, 'media/edit/' . $id, ['title' => 'Renamed'], ['media' => $this->bigFile()]);

        $this->assertSame(302, $response->status, $this->serverLog());
        $this->assertSame('Earlier recording', $this->runInSite('return \IdnoPlugins\Media\Media::getByID(' . $this->literal($id) . ')->title;'), 'the other changes were not saved');
        $this->assertStringContainsString('idno-message', $this->followRedirect($this->cookie, $response)->body);
    }
}
