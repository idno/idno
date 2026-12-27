<?php

declare(strict_types=1);

namespace Tests\Unit\Plugins\Video;

use IdnoPlugins\Video\VideoUrl;
use PHPUnit\Framework\TestCase;

/**
 * VideoUrl turns the address of a video into a provider, an id and a player address. It makes no network request, and it refuses anything that is
 * not plainly an address on one of the supported services (YouTube, Vimeo, Dailymotion, TikTok: recognised from the address alone; PeerTube, Loops and
 * Bluesky: only read as a candidate, because the host or the API has to confirm it). Catches: a frame whose address a member typed, an address of
 * this machine or its private network being treated as a video host, and a stored record that was changed by hand becoming markup.
 */
final class VideoUrlTest extends TestCase
{
    private const UUID = '913b145c-ab72-4bea-a2a0-6ee692616414';
    private const SHORT = 'iWa2a6GGoZqnLinqgeaYR3';
    private const DID = 'did:plc:z72i7hdynmk6r22z27h6tvur';
    private const RKEY = '3n2opitysuc2j';

    /**
     * Address, provider, id, embed address, start time in seconds, portrait.
     */
    public static function recognised(): array
    {
        $yt = 'https://www.youtube-nocookie.com/embed/dQw4w9WgXcQ';

        return [
            'YouTube watch'              => ['https://www.youtube.com/watch?v=dQw4w9WgXcQ', 'youtube', 'dQw4w9WgXcQ', $yt, 0, false],
            'YouTube watch, no www'      => ['https://youtube.com/watch?v=dQw4w9WgXcQ', 'youtube', 'dQw4w9WgXcQ', $yt, 0, false],
            'YouTube mobile'             => ['https://m.youtube.com/watch?v=dQw4w9WgXcQ&feature=share', 'youtube', 'dQw4w9WgXcQ', $yt, 0, false],
            'YouTube music'              => ['https://music.youtube.com/watch?v=dQw4w9WgXcQ', 'youtube', 'dQw4w9WgXcQ', $yt, 0, false],
            'YouTube, v not first'       => ['https://www.youtube.com/watch?list=PL123&v=dQw4w9WgXcQ', 'youtube', 'dQw4w9WgXcQ', $yt, 0, false],
            'YouTube, upper-case host'   => ['https://WWW.YouTube.com/watch?v=dQw4w9WgXcQ', 'youtube', 'dQw4w9WgXcQ', $yt, 0, false],
            'YouTube, spaces around'     => ["  https://www.youtube.com/watch?v=dQw4w9WgXcQ \n", 'youtube', 'dQw4w9WgXcQ', $yt, 0, false],
            'YouTube start in seconds'   => ['https://www.youtube.com/watch?v=dQw4w9WgXcQ&t=90', 'youtube', 'dQw4w9WgXcQ', $yt . '?start=90', 90, false],
            'YouTube start with s'       => ['https://www.youtube.com/watch?v=dQw4w9WgXcQ&t=90s', 'youtube', 'dQw4w9WgXcQ', $yt . '?start=90', 90, false],
            'YouTube start h m s'        => ['https://www.youtube.com/watch?v=dQw4w9WgXcQ&t=1h2m3s', 'youtube', 'dQw4w9WgXcQ', $yt . '?start=3723', 3723, false],
            'YouTube start m s'          => ['https://youtu.be/dQw4w9WgXcQ?t=1m30s', 'youtube', 'dQw4w9WgXcQ', $yt . '?start=90', 90, false],
            'YouTube start parameter'    => ['https://www.youtube.com/embed/dQw4w9WgXcQ?start=42', 'youtube', 'dQw4w9WgXcQ', $yt . '?start=42', 42, false],
            'YouTube start in fragment'  => ['https://www.youtube.com/watch?v=dQw4w9WgXcQ#t=45', 'youtube', 'dQw4w9WgXcQ', $yt . '?start=45', 45, false],
            'YouTube, nonsense start'    => ['https://www.youtube.com/watch?v=dQw4w9WgXcQ&t=soon', 'youtube', 'dQw4w9WgXcQ', $yt, 0, false],
            'youtu.be'                   => ['https://youtu.be/dQw4w9WgXcQ', 'youtube', 'dQw4w9WgXcQ', $yt, 0, false],
            'youtu.be with si'           => ['https://youtu.be/dQw4w9WgXcQ?si=AbCdEf123456', 'youtube', 'dQw4w9WgXcQ', $yt, 0, false],
            'YouTube shorts'             => ['https://www.youtube.com/shorts/aBc-_123XyZ', 'youtube', 'aBc-_123XyZ', 'https://www.youtube-nocookie.com/embed/aBc-_123XyZ', 0, true],
            'YouTube shorts, slash'      => ['https://youtube.com/shorts/aBc-_123XyZ/?feature=share', 'youtube', 'aBc-_123XyZ', 'https://www.youtube-nocookie.com/embed/aBc-_123XyZ', 0, true],
            'YouTube live'               => ['https://www.youtube.com/live/dQw4w9WgXcQ?si=abc', 'youtube', 'dQw4w9WgXcQ', $yt, 0, false],
            'YouTube embed'              => ['https://www.youtube.com/embed/dQw4w9WgXcQ', 'youtube', 'dQw4w9WgXcQ', $yt, 0, false],
            'YouTube no-cookie embed'    => ['https://www.youtube-nocookie.com/embed/dQw4w9WgXcQ', 'youtube', 'dQw4w9WgXcQ', $yt, 0, false],
            'Vimeo'                      => ['https://vimeo.com/76979871', 'vimeo', '76979871', 'https://player.vimeo.com/video/76979871?dnt=1', 0, false],
            'Vimeo www'                  => ['https://www.vimeo.com/76979871/', 'vimeo', '76979871', 'https://player.vimeo.com/video/76979871?dnt=1', 0, false],
            'Vimeo unlisted'             => ['https://vimeo.com/76979871/0a1b2c3d4e', 'vimeo', '76979871', 'https://player.vimeo.com/video/76979871?h=0a1b2c3d4e&dnt=1', 0, false],
            'Vimeo unlisted, h'          => ['https://vimeo.com/76979871?h=0a1b2c3d4e', 'vimeo', '76979871', 'https://player.vimeo.com/video/76979871?h=0a1b2c3d4e&dnt=1', 0, false],
            'Vimeo channel'              => ['https://vimeo.com/channels/staffpicks/76979871', 'vimeo', '76979871', 'https://player.vimeo.com/video/76979871?dnt=1', 0, false],
            'Vimeo group'                => ['https://vimeo.com/groups/journalism/videos/76979871', 'vimeo', '76979871', 'https://player.vimeo.com/video/76979871?dnt=1', 0, false],
            'Vimeo player'               => ['https://player.vimeo.com/video/76979871?h=0a1b2c3d4e', 'vimeo', '76979871', 'https://player.vimeo.com/video/76979871?h=0a1b2c3d4e&dnt=1', 0, false],
            'Vimeo start'                => ['https://vimeo.com/76979871#t=1m5s', 'vimeo', '76979871', 'https://player.vimeo.com/video/76979871?dnt=1#t=65s', 65, false],
            'Dailymotion'                => ['https://www.dailymotion.com/video/x8abc12', 'dailymotion', 'x8abc12', 'https://geo.dailymotion.com/player.html?video=x8abc12', 0, false],
            'Dailymotion with a title'   => ['https://www.dailymotion.com/video/x8abc12_a-title-here_news', 'dailymotion', 'x8abc12', 'https://geo.dailymotion.com/player.html?video=x8abc12', 0, false],
            'Dailymotion, no www'        => ['https://dailymotion.com/video/x8abc12?playlist=x6', 'dailymotion', 'x8abc12', 'https://geo.dailymotion.com/player.html?video=x8abc12', 0, false],
            'Dailymotion embed'          => ['https://www.dailymotion.com/embed/video/x8abc12', 'dailymotion', 'x8abc12', 'https://geo.dailymotion.com/player.html?video=x8abc12', 0, false],
            'Dailymotion start'          => ['https://www.dailymotion.com/video/x8abc12?start=30', 'dailymotion', 'x8abc12', 'https://geo.dailymotion.com/player.html?video=x8abc12&startTime=30', 30, false],
            'Dailymotion player'         => ['https://geo.dailymotion.com/player.html?video=x8abc12', 'dailymotion', 'x8abc12', 'https://geo.dailymotion.com/player.html?video=x8abc12', 0, false],
            'dai.ly'                     => ['https://dai.ly/x8abc12', 'dailymotion', 'x8abc12', 'https://geo.dailymotion.com/player.html?video=x8abc12', 0, false],
            'TikTok'                     => ['https://www.tiktok.com/@scout2015/video/6718335390845095173', 'tiktok', '6718335390845095173', 'https://www.tiktok.com/player/v1/6718335390845095173', 0, true],
            'TikTok with a query'        => ['https://www.tiktok.com/@some.user_1/video/6718335390845095173?is_from_webapp=1&lang=en', 'tiktok', '6718335390845095173', 'https://www.tiktok.com/player/v1/6718335390845095173', 0, true],
            'TikTok, no www'             => ['https://tiktok.com/@scout2015/video/6718335390845095173', 'tiktok', '6718335390845095173', 'https://www.tiktok.com/player/v1/6718335390845095173', 0, true],
            'TikTok mobile'              => ['https://m.tiktok.com/v/6718335390845095173.html', 'tiktok', '6718335390845095173', 'https://www.tiktok.com/player/v1/6718335390845095173', 0, true],
            'TikTok player'              => ['https://www.tiktok.com/player/v1/6718335390845095173', 'tiktok', '6718335390845095173', 'https://www.tiktok.com/player/v1/6718335390845095173', 0, true],
        ];
    }

