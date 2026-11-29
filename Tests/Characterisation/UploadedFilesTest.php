<?php

declare(strict_types=1);

namespace Tests\Characterisation;

use Tests\Support\PrivateSiteTestCase;

/**
 * What a member sees when they upload files through the forms: a photo is stored and shown, a post with no file is refused, a media file
 * of another kind is refused, and a profile picture is taken only when it is a picture. Over HTTP on a site of the test's own.
 */
final class UploadedFilesTest extends PrivateSiteTestCase
{
    private const BOUNDARY = '----idno-upload-test-boundary';

    private string $cookie = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->cookie = $this->registerUser('ada');
    }

    /**
     * @param array<string, string> $fields
     * @param array<string, array{name: string, type: string, content: string}> $files
     *
     * @return array{array<string, string>, string}
     */
    private static function multipart(array $fields, array $files): array
    {
        $body = '';
        foreach ($fields as $name => $value) {
            $body .= '--' . self::BOUNDARY . "\r\nContent-Disposition: form-data; name=\"" . $name . "\"\r\n\r\n" . $value . "\r\n";
        }
        foreach ($files as $name => $file) {
            $body .= '--' . self::BOUNDARY . "\r\nContent-Disposition: form-data; name=\"" . $name . '"; filename="' . $file['name'] . "\"\r\nContent-Type: " . $file['type'] . "\r\n\r\n" . $file['content'] . "\r\n";
        }

        return [['Content-Type' => 'multipart/form-data; boundary=' . self::BOUNDARY], $body . '--' . self::BOUNDARY . "--\r\n"];
    }

    private static function png(): string
    {
        return (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==', true);
    }

    /**
     * @param array<string, string> $fields
     * @param array<string, array{name: string, type: string, content: string}> $files
     */
    private function post(string $path, array $fields, array $files): SiteResponse
    {
        // the session has one form token, which every form carries
        $form = $this->site()->request('GET', 'account/settings/', ['Cookie' => $this->cookie]);
        $this->assertSame(200, $form->status, $this->serverLog());
        $this->assertSame(1, preg_match('/name="__bTk" value="([0-9a-f]{64})"/', $form->body, $m), 'the settings form carries the token');
        [$headers, $body] = self::multipart(['__bTk' => $m[1]] + $fields, $files);

        return $this->site()->request('POST', $path, ['Cookie' => $this->cookie] + $headers, $body);
    }

    private function homePage(): string
    {
        return $this->site()->request('GET', '/', ['Cookie' => $this->cookie])->body;
    }

    // A photo that is uploaded must be published with its picture (a post that stores nothing, or none of its files, is the bug)
    public function testAPhotoUploadedThroughTheFormIsPublishedWithItsPicture(): void
    {
        $response = $this->post('photo/edit', ['title' => 'A tiny picture'], ['photo' => ['name' => 'tiny.png', 'type' => 'image/png', 'content' => self::png()]]);

        $this->assertSame(302, $response->status, substr($response->body, 0, 800) . $this->serverLog());
        $page = $this->site()->request('GET', (string) parse_url((string) $response->header('Location'), PHP_URL_PATH), ['Cookie' => $this->cookie]);
        $this->assertSame(200, $page->status);
        $this->assertMatchesRegularExpression('#/file/[a-f0-9]{32}/#', $page->body, 'the picture is attached and shown');
    }

    // A new photo post with no file chosen (the form sends empty photo[] slots) must publish nothing, send the browser back, and tell it why
    public function testANewPhotoPostWithNoFileIsRefused(): void
    {
        $response = $this->post('photo/edit', ['title' => 'No picture here'], ['photo[]' => ['name' => '', 'type' => 'application/octet-stream', 'content' => '']]);

        $this->assertSame(302, $response->status, 'the form is drawn again');
        $location = (string) $response->header('Location');
        $this->assertStringNotContainsString('/20', $location, 'and no post was made');
        $back = $this->site()->request('GET', (string) parse_url($location, PHP_URL_PATH), ['Cookie' => $this->cookie]);
        $this->assertStringContainsString('idno-message', $back->body, 'the member is told why, in a message');
        $this->assertStringNotContainsString('No picture here', $back->body);
    }

    // A file that is not an image must not become a photo
    public function testAFileThatIsNotAnImageIsNotAPhoto(): void
    {
        $this->post('photo/edit', ['title' => 'Not a picture'], ['photo' => ['name' => 'x.png', 'type' => 'image/png', 'content' => 'just some words']]);

        $this->assertStringNotContainsString('Not a picture', $this->homePage());
    }

    // A media upload that is not audio or video must be refused, not stored
    public function testAMediaFileThatIsNotMediaIsRefused(): void
    {
        $this->post('media/edit', ['title' => 'Not media'], ['media' => ['name' => 'notes.txt', 'type' => 'text/plain', 'content' => 'words']]);

        $this->assertStringNotContainsString('Not media', $this->homePage());
    }

    // A profile picture is taken when it is a picture, and a text file posted as one is ignored
    public function testAProfilePictureIsStoredOnlyWhenItIsAPicture(): void
    {
        $edit = fn (array $files) => $this->post('profile/ada', ['name' => 'Ada L'], $files);
        $icon = fn () => $this->runInSite('return (string) (\Idno\Entities\User::getByHandle("ada")->icon ?? "");');

        $edit(['avatar' => ['name' => 'a.txt', 'type' => 'text/plain', 'content' => 'not a picture']]);
        $this->assertSame('', $icon());

        $edit(['avatar' => ['name' => 'a.png', 'type' => 'image/png', 'content' => self::png()]]);
        $this->assertNotSame('', $icon());
    }

    // A valid audio file chosen in the media form must be stored with the post (the refusal paths alone would pass if every file were refused)
    public function testAnAudioFileIsStoredWithItsMediaPost(): void
    {
        $response = $this->post('media/edit', ['title' => 'A recording'], ['media' => ['name' => 'talk.mp3', 'type' => 'audio/mpeg', 'content' => 'ID3' . str_repeat("\0", 600)]]);

        $this->assertSame(302, $response->status, $this->serverLog());
        $names = $this->runInSite('$m = \\IdnoPlugins\\Media\\Media::get(["title" => "A recording"]); return array_map(fn ($a) => $a["filename"], $m ? $m[0]->getAttachments() : []);');
        $this->assertSame(['talk.mp3'], $names);
    }

    // A Micropub request carrying both a video and an audio file is an audio post (the last wins), and its stored file must be the audio, not the video
    public function testMicropubWithBothVideoAndAudioStoresTheFileOfThePostsType(): void
    {
        $key = $this->apiKeyOf('ada');
        $headers = ['X-IDNO-USERNAME' => 'ada', 'X-IDNO-SIGNATURE' => base64_encode(hash_hmac('sha256', '/micropub/endpoint', $key, true))];
        [$type, $body] = self::multipart(['name' => 'Both'], [
            'video' => ['name' => 'clip.mp4', 'type' => 'video/mp4', 'content' => 'ftyp' . str_repeat("\0", 600)],
            'audio' => ['name' => 'talk.mp3', 'type' => 'audio/mpeg', 'content' => 'ID3' . str_repeat("\0", 600)],
        ]);
        $response = $this->site()->request('POST', 'micropub/endpoint', $headers + $type, $body);

        $this->assertContains($response->status, [201, 202], $response->body . $this->serverLog());
        $names = $this->runInSite('$m = \\IdnoPlugins\\Media\\Media::get(["title" => "Both"]); return array_map(fn ($a) => $a["filename"], $m ? $m[0]->getAttachments() : []);');
        $this->assertSame(['talk.mp3'], $names);
    }
}
