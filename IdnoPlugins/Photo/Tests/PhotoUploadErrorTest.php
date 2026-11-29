<?php

declare(strict_types=1);

namespace IdnoPlugins\Photo\Tests;

use Tests\Support\PostsFiles;
use Tests\Support\PrivateSiteTestCase;

/**
 * A photo post is never saved without its photo, and never with only some of its photos. The site's server refuses files over 1 KB here,
 * so a refused file is a real one: PHP reports an error code and keeps no file.
 */
final class PhotoUploadErrorTest extends PrivateSiteTestCase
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

    private static function png(): string
    {
        return (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==', true);
    }

    private function bigFile(): array
    {
        return ['name' => 'baby.jpg', 'type' => 'image/jpeg', 'content' => str_repeat('x', 4096)];
    }

    private function photoPosts(): int
    {
        return (int) $this->runInSite('return count(\IdnoPlugins\Photo\Photo::get([], [], 50) ?: []);');
    }

    private function storedFiles(): int
    {
        $count = 0;
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->uploadDirectory(), \FilesystemIterator::SKIP_DOTS)) as $file) {
            if (str_ends_with($file->getFilename(), '.file')) {
                $count++;
            }
        }

        return $count;
    }

    // A photo over the server's limit used to be published as a post with no photo and no message
    public function testAPhotoOverTheLimitStoresNothingAndSaysTheLimit(): void
    {
        $response = $this->postFiles($this->cookie, 'photo/edit', ['title' => 'Too big'], ['photo[]' => $this->bigFile()]);

        $this->assertSame(302, $response->status, $this->serverLog());
        $this->assertSame(0, $this->photoPosts(), 'no post was made');
        $page = $this->followRedirect($this->cookie, $response);
        $this->assertStringContainsString('idno-message', $page->body, 'the member is told why');
        $this->assertStringContainsString('1 KB', $page->body, 'and what the limit is');
    }

    // A new photo post with no photo chosen (the form sends empty slots) used to be published without one
    public function testANewPhotoPostWithNoPhotoIsNotSaved(): void
    {
        $response = $this->postFiles($this->cookie, 'photo/edit', ['title' => 'No photo'], ['photo[]' => ['name' => '', 'type' => 'application/octet-stream', 'content' => '']]);

        $this->assertSame(302, $response->status, $this->serverLog());
        $this->assertSame(0, $this->photoPosts());
        $this->assertStringContainsString('idno-message', $this->followRedirect($this->cookie, $response)->body);
    }

    // One refused file among good ones must not leave the good ones stored (a stray file, or a post with some of its photos)
    public function testOneRefusedFileOfSeveralStoresNone(): void
    {
        $response = $this->postFiles($this->cookie, 'photo/edit', ['title' => 'Two photos'], [['field' => 'photo[]', 'name' => 'a.png', 'type' => 'image/png', 'content' => self::png()], ['field' => 'photo[]'] + $this->bigFile()]);

        $this->assertSame(302, $response->status, $this->serverLog());
        $this->assertSame(0, $this->photoPosts());
        $this->assertSame(0, $this->storedFiles(), 'the good photo was not stored either');
    }
}