    /**
     * Every form of address the four services give out is recognised, with the right id, start time and player address.
     *
     * @dataProvider recognised
     *
     * @param string $address the address as a member typed it
     * @param string $provider the provider it must be recognised as
     * @param string $id the video id it must give
     * @param string $embed the player address it must give
     * @param int $start the start time in seconds it must give
     * @param bool $portrait whether the video must be taken as a portrait one
     */
    public function testRecognisedAddress($address, $provider, $id, $embed, $start, $portrait)
    {
        $video = VideoUrl::parse($address);

        $this->assertInstanceOf(VideoUrl::class, $video, "$address should be recognised.");
        $this->assertSame($provider, $video->getProvider());
        $this->assertSame($id, $video->getId());
        $this->assertSame($start, $video->getStart());
        $this->assertSame($portrait, $video->isPortrait());
        $this->assertSame($embed, $video->getEmbedUrl());
        $this->assertEmbedAddressIsAllowed($video->getEmbedUrl());
    }

    /**
     * What is stored for a recognised address gives the same video back.
     *
     * @dataProvider recognised
     *
     * @param string $address the address as a member typed it
     * @param string $provider the provider it is recognised as, which is stored
     * @param string $id the video id, which is stored
     * @param string $embed the player address both the address and the stored parts must give
     */
    public function testStoredPartsGiveTheSameEmbedAddress($address, $provider, $id, $embed)
    {
        $video = VideoUrl::parse($address);
        $again = VideoUrl::fromStored($video->getProvider(), $video->getId(), $video->getStart(), $video->getKey(), $video->isPortrait());

        $this->assertInstanceOf(VideoUrl::class, $again);
        $this->assertSame($embed, $again->getEmbedUrl());
    }

