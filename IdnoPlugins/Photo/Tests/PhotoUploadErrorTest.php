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

    /** Makes the site refuse uploads over 1 KB. */
    protected function siteIni(): array
    {
        return ['upload_max_filesize' => '1K'];
    }

    /** Registers the member who posts. */
    protected function setUp(): void
    {
        parent::setUp();
        $this->cookie = $this->registerUser('ada');
    }

    /** The bytes of a valid one-pixel PNG, small enough to pass the upload limit. */
    private static function png(): string
    {
        return (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==', true);
    }

    /** An upload field description for a 4 KB image, over the upload limit. */
    private function bigFile(): array
    {
        return ['name' => 'baby.jpg', 'type' => 'image/jpeg', 'content' => str_repeat('x', 4096)];
    }

    /** How many photo posts the site holds. */
    private function photoPosts(): int
    {
        return (int) $this->runInSite('return count(\IdnoPlugins\Photo\Photo::get([], [], 50) ?: []);');
    }

    /** How many stored file records (`.file` files) are in the upload directory. */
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
        $response = $this->postFiles($this->cookie, 'photo/edit', ['title' => 'Too big', 'body' => 'A caption I typed'], ['photo[]' => $this->bigFile()]);

        // the form is drawn again where it was posted, with what was typed, the reason and the limit (the member does not retype the post)
        $this->assertSame(400, $response->status, $this->serverLog());
        $this->assertSame(0, $this->photoPosts(), 'no post was made');
        $this->assertSame(0, $this->storedFiles(), 'no file was left behind');
        $this->assertStringContainsString('idno-message', $response->body, 'the member is told why');
        $this->assertStringContainsString('1 KB', $response->body, 'and what the limit is');
        $this->assertStringContainsString('value="Too big"', $response->body, 'and what was typed is still in the form');
        $this->assertStringContainsString('A caption I typed', $response->body, 'the words of the caption too');
    }

    // A new photo post with no photo chosen (the form sends empty slots) used to be published without one
    public function testANewPhotoPostWithNoPhotoIsNotSaved(): void
    {
        $response = $this->postFiles($this->cookie, 'photo/edit', ['title' => 'No photo'], ['photo[]' => ['name' => '', 'type' => 'application/octet-stream', 'content' => '']]);

        $this->assertSame(400, $response->status, $this->serverLog());
        $this->assertSame(0, $this->photoPosts());
        $this->assertStringContainsString('idno-message', $response->body);
        $this->assertStringContainsString('value="No photo"', $response->body);
    }

    // One refused file among good ones must not leave the good ones stored (a stray file, or a post with some of its photos)
    public function testOneRefusedFileOfSeveralStoresNone(): void
    {
        $response = $this->postFiles($this->cookie, 'photo/edit', ['title' => 'Two photos'], [['field' => 'photo[]', 'name' => 'a.png', 'type' => 'image/png', 'content' => self::png()], ['field' => 'photo[]'] + $this->bigFile()]);

        $this->assertSame(400, $response->status, $this->serverLog());
        $this->assertSame(0, $this->photoPosts());
        $this->assertSame(0, $this->storedFiles(), 'the good photo was not stored either');
    }
}
