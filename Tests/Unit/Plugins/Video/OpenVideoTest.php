<?php

declare(strict_types=1);

namespace Tests\Unit\Plugins\Video;

use IdnoPlugins\Video\Service\OpenVideo;
use IdnoPlugins\Video\VideoUrl;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * What a host or Bluesky answers when asked about a video is read as data, never printed: only an answer in the right form about the video that was
 * asked for gives a video, the player is built from ids and hosts that passed `VideoUrl::fromStored()`, and the one text taken from a host is a title,
 * as plain text. The answers below are recorded ones (the shape PeerTube's API, a Loops host's NodeInfo and Bluesky's public API give); no test here
 * reaches the network.
 */
final class OpenVideoTest extends TestCase
{
    private const UUID = '913b145c-ab72-4bea-a2a0-6ee692616414';
    private const SHORT = 'iWa2a6GGoZqnLinqgeaYR3';
    private const DID = 'did:plc:z72i7hdynmk6r22z27h6tvur';
    private const RKEY = '3n2opitysuc2j';
    private const CID = 'bafkreiapzmyzxc72yow7zhko4fgykat7ppbcvnz4wv7okwcwnesbasy5um';
    private const BLUESKY = 'https://public.api.bsky.app/xrpc/';

    /** @var list<string> the addresses asked for, in order */
    private array $asked = [];

    /**
     * A client that answers from a table of address => [status, body] (an array body is JSON); anything else is a 404.
     *
     * @param array<string, array{0: int, 1: string|array<mixed>}> $pages The status and the body each address answers with, by address
     */
    private function service(array $pages): OpenVideo
    {
        $this->asked = [];

        return new OpenVideo(new MockHttpClient(function (string $method, string $url) use ($pages): MockResponse {
            $this->asked[] = $url;
            $page = $pages[$url] ?? [404, 'Not found'];

            return new MockResponse(is_string($page[1]) ? $page[1] : json_encode($page[1], JSON_THROW_ON_ERROR), ['http_code' => $page[0]]);
        }));
    }

    /**
     * Gives the fields a PeerTube host sends for a video.
     *
     * @param array<string, mixed> $changes The fields that replace or add to the fixed ones
     *
     * @return array<string, mixed> The video's fields as the host answers
     */
    private static function peertubeVideo(array $changes = []): array
    {
        return $changes + [
            'uuid' => self::UUID,
            'shortUUID' => self::SHORT,
            'name' => 'Blender Studio Log 33',
            'embedPath' => '/videos/embed/' . self::SHORT,
            'aspectRatio' => 1.7778,
        ];
    }

    /**
     * Catches: a PeerTube address that is not confirmed by its host still becoming a video, or the host's player address ending up with the id the member
     * typed instead of the full one the host gave.
     */
    public function testAPeerTubeVideoIsConfirmedByItsHostAndKeptByItsFullId(): void
    {
        $api = 'https://video.blender.org/api/v1/videos/' . self::SHORT;
        $service = $this->service([$api => [200, self::peertubeVideo()]]);

        $found = $service->resolve(VideoUrl::candidate('https://video.blender.org/w/' . self::SHORT . '?start=90'));

        $this->assertSame([$api], $this->asked, 'one request, to the host in the address, over https');
        $this->assertNotNull($found);
        $video = $found['video'];
        $this->assertSame('video.blender.org', $video->getHost());
        $this->assertSame(self::UUID, $video->getId());
        $this->assertSame(90, $video->getStart());
        $this->assertSame('https://video.blender.org/videos/embed/' . self::UUID . '?start=90s', $video->getEmbedUrl());
        $this->assertNotSame('', $video->getSandbox(), 'a host nobody has vouched for gets a sandboxed frame');
        $this->assertSame('Blender Studio Log 33', $found['title']);
    }

    /**
     * Catches: a host answering about another video, or with a player path of its own choosing, getting its answer accepted.
     */
    public function testAnAnswerAboutAnotherVideoOrWithAnotherPlayerPathIsRefused(): void
    {
        $api = 'https://tube.example.org/api/v1/videos/' . self::UUID;
        $candidate = VideoUrl::candidate('https://tube.example.org/videos/watch/' . self::UUID);

        foreach ([
            'another uuid' => self::peertubeVideo(['uuid' => '00000000-ab72-4bea-a2a0-6ee692616414']),
            'a uuid with markup' => self::peertubeVideo(['uuid' => '"><script>alert(1)</script>']),
            'another player path' => self::peertubeVideo(['uuid' => self::UUID, 'embedPath' => '//evil.example/embed']),
            'no player path' => ['uuid' => self::UUID, 'shortUUID' => self::SHORT],
        ] as $case => $answer) {
            $this->assertNull($this->service([$api => [200, $answer]])->resolve($candidate), $case);
        }
        $this->assertNull($this->service([$api => [404, 'Not found']])->resolve($candidate), 'a host without the video');
        $this->assertNull($this->service([$api => [200, 'not json at all']])->resolve($candidate), 'an answer that is not JSON');
        $this->assertNull($this->service([$api => [200, '[1, 2, 3]']])->resolve($candidate), 'an answer that is a list, not an object');
        $this->assertNull($this->service([$api => [200, str_repeat('a', OpenVideo::MAX_ANSWER + 10)]])->resolve($candidate), 'an answer larger than is read');
    }

    /**
     * Catches: markup in a host's title (or an over-long one) reaching the post. What the host says is text, tags taken out, of a bounded length; the
     * template escapes it again where it is printed.
     */
    public function testATitleFromAHostIsPlainTextOfABoundedLength(): void
    {
        $api = 'https://tube.example.org/api/v1/videos/' . self::UUID;
        $candidate = VideoUrl::candidate('https://tube.example.org/videos/watch/' . self::UUID);

        $found = $this->service([$api => [200, self::peertubeVideo(['name' => "A <b>big</b>\n  <script>alert(1)</script>day" . str_repeat('x', 400), 'embedPath' => '/videos/embed/' . self::UUID])]])->resolve($candidate);

        $this->assertNotNull($found);
        $this->assertStringNotContainsString('<', $found['title']);
        $this->assertStringStartsWith('A big alert(1)dayxxx', $found['title']);
        $this->assertSame(OpenVideo::MAX_TITLE, mb_strlen($found['title']));

        $none = $this->service([$api => [200, self::peertubeVideo(['name' => ['not', 'text'], 'embedPath' => '/videos/embed/' . self::UUID])]])->resolve($candidate);
        $this->assertSame('', $none['title'] ?? null, 'a title that is not text is no title');
    }

    /**
     * Catches: an address on this machine or a private network being asked about a video, or a host being sent anything over plain http. The host is held
     * to a domain name before any request is made (the remote client refuses what a domain name resolves to on a private network, on every redirect).
     */
    public function testAnAddressOnThisMachineOrAPrivateNetworkIsNeverAsked(): void
    {
        $service = $this->service([]);

        foreach (['127.0.0.1', '10.0.0.1', '169.254.169.254', '192.168.1.5', '[::1]', 'localhost', '2130706433', 'tube.example.org:8443', 'user@tube.example.org'] as $host) {
            $candidate = ['provider' => 'peertube', 'host' => $host, 'id' => self::UUID, 'start' => 0];
            $this->assertNull($service->resolve($candidate), $host);
            $this->assertNull($service->resolve(['provider' => 'loops'] + $candidate), $host);
            $this->assertNull(VideoUrl::candidate('https://' . $host . '/w/' . self::SHORT), $host);
        }
        $this->assertNull($service->resolve(['provider' => 'peertube', 'host' => 'www.youtube.com', 'id' => self::UUID, 'start' => 0]), 'a host with a service of its own is never asked');
        $this->assertNull($service->resolve('https://tube.example.org/w/' . self::SHORT), 'only a candidate is resolved');
        $this->assertSame([], $this->asked, 'nothing was asked');
    }

    /**
     * Catches: a transport failure while asking a host (down, too slow, refused by the remote client) turning into an error page instead of "not found".
     */
    public function testAHostThatCannotBeReachedGivesNoVideo(): void
    {
        $down = new OpenVideo(new MockHttpClient(static fn (): MockResponse => new MockResponse('', ['error' => 'connection refused'])));

        $this->assertNull($down->resolve(VideoUrl::candidate('https://tube.example.org/w/' . self::SHORT)));
        $this->assertNull($down->resolve(VideoUrl::candidate('https://bsky.app/profile/bsky.app/post/' . self::RKEY)));
    }

    /**
     * Catches: a Loops address becoming a video without its host saying it runs Loops, or following a NodeInfo link that points at another host.
     */
    public function testALoopsVideoNeedsItsHostToSayItRunsLoops(): void
    {
        $index = 'https://loops.school.example/.well-known/nodeinfo';
        $info = 'https://loops.school.example/nodeinfo/2.1';
        $candidate = VideoUrl::candidate('https://loops.school.example/v/gm_hz4W_iG?t=7');
        $links = static fn (string $href): array => ['links' => [['rel' => 'http://nodeinfo.diaspora.software/ns/schema/2.1', 'href' => $href]]];

        $found = $this->service([$index => [200, $links($info)], $info => [200, ['software' => ['name' => 'loops']]]])->resolve($candidate);
        $this->assertNotNull($found);
        $this->assertSame('https://loops.school.example/embed/gm_hz4W_iG?t=7', $found['video']->getEmbedUrl());
        $this->assertTrue($found['video']->isPortrait());

        $this->assertNull($this->service([$index => [200, $links($info)], $info => [200, ['software' => ['name' => 'mastodon']]]])->resolve($candidate), 'another software');
        $elsewhere = 'https://evil.example/nodeinfo/2.1';
        $this->assertNull($this->service([$index => [200, $links($elsewhere)], $elsewhere => [200, ['software' => ['name' => 'loops']]]])->resolve($candidate), 'a description on another host');
        $this->assertSame([$index], $this->asked, 'the other host was not asked');
    }

    /**
     * Catches: a Bluesky post without a video, or an answer about another post, becoming a player; and the stream and picture addresses being built
     * from anything but Bluesky's fixed video host and the checked identity and content id.
     */
    public function testABlueskyVideoComesFromBlueskysPublicApiAndPlaysFromItsVideoHost(): void
    {
        $uri = 'at://' . self::DID . '/app.bsky.feed.post/' . self::RKEY;
        $handle = self::BLUESKY . 'com.atproto.identity.resolveHandle?handle=bsky.app';
        $post = self::BLUESKY . 'app.bsky.feed.getPosts?uris=' . rawurlencode($uri);
        $embed = [
            '$type' => 'app.bsky.embed.video#view',
            'cid' => self::CID,
            'aspectRatio' => ['width' => 1080, 'height' => 1620],
        ];
        $answer = static fn (array $embed, ?string $uri_ = null): array => ['posts' => [['uri' => $uri_ ?? $uri, 'embed' => $embed, 'record' => ['text' => 'A <b>new</b> share sheet']]]];
        $candidate = VideoUrl::candidate('https://bsky.app/profile/bsky.app/post/' . self::RKEY);

        $service = $this->service([$handle => [200, ['did' => self::DID]], $post => [200, $answer($embed)]]);
        $found = $service->resolve($candidate);
        $this->assertNotNull($found);
        foreach ($this->asked as $url) {
            $this->assertStringStartsWith(self::BLUESKY, $url, 'only Bluesky\'s public API is asked');
        }
        $video = $found['video'];
        $this->assertTrue($video->isNative());
        $this->assertSame('', $video->getEmbedUrl(), 'no frame for a Bluesky video');
        $this->assertSame('https://video.bsky.app/watch/did%3Aplc%3Az72i7hdynmk6r22z27h6tvur/' . self::CID . '/playlist.m3u8', $video->getStreamUrl());
        $this->assertSame('https://video.bsky.app/watch/did%3Aplc%3Az72i7hdynmk6r22z27h6tvur/' . self::CID . '/thumbnail.jpg', $video->getPosterUrl());
        $this->assertTrue($video->isPortrait());
        $this->assertSame('', $found['title'], 'the post\'s text is never taken as a title');

        $quoted = ['$type' => 'app.bsky.embed.recordWithMedia#view', 'media' => $embed];
        $this->assertNotNull($this->service([$handle => [200, ['did' => self::DID]], $post => [200, $answer($quoted)]])->resolve($candidate), 'a video beside a quoted post');

        $this->assertNull($this->service([$handle => [200, ['did' => self::DID]], $post => [200, $answer(['$type' => 'app.bsky.embed.images#view'])]])->resolve($candidate), 'a post with pictures only');
        $this->assertNull($this->service([$handle => [200, ['did' => self::DID]], $post => [200, $answer($embed, 'at://' . self::DID . '/app.bsky.feed.post/aaaaaaaaaaaaa')]])->resolve($candidate), 'an answer about another post');
        $this->assertNull($this->service([$handle => [200, ['did' => 'did:evil:x']], $post => [200, $answer($embed)]])->resolve($candidate), 'a handle that resolves to something that is no identity');
        $this->assertNull($this->service([$handle => [200, ['did' => self::DID]], $post => [200, $answer(['cid' => '"><script>'] + $embed)]])->resolve($candidate), 'a content id with markup');
    }

    /**
     * Catches: an answer that arrives after a redirect off https or to another host (a host a member named sending the site elsewhere) being read as that host's own.
     */
    public function testAnAnswerFromAnotherHostOrOverPlainHttpAfterARedirectIsNotAccepted(): void
    {
        $candidate = VideoUrl::candidate('https://tube.example.org/videos/watch/' . self::UUID);
        $body = json_encode(self::peertubeVideo(['embedPath' => '/videos/embed/' . self::UUID]), JSON_THROW_ON_ERROR);
        foreach (['http://tube.example.org/api/v1/videos/' . self::UUID, 'https://evil.example/api/v1/videos/' . self::UUID] as $finalUrl) {
            $service = new OpenVideo(new MockHttpClient(static fn (): MockResponse => new MockResponse($body, ['http_code' => 200, 'response_headers' => [], 'url' => $finalUrl])));
            $this->assertNull($service->resolve($candidate), $finalUrl);
        }
    }
}