    /**
     * Values that are no video address: not text, not https, another host, or an id of the wrong shape.
     *
     * @return array<string, array{mixed}> one case per kind of bad value, named by it, holding the value
     */
    public static function refused(): array
    {
        return [
            'nothing'                        => [''],
            'null'                           => [null],
            'an array'                       => [['https://youtu.be/dQw4w9WgXcQ']],
            'words'                          => ['my holiday video'],
            'javascript'                     => ['javascript:alert(1)'],
            'javascript with a host'         => ['javascript://www.youtube.com/watch?v=dQw4w9WgXcQ'],
            'data'                           => ['data:text/html,<script>alert(1)</script>'],
            'http'                           => ['http://www.youtube.com/watch?v=dQw4w9WgXcQ'],
            'ftp'                            => ['ftp://www.youtube.com/watch?v=dQw4w9WgXcQ'],
            'no scheme'                      => ['www.youtube.com/watch?v=dQw4w9WgXcQ'],
            'protocol-relative'              => ['//www.youtube.com/watch?v=dQw4w9WgXcQ'],
            'look-alike host'                => ['https://youtube.com.evil.example/watch?v=dQw4w9WgXcQ'],
            'look-alike host, suffix'        => ['https://notyoutube.com/watch?v=dQw4w9WgXcQ'],
            'look-alike host, hyphen'        => ['https://www.youtube.com-evil.example/watch?v=dQw4w9WgXcQ'],
            'look-alike host, trailing dot'  => ['https://www.youtube.com./watch?v=dQw4w9WgXcQ'],
            'provider in the path'           => ['https://evil.example/www.youtube.com/watch?v=dQw4w9WgXcQ'],
            'provider in the query'          => ['https://evil.example/?u=https://www.youtube.com/watch?v=dQw4w9WgXcQ'],
            'userinfo'                       => ['https://user:pass@www.youtube.com/watch?v=dQw4w9WgXcQ'],
            'userinfo, look-alike'           => ['https://www.youtube.com@evil.example/watch?v=dQw4w9WgXcQ'],
            'userinfo, user only'            => ['https://www.youtube.com:443@evil.example/watch?v=dQw4w9WgXcQ'],
            'backslash host'                 => ['https://evil.example\\@www.youtube.com/watch?v=dQw4w9WgXcQ'],
            'a port'                         => ['https://www.youtube.com:8443/watch?v=dQw4w9WgXcQ'],
            'id with a quote'                => ['https://www.youtube.com/watch?v=dQw4w9WgXc"'],
            'id with quotes and a handler'   => ['https://www.youtube.com/watch?v=x" onload="alert(1)'],
            'id with angle brackets'         => ['https://www.youtube.com/watch?v=<script>x</script>'],
            'id with encoded brackets'       => ['https://www.youtube.com/watch?v=%3Cscript%3E'],
            'id too short'                   => ['https://www.youtube.com/watch?v=dQw4w9WgXc'],
            'id too long'                    => ['https://www.youtube.com/watch?v=dQw4w9WgXcQQ'],
            'id as an array'                 => ['https://www.youtube.com/watch?v[]=dQw4w9WgXcQ'],
            'no id'                          => ['https://www.youtube.com/watch'],
            'YouTube channel'                => ['https://www.youtube.com/@somechannel'],
            'YouTube playlist'               => ['https://www.youtube.com/playlist?list=PL1234567890'],
            'youtu.be, extra path'           => ['https://youtu.be/dQw4w9WgXcQ/extra'],
            'shorts, path traversal'         => ['https://www.youtube.com/shorts/../watch'],
            'Vimeo, not a number'            => ['https://vimeo.com/about'],
            'Vimeo, quote in the key'        => ['https://vimeo.com/76979871?h=0a1b2c"3d4e'],
            'Vimeo, number too long'         => ['https://vimeo.com/7697987176979871769798'],
            'Dailymotion, quote'             => ['https://www.dailymotion.com/video/x8ab"c12'],
            'Dailymotion, upper case'        => ['https://www.dailymotion.com/video/X8ABC12<'],
            'Dailymotion player, other page' => ['https://geo.dailymotion.com/other.html?video=x8abc12'],
            'TikTok profile'                 => ['https://www.tiktok.com/@scout2015'],
            'TikTok short link'              => ['https://vm.tiktok.com/ZMabcdefg/'],
            'TikTok, id not a number'        => ['https://www.tiktok.com/@scout2015/video/67183353908450abc'],
            'TikTok, handle with a bracket'  => ['https://www.tiktok.com/@<b>/video/6718335390845095173/"><script>'],
            'PeerTube'                       => ['https://peertube.example/w/kkGMgK9ZtnKfYAgnEtQxbv'],
            'PeerTube, uuid'                 => ['https://peertube.example/videos/watch/9c9de5e8-0a1e-484a-b099-e80766180a6d'],
            'a new line in the address'      => ["https://www.youtube.com/watch?v=dQw4w9WgXcQ\nhttps://evil.example/"],
            'a tab in the host'              => ["https://www.you\ttube.com/watch?v=dQw4w9WgXcQ"],
            'a null byte'                    => ["https://www.youtube.com/watch?v=dQw4w9WgXcQ\0"],
            'very long'                      => ['https://www.youtube.com/watch?v=dQw4w9WgXcQ&x=' . str_repeat('a', 3000)],
        ];
    }

