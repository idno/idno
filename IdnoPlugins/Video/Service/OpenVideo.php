<?php

declare(strict_types=1);

namespace IdnoPlugins\Video\Service;

use Idno\Http\Client\BoundedBody;
use IdnoPlugins\Video\VideoUrl;
use Symfony\Component\DependencyInjection\Attribute\Autoconfigure;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Asks a host whether it runs an open video service (PeerTube, Loops) and has the video that an address names. `VideoUrl::candidate()` reads the
 * address; this confirms it. It also asks Bluesky's public API for the video in a Bluesky post.
 *
 * The requests go to the host in the address the member gave, so they are made through the remote client, which refuses addresses on this machine
 * and on private networks and checks every redirect. They are made over https only, when a post is saved, never when one is drawn.
 *
 * An answer in the right form shows that the host answered as the software does at that moment. It does not show that the host can be trusted: any
 * server can give these answers. That is why the players of these services are drawn in a sandbox (`VideoUrl::getSandbox()`), and why a site's
 * administrator can turn them off or block a host. What a host answers is read as data and never printed: the player is built from ids and hosts
 * that passed `VideoUrl::fromStored()`, and the one text taken from a host, a title, is plain text.
 */
#[Autoconfigure(public: true)]
final class OpenVideo
{
    /** Bluesky's public API, which describes public posts to anybody */
    public const BLUESKY_API = 'https://public.api.bsky.app/xrpc/';

    /** The most that is read of an answer */
    public const MAX_ANSWER = 524288;

    /** Longest title that is taken from a host */
    public const MAX_TITLE = 200;

    private const TIMEOUT_SECONDS = 10;

    /**
     * Takes the client used to ask video hosts, which refuses addresses on the site's own network.
     */
    public function __construct(private readonly HttpClientInterface $remoteClient)
    {
    }

    /**
     * Confirm a candidate with its host.
     *
     * @param mixed $candidate What `VideoUrl::candidate()` returned
     *
     * @return array{video: VideoUrl, title: string}|null the video, and the host's title for it (plain text, may be empty); null when the host did not answer as the service does
     */
    public function resolve(mixed $candidate): ?array
    {
        if (!is_array($candidate)) {
            return null;
        }
        $provider = $candidate['provider'] ?? null;
        $host = $candidate['host'] ?? null;
        $id = $candidate['id'] ?? null;
        $start = $candidate['start'] ?? 0;

        if ($provider === 'bluesky') {
            return $this->resolveBluesky($candidate['actor'] ?? null, $id);
        }
        if (!is_string($provider) || !in_array($provider, VideoUrl::OPEN_PROVIDERS, true)) {
            return null;
        }
        if (!is_string($host) || preg_match(VideoUrl::HOST_PATTERN, $host) !== 1 || isset(VideoUrl::HOSTS[$host])) {
            return null;
        }
        if (!is_string($id)) {
            return null;
        }

        return $provider === 'peertube' ? $this->resolvePeerTube($host, $id, $start) : $this->resolveLoops($host, $id, $start);
    }

    /**
     * PeerTube describes a video at /api/v1/videos/<id>, by its full or its short id.
     */
    private function resolvePeerTube(string $host, string $id, mixed $start): ?array
    {
        if (preg_match(VideoUrl::ID_PATTERNS['peertube'], $id) !== 1 && preg_match(VideoUrl::PEERTUBE_SHORT_ID, $id) !== 1) {
            return null;
        }

        $described = $this->json('https://' . $host . '/api/v1/videos/' . $id);
        if ($described === null) {
            return null;
        }

        $uuid = $described['uuid'] ?? null;
        $short = $described['shortUUID'] ?? null;
        $embedPath = $described['embedPath'] ?? null;
        if (!is_string($uuid) || preg_match(VideoUrl::ID_PATTERNS['peertube'], $uuid) !== 1) {
            return null;
        }
        // The answer must be about the video that was asked for
        if ($id !== $uuid && (!is_string($short) || $id !== $short)) {
            return null;
        }
        if ($embedPath !== '/videos/embed/' . $uuid && (!is_string($short) || $embedPath !== '/videos/embed/' . $short)) {
            return null;
        }

        $ratio = $described['aspectRatio'] ?? null;
        $portrait = (is_int($ratio) || is_float($ratio)) && $ratio > 0 && $ratio < 1;

        $video = VideoUrl::fromStored('peertube', $uuid, $start, '', $portrait, $host);
        if ($video === null) {
            return null;
        }

        return ['video' => $video, 'title' => self::plainTitle($described['name'] ?? '')];
    }

