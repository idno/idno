<?php

declare(strict_types=1);

namespace IdnoPlugins\Atmosphere\Service;

use Idno\Http\Client\BoundedBody;
use IdnoPlugins\Atmosphere\Record\PostRecord;
use IdnoPlugins\Atmosphere\Record\RichText;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * What has to be asked for before a post can be written: the DID behind a handle, and the record a post replies to or quotes. Bluesky's public API is
 * asked (a fixed host), and a picture for a card is fetched from the fixed host `PostSource` names. Every request goes through the remote client, which
 * refuses this machine and private networks on every hop, over https only, with a time limit and a size limit.
 *
 * What comes back is another server's word: a DID, an at:// address or a CID is used only when it has the shape of one (`RichText::DID_PATTERN`,
 * `PostRecord::AT_URI_PATTERN`, `PostRecord::CID_PATTERN`), a post is accepted only when its answer names the address that was asked for, and a picture
 * only when its first bytes are a JPEG, PNG or WebP.
 *
 * Every method answers null when it could not find out; a post is then written without the mention, as a card and not a quote, or without a picture.
 */
final class BlueskyLookup
{
    /** Bluesky's public API, which describes public posts and accounts to anybody */
    public const API = 'https://public.api.bsky.app/xrpc/';

    /** The most that is read of an answer, and the largest picture a card may have */
    public const MAX_ANSWER = 524288;
    public const MAX_IMAGE = PostRecord::MAX_THUMB;

    private const TIMEOUT_SECONDS = 10;

    /** The address of a post on bsky.app */
    private const POST_ADDRESS = '~\Ahttps://bsky\.app/profile/([^/?#\s]+)/post/([a-z2-7]{13})/?(?:[?#].*)?\z~';

    private const HANDLE_PATTERN = '/\A(?=.{4,253}\z)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z](?:[a-z0-9-]{0,61}[a-z0-9])?\z/';

    /** Takes the remote client, which refuses addresses that point into your own network, that every request goes through. */
    public function __construct(private readonly HttpClientInterface $remoteClient)
    {
    }

    /**
     * Asks Bluesky which account a handle belongs to.
     *
     * @return string|null The DID of the account that has the handle, or null when the handle is not a valid one or Bluesky does not name an account
     */
    public function resolveHandle(mixed $handle): ?string
    {
        if (!is_string($handle) || preg_match(self::HANDLE_PATTERN, strtolower($handle)) !== 1) {
            return null;
        }
        $answer = $this->json(self::API . 'com.atproto.identity.resolveHandle?handle=' . rawurlencode(strtolower($handle)));
        $did = $answer['did'] ?? null;

        return is_string($did) && preg_match(RichText::DID_PATTERN, $did) === 1 ? $did : null;
    }

    /**
     * The AT-URI of the post an address names: an at:// address of a post, or the address of a post on bsky.app (whose handle is resolved).
     */
    public function postUri(mixed $address): ?string
    {
        if (!is_string($address)) {
            return null;
        }
        $address = trim($address);

        if (str_starts_with($address, 'at://')) {
            $isPost = preg_match(PostRecord::AT_URI_PATTERN, $address) === 1 && str_contains($address, '/' . PostRecord::COLLECTION . '/');

            return $isPost ? $address : null;
        }
        if (preg_match(self::POST_ADDRESS, $address, $found) !== 1) {
            return null;
        }
        $actor = rawurldecode($found[1]);
        $did = preg_match(RichText::DID_PATTERN, $actor) === 1 ? $actor : $this->resolveHandle($actor);

        return $did !== null ? 'at://' . $did . '/' . PostRecord::COLLECTION . '/' . $found[2] : null;
    }

    /**
     * A post as it is now: what a reply to it or a quote of it must name.
     *
     * @param mixed $uri The AT-URI of the post, with a DID
     *
     * @return array{uri: string, cid: string, root: array{uri: string, cid: string}}|null the post and the first post of the thread it is in (itself, when it is not a reply)
     */
    public function post(mixed $uri): ?array
    {
        if (!is_string($uri) || preg_match(PostRecord::AT_URI_PATTERN, $uri) !== 1) {
            return null;
        }
        $answer = $this->json(self::API . 'app.bsky.feed.getPosts?uris=' . rawurlencode($uri));
        $post = is_array($answer['posts'][0] ?? null) ? $answer['posts'][0] : null;
        if ($post === null || ($post['uri'] ?? null) !== $uri) {
            return null;
        }
        $ref = ['uri' => $uri, 'cid' => $post['cid'] ?? null];
        if (!PostRecord::isStrongRef($ref)) {
            return null;
        }

        $root = $post['record']['reply']['root'] ?? null;

        return [
            'uri'  => $ref['uri'],
            'cid'  => $ref['cid'],
            'root' => PostRecord::isStrongRef($root) ? ['uri' => $root['uri'], 'cid' => $root['cid']] : ['uri' => $ref['uri'], 'cid' => $ref['cid']],
        ];
    }

    /**
     * Fetch a picture for a card.
     *
     * @return array{bytes: string, type: string}|null null unless the answer is a JPEG, PNG or WebP of at most a megabyte
     */
    public function image(mixed $url): ?array
    {
        $bytes = is_string($url) ? $this->fetch($url, self::MAX_IMAGE, 'image/*') : null;
        if ($bytes === null || $bytes === '') {
            return null;
        }

        // The type is read from the file itself, not from what the server calls it
        $type = self::imageType($bytes);

        return $type !== null ? ['bytes' => $bytes, 'type' => $type] : null;
    }

    /**
     * What a file is, read from its first bytes: "image/jpeg", "image/png" or "image/webp", and null for anything else (what a name or a server
     * calls a file is not asked).
     */
    public static function imageType(string $bytes): ?string
    {
        if (str_starts_with($bytes, "\xFF\xD8\xFF")) {
            return 'image/jpeg';
        }
        if (str_starts_with($bytes, "\x89PNG\r\n\x1A\n")) {
            return 'image/png';
        }
        if (str_starts_with($bytes, 'RIFF') && substr($bytes, 8, 4) === 'WEBP') {
            return 'image/webp';
        }

        return null;
    }

    /**
     * Fetches an address and decodes its answer as a JSON object.
     *
     * @param string $url The address to fetch, https only.
     *
     * @return array<string, mixed>|null a JSON object, or null
     */
    private function json(string $url): ?array
    {
        $content = $this->fetch($url, self::MAX_ANSWER, 'application/json');
        if ($content === null || $content === '') {
            return null;
        }
        $decoded = json_decode($content, true, 32);

        return (is_array($decoded) && !array_is_list($decoded)) ? $decoded : null;
    }

    /**
     * The body of a 200 answer, over https only, of at most $limit bytes (an answer that is longer is refused whole, not cut).
     */
    private function fetch(string $url, int $limit, string $accept): ?string
    {
        if (!str_starts_with($url, 'https://')) {
            return null;
        }
        try {
            $response = $this->remoteClient->request('GET', $url, [
                'timeout'       => self::TIMEOUT_SECONDS,
                'max_duration'  => self::TIMEOUT_SECONDS * 2,
                'max_redirects' => 3,
                'headers'       => ['Accept' => $accept, 'User-Agent' => 'Idno-Atmosphere/0.1'],
            ]);
            if ($response->getStatusCode() !== 200) {
                $response->cancel();

                return null;
            }
            $body = BoundedBody::read($this->remoteClient, $response, $limit + 1);
        } catch (\Throwable) {
            return null;
        }

        return strlen($body) > $limit ? null : $body;
    }
}