    /**
     * An address on another host, over http, with userinfo or a port, or with an id of the wrong shape is refused: it would become the src of a frame.
     *
     * @dataProvider refused
     *
     * @param mixed $address the value that must be refused
     */
    public function testRefusedAddress($address)
    {
        $this->assertNull(VideoUrl::parse($address));
    }

    /**
     * Stored parts of a video as they might be after a change by hand: an unknown provider, an id of the wrong shape or of another provider, a key with markup.
     *
     * @return array<string, array{mixed, mixed, int, string}> one case per kind of change, named by it: provider, id, start, key
     */
    public static function tamperedStoredParts(): array
    {
        return [
            'unknown provider'         => ['evil', 'dQw4w9WgXcQ', 0, ''],
            'provider is an address'   => ['https://evil.example/', 'dQw4w9WgXcQ', 0, ''],
            'provider, upper case'     => ['YouTube', 'dQw4w9WgXcQ', 0, ''],
            'provider is empty'        => ['', 'dQw4w9WgXcQ', 0, ''],
            'provider is an array'     => [['youtube'], 'dQw4w9WgXcQ', 0, ''],
            'id with a quote'          => ['youtube', 'dQw4w9WgXc"', 0, ''],
            'id with markup'           => ['youtube', '"><script>alert(1)</script>', 0, ''],
            'id is a path'             => ['youtube', '../../evil', 0, ''],
            'id with a host'           => ['youtube', 'x@evil.exam', 0, ''],
            'id with a new line'       => ['youtube', "dQw4w9WgXcQ\n", 0, ''],
            'id is an array'           => ['youtube', ['dQw4w9WgXcQ'], 0, ''],
            'id of another provider'   => ['vimeo', 'dQw4w9WgXcQ', 0, ''],
            'TikTok id for Dailymotion' => ['tiktok', 'x8abc12', 0, ''],
            'key with a quote'         => ['vimeo', '76979871', 0, '0a1b"2c3d'],
            'key with an ampersand'    => ['vimeo', '76979871', 0, '0a1b2c&autoplay=1'],
        ];
    }