    /**
     * A Bluesky post is described by Bluesky's public API (a fixed host): a handle is resolved to its identity, and the post must have a video.
     *
     * @param mixed $actor A handle or a DID
     * @param mixed $rkey  The record key of the post
     */
    private function resolveBluesky(mixed $actor, mixed $rkey): ?array
    {
        if (!is_string($actor) || !is_string($rkey) || preg_match(VideoUrl::ID_PATTERNS['bluesky'], $rkey) !== 1) {
            return null;
        }

        $did = $actor;
        if (preg_match(VideoUrl::DID_PATTERN, $actor) !== 1) {
            if (preg_match(VideoUrl::HOST_PATTERN, $actor) !== 1) {
                return null;
            }
            $resolved = $this->json(self::BLUESKY_API . 'com.atproto.identity.resolveHandle?handle=' . rawurlencode($actor));
            $did = $resolved['did'] ?? null;
            if (!is_string($did) || preg_match(VideoUrl::DID_PATTERN, $did) !== 1) {
                return null;
            }
        }

        $uri = 'at://' . $did . '/app.bsky.feed.post/' . $rkey;
        $answer = $this->json(self::BLUESKY_API . 'app.bsky.feed.getPosts?uris=' . rawurlencode($uri));
        $posts = $answer['posts'] ?? null;
        if (!is_array($posts) || !isset($posts[0]) || !is_array($posts[0]) || ($posts[0]['uri'] ?? null) !== $uri) {
            return null;
        }

        // The video is the post's embed, or the media beside a quoted post
        $embed = $posts[0]['embed'] ?? null;
        if (is_array($embed) && ($embed['$type'] ?? null) === 'app.bsky.embed.recordWithMedia#view') {
            $embed = $embed['media'] ?? null;
        }
        if (!is_array($embed) || ($embed['$type'] ?? null) !== 'app.bsky.embed.video#view') {
            return null;
        }

        $ratio = null;
        $shape = $embed['aspectRatio'] ?? null;
        if (is_array($shape) && is_int($shape['width'] ?? null) && is_int($shape['height'] ?? null) && $shape['width'] > 0 && $shape['height'] > 0) {
            $ratio = $shape['width'] / $shape['height'];
        }

        $video = VideoUrl::fromStored('bluesky', $rkey, 0, '', false, '', ['did' => $did, 'cid' => $embed['cid'] ?? null, 'ratio' => $ratio]);

        return $video !== null ? ['video' => $video, 'title' => ''] : null;
    }

    /**
     * Loops has no public description of one video, so the host is asked what software it runs (NodeInfo), and the description must be on the host
     * itself.
     */
    private function resolveLoops(string $host, string $id, mixed $start): ?array
    {
        if (preg_match(VideoUrl::ID_PATTERNS['loops'], $id) !== 1) {
            return null;
        }

        $index = $this->json('https://' . $host . '/.well-known/nodeinfo');
        if ($index === null || !isset($index['links']) || !is_array($index['links'])) {
            return null;
        }

        $address = null;
        foreach ($index['links'] as $link) {
            $rel = is_array($link) ? ($link['rel'] ?? null) : null;
            $href = is_array($link) ? ($link['href'] ?? null) : null;
            if (!is_string($rel) || !str_starts_with($rel, 'http://nodeinfo.diaspora.software/ns/schema/2.')) {
                continue;
            }
            if (is_string($href) && preg_match('~\Ahttps://' . preg_quote($host, '~') . '/[A-Za-z0-9._/-]{1,200}\z~', $href) === 1 && !str_contains($href, '..')) {
                $address = $href;
            }
        }
        if ($address === null) {
            return null;
        }

        $nodeinfo = $this->json($address);
        $software = is_array($nodeinfo) && is_array($nodeinfo['software'] ?? null) ? ($nodeinfo['software']['name'] ?? null) : null;
        if ($software !== 'loops') {
            return null;
        }

        $video = VideoUrl::fromStored('loops', $id, $start, '', true, $host);

        return $video !== null ? ['video' => $video, 'title' => ''] : null;
    }

    /**
     * Fetch an address named by a member and read its answer as a JSON object: https only, and never on this machine or a private network, directly
     * or through a redirect (the remote client refuses those).
     *
     * @param string $url An https address
     *
     * @return array<string, mixed>|null null unless the answer is 200 and a JSON object of a reasonable size
     */
    private function json(string $url): ?array
    {
        if (!str_starts_with($url, 'https://')) {
            return null;
        }
        try {
            $response = $this->remoteClient->request('GET', $url, [
                'timeout' => self::TIMEOUT_SECONDS,
                'max_duration' => self::TIMEOUT_SECONDS * 2,
                'max_redirects' => 3,
                'headers' => ['Accept' => 'application/json'],
            ]);
            if ($response->getStatusCode() !== 200) {
                $response->cancel();

                return null;
            }
            // a redirect may not leave https or the host that was asked: the answer is that host's own
            $final = parse_url((string) $response->getInfo('url'));
            if (($final['scheme'] ?? '') !== 'https' || strtolower((string) ($final['host'] ?? '')) !== strtolower((string) parse_url($url, PHP_URL_HOST))) {
                $response->cancel();

                return null;
            }
            $content = BoundedBody::read($this->remoteClient, $response, self::MAX_ANSWER + 1);
        } catch (\Throwable) {
            return null;
        }
        if ($content === '' || strlen($content) > self::MAX_ANSWER) {
            return null;
        }
        $decoded = json_decode($content, true, 32);

        return (is_array($decoded) && !array_is_list($decoded)) ? $decoded : null;
    }

    /**
     * A title from another server, as plain text of a reasonable length: the tags are taken out, and it is escaped where it is printed.
     */
    private static function plainTitle(mixed $title): string
    {
        if (!is_string($title)) {
            return '';
        }
        $title = trim(preg_replace('/\s+/u', ' ', strip_tags($title)) ?? '');

        return mb_substr($title, 0, self::MAX_TITLE);
    }
}