    /**
     * A stored record can have been changed by hand or by another program.
     *
     * @dataProvider tamperedStoredParts
     *
     * @param mixed $provider the stored provider
     * @param mixed $id the stored video id
     * @param int $start the stored start time
     * @param string $key the stored extra key (Vimeo's private-link hash)
     */
    public function testTamperedStoredPartsAreRefused($provider, $id, $start, $key)
    {
        $this->assertNull(VideoUrl::fromStored($provider, $id, $start, $key));
    }

    public function testANonsenseStoredStartTimeIsIgnored()
    {
        $this->assertSame('https://www.youtube-nocookie.com/embed/dQw4w9WgXcQ', VideoUrl::fromStored('youtube', 'dQw4w9WgXcQ', '"><script>', '')->getEmbedUrl());
        $this->assertSame('https://www.youtube-nocookie.com/embed/dQw4w9WgXcQ', VideoUrl::fromStored('youtube', 'dQw4w9WgXcQ', -5, '')->getEmbedUrl());
        $this->assertSame('https://www.youtube-nocookie.com/embed/dQw4w9WgXcQ?start=12', VideoUrl::fromStored('youtube', 'dQw4w9WgXcQ', '12', '')->getEmbedUrl());
    }

    /**
     * Every embed address is https, on a host from the list, with no userinfo or port.
     */
    private function assertEmbedAddressIsAllowed(string $embed): void
    {
        $parts = parse_url($embed);

        $this->assertSame('https', $parts['scheme']);
        $this->assertContains($parts['host'], VideoUrl::EMBED_HOSTS);
        $this->assertArrayNotHasKey('user', $parts);
        $this->assertArrayNotHasKey('pass', $parts);
        $this->assertArrayNotHasKey('port', $parts);
        $this->assertDoesNotMatchRegularExpression('/["\'<>\s\\\\]/', $embed);
    }

    /**
     * Address, provider, host, id as given, start.
     */
    public static function openServiceAddresses(): array
    {
        return [
            'PeerTube short'           => ['https://video.blender.org/w/' . self::SHORT, 'peertube', 'video.blender.org', self::SHORT, 0],
            'PeerTube short, start'    => ['https://video.blender.org/w/' . self::SHORT . '?start=1m30s', 'peertube', 'video.blender.org', self::SHORT, 90],
            'PeerTube watch'           => ['https://tube.example.org/videos/watch/' . self::UUID, 'peertube', 'tube.example.org', self::UUID, 0],
            'PeerTube embed'           => ['https://tube.example.org/videos/embed/' . self::UUID . '?start=12', 'peertube', 'tube.example.org', self::UUID, 12],
            'PeerTube, upper-case host' => ['https://Tube.Example.ORG/w/' . self::SHORT, 'peertube', 'tube.example.org', self::SHORT, 0],
            'PeerTube, punycode host'  => ['https://xn--vido-bpa.example/w/' . self::SHORT, 'peertube', 'xn--vido-bpa.example', self::SHORT, 0],
            'Loops'                    => ['https://loops.video/v/gm_hz4W_iG', 'loops', 'loops.video', 'gm_hz4W_iG', 0],
            'Loops, own server'        => ['https://loops.school.example/v/gm_hz4W_iG?t=7', 'loops', 'loops.school.example', 'gm_hz4W_iG', 7],
            'Loops embed'              => ['https://loops.video/embed/gm_hz4W_iG', 'loops', 'loops.video', 'gm_hz4W_iG', 0],
        ];
    }

    /**
     * An address that could be a PeerTube or Loops video is read as a candidate, and never accepted before its host has been asked.
     *
     * @dataProvider openServiceAddresses
     *
     * @param string $address the address as a member typed it
     * @param string $provider the service it must be read as (peertube or loops)
     * @param string $host the lower-case host it must give
     * @param string $id the video id as written in the address
     * @param int $start the start time in seconds it must give
     */
    public function testAnOpenServiceAddressIsACandidateAndNeverAVideoByItself($address, $provider, $host, $id, $start)
    {
        $this->assertSame(
            ['provider' => $provider, 'host' => $host, 'id' => $id, 'start' => $start],
            VideoUrl::candidate($address)
        );
        $this->assertNull(VideoUrl::parse($address), 'The address alone is never enough for a host that anybody can run.');
    }

    /**
     * Values that cannot be the address of a PeerTube or Loops video: not https, userinfo, a port, an address literal, or a host or path of the wrong shape.
     *
     * @return array<string, array{mixed}> one case per kind of bad value, named by it, holding the value
     */
    public static function notOpenServiceAddresses(): array
    {
        return [
            'nothing'                   => [''],
            'null'                      => [null],
            'http'                      => ['http://tube.example.org/w/' . self::SHORT],
            'javascript'                => ['javascript://tube.example.org/w/' . self::SHORT],
            'userinfo'                  => ['https://user:pass@tube.example.org/w/' . self::SHORT],
            'userinfo, look-alike'      => ['https://tube.example.org@evil.example/nothing'],
            'a port'                    => ['https://tube.example.org:8443/w/' . self::SHORT],
            'IPv4 host'                 => ['https://203.0.113.10/w/' . self::SHORT],
            'IPv4 host, this machine'   => ['https://127.0.0.1/w/' . self::SHORT],
            'IPv6 host'                 => ['https://[::1]/w/' . self::SHORT],
            'decimal host'              => ['https://2130706433/w/' . self::SHORT],
            'host with no dot'          => ['https://localhost/w/' . self::SHORT],
            'host ending in a dot'      => ['https://tube.example.org./w/' . self::SHORT],
            'host with an underscore'   => ['https://tube_x.example.org/w/' . self::SHORT],
            'numeric top-level domain'  => ['https://tube.example.123/w/' . self::SHORT],
            'backslash'                 => ['https://evil.example\\@tube.example.org/w/' . self::SHORT],
            'a service with fixed hosts' => ['https://www.youtube.com/w/' . self::SHORT],
            'YouTube, bad id'           => ['https://www.youtube.com/v/gm_hz4W_iG'],
            'Vimeo player, as Loops'    => ['https://player.vimeo.com/embed/gm_hz4W_iG'],
            'PeerTube playlist'         => ['https://tube.example.org/w/p/' . self::SHORT],
            'PeerTube channel'          => ['https://tube.example.org/c/blender/videos'],
            'PeerTube, id with a quote' => ['https://tube.example.org/w/iWa2a6GGoZqnLinqge"YR3'],
            'PeerTube, id with a tag'   => ['https://tube.example.org/w/<script>'],
            'PeerTube, id too short'    => ['https://tube.example.org/w/abc'],
            'PeerTube, uuid malformed'  => ['https://tube.example.org/videos/watch/913b145c-ab72-4bea-a2a0-6ee69261641'],
            'PeerTube, path traversal'  => ['https://tube.example.org/videos/watch/../../api'],
            'Loops, id with a quote'    => ['https://loops.video/v/gm_hz"W_iG'],
            'Loops, extra path'         => ['https://loops.video/v/gm_hz4W_iG/extra'],
            'home page'                 => ['https://tube.example.org/'],
            'any page'                  => ['https://example.com/video/1'],
            'new line'                  => ["https://tube.example.org/w/" . self::SHORT . "\nhttps://evil.example/"],
        ];
    }

    /**
     * An address literal, a host that is no domain name, a path of another shape or an id with markup in it is no candidate, so its host is never asked anything.
     *
     * @dataProvider notOpenServiceAddresses
     *
     * @param mixed $address the value that must not be a candidate
     */
    public function testAnAddressThatCouldNotBeAnOpenServiceIsNoCandidate($address)
    {
        $this->assertNull(VideoUrl::candidate($address));
    }

    /**
     * Addresses of a Bluesky post by handle, by own domain, by DID and with an upper-case handle.
     *
     * @return array<string, array{string, string}> one case per kind of actor, named by it: the address, then the actor it must give
     */
    public static function blueskyPostAddresses(): array
    {
        return [
            'handle'           => ['https://bsky.app/profile/bsky.app/post/' . self::RKEY, 'bsky.app'],
            'custom domain'    => ['https://bsky.app/profile/news.example.org/post/' . self::RKEY . '?ref=share', 'news.example.org'],
            'DID'              => ['https://bsky.app/profile/' . self::DID . '/post/' . self::RKEY, self::DID],
            'upper-case handle' => ['https://bsky.app/profile/Bsky.App/post/' . self::RKEY, 'bsky.app'],
        ];
    }

    /**
     * A bsky.app post address (by handle, own domain or DID) is read as a candidate, and never accepted before Bluesky has been asked.
     *
     * @dataProvider blueskyPostAddresses
     *
     * @param string $address the address of the post
     * @param string $actor the lower-case handle or DID of the author it must give
     */
    public function testABlueskyPostAddressIsACandidateAndNeverAVideoByItself($address, $actor)
    {
        $this->assertSame(
            ['provider' => 'bluesky', 'host' => 'bsky.app', 'id' => self::RKEY, 'start' => 0, 'actor' => $actor],
            VideoUrl::candidate($address)
        );
        $this->assertNull(VideoUrl::parse($address));
    }

    /**
     * Addresses that are no Bluesky post: a profile or feed, plain http, a look-alike host, or a malformed handle, DID, record key or path.
     *
     * @return array<string, array{string}> one case per kind of bad address, named by it, holding the address
     */
    public static function notBlueskyPostAddresses(): array
    {
        return [
            'a profile'              => ['https://bsky.app/profile/bsky.app'],
            'a feed'                 => ['https://bsky.app/profile/bsky.app/feed/whats-hot'],
            'http'                   => ['http://bsky.app/profile/bsky.app/post/' . self::RKEY],
            'look-alike host'        => ['https://bsky.app.evil.example/profile/bsky.app/post/' . self::RKEY],
            'handle with a quote'    => ['https://bsky.app/profile/bsky"app/post/' . self::RKEY],
            'handle is an address'   => ['https://bsky.app/profile/127.0.0.1/post/' . self::RKEY],
            'DID of another method'  => ['https://bsky.app/profile/did:evil:abc/post/' . self::RKEY],
            'DID too short'          => ['https://bsky.app/profile/did:plc:abc/post/' . self::RKEY],
            'record key with markup' => ['https://bsky.app/profile/bsky.app/post/<script>'],
            'record key too long'    => ['https://bsky.app/profile/bsky.app/post/' . str_repeat('a', 40)],
            'record key, traversal'  => ['https://bsky.app/profile/bsky.app/post/..'],
            'extra path'             => ['https://bsky.app/profile/bsky.app/post/' . self::RKEY . '/liked-by'],
        ];
    }

    /**
     * A look-alike host, plain http, or a malformed handle, DID or record key is refused before any request is made.
     *
     * @dataProvider notBlueskyPostAddresses
     *
     * @param string $address the address that must not be a candidate
     */
    public function testAnAddressThatIsNoBlueskyPostIsNoCandidate($address)
    {
        $this->assertNull(VideoUrl::candidate($address));
    }
}
