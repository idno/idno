<?php

declare(strict_types=1);

namespace IdnoPlugins\Atmosphere\Record;

/**
 * Builds app.bsky.feed.post records (Bluesky posts) for status updates, videos,
 * audio and photos. A record of this collection is a post in the member's Bluesky feed, so these
 * are only written for a member who has asked for that (Main::postsToBluesky()); the
 * post itself is recorded with FeedRecord either way.
 *
 * | Kind   | Text                          | Embed                                              |
 * |--------|-------------------------------|----------------------------------------------------|
 * | status | the update                    | none; a reply carries `reply` (root and parent)     |
 * | video  | the title and the description | a video in a Bluesky post: that post, quoted        |
 * |        |                               | (app.bsky.embed.record); any other video: a card    |
 * |        |                               | for the video's address (app.bsky.embed.external)   |
 * | media  | the title and the description | a card for the post on this site (embed.external).  |
 * |        |                               | Bluesky has no record for audio.                    |
 * | photo  | the title and the description | the pictures, up to four, each with its alt text    |
 * |        |                               | (app.bsky.embed.images); a card for the post on     |
 * |        |                               | this site when none of them could be uploaded       |
 *
 * app.bsky.embed.video is for a video file kept on the member's PDS, and is not used:
 * the site keeps no video files to give it.
 *
 * build() works on the values it is given and asks nothing of anybody; PostSource reads
 * those values from an entity, and PostSync looks up what has to be asked for (the DID of
 * a mentioned handle, the post replied to or quoted, a picture for a card).
 */
final class PostRecord
{
    const COLLECTION = 'app.bsky.feed.post';

    /// A post may carry 8 tags besides the ones in its text, and name 3 languages
    const MAX_TAGS = 8;
    const MAX_LANGS = 3;

    /// How much of a title and a description goes on a card, in graphemes
    const CARD_TITLE = 200;
    const CARD_DESCRIPTION = 300;

    /// The largest picture a card may have, in bytes
    const MAX_THUMB = 1000000;

    /// The largest picture a post may carry (the published lexicon app.bsky.embed.images), in bytes, and how many it may carry
    const MAX_IMAGE = 2000000;
    const MAX_IMAGES = 4;

    const AT_URI_PATTERN = '#\Aat://did:[a-z]+:[a-zA-Z0-9._:%-]+/[a-zA-Z0-9.-]+/[a-zA-Z0-9._:~-]{1,512}\z#';
    const CID_PATTERN = '/\A[a-zA-Z0-9+=]{8,256}\z/';
    const LANGUAGE_PATTERN = '/\A[a-zA-Z]{2,3}(?:-[a-zA-Z0-9]{1,8})*\z/';

    /**
     * Build the record for a post.
     *
     * @param array $source
     *   - kind: "status", "video" or "media"
     *   - text: the body as plain text (a status update), or
     *   - html: the body as HTML (a description)
     *   - title: the title the member gave, if any (not used for a status update)
     *   - fallback_title: what to call the post on a card when it has no title
     *   - url: the address of the post on this site
     *   - created: when the post was made (seconds since the UNIX epoch)
     *   - tags: tags of the post, without "#"
     *   - langs: language tags (BCP 47)
     *   - dids: the DID of each mentioned handle that has one (handle in lower case => DID)
     *   - reply: for a reply, ['root' => ['uri', 'cid'], 'parent' => ['uri', 'cid']]
     *   - quote: for a video in a Bluesky post, that post: ['uri', 'cid']
     *   - video_url: the address of the video
     *   - thumb: a picture for the card, as uploadBlob returned it
     *   - image_blobs: for a photo, its pictures as uploaded, in order: [['blob' => as uploadBlob returned it, 'alt' => text, and 'width' and 'height' in pixels when known], ...]
     * @return array The record
     */
    public static function build(array $source): array
    {
        $kind = $source['kind'] ?? 'status';
        $url = RichText::isHttpUri($source['url'] ?? null) ? $source['url'] : '';

        $body = array_key_exists('html', $source) ? RichText::fromHtml($source['html']) : RichText::fromText($source['text'] ?? '');
        $title = $kind === 'status' ? '' : self::plain($source['title'] ?? '');

        $text = $body['text'];
        $links = $body['links'];
        if ($title !== '' && strpos($text, $title) !== 0) {
            // The title is the first line of the post
            $prefix = $title . ($text === '' ? '' : "\n\n");
            $text = $prefix . $text;
            foreach ($links as $i => $link) {
                $links[$i]['start'] += strlen($prefix);
                $links[$i]['end'] += strlen($prefix);
            }
        }

        $dids = is_array($source['dids'] ?? null) ? $source['dids'] : [];
        $fitted = RichText::fit($text, RichText::facets($text, $links, $dids), $url);

        $record = [
            '$type'     => self::COLLECTION,
            'text'      => $fitted['text'],
            'createdAt' => self::datetime($source['created'] ?? null),
        ];
        if ($fitted['facets']) {
            $record['facets'] = $fitted['facets'];
        }

        $reply = $source['reply'] ?? null;
        if ($kind === 'status' && is_array($reply) && self::isStrongRef($reply['root'] ?? null) && self::isStrongRef($reply['parent'] ?? null)) {
            $record['reply'] = [
                'root'   => self::strongRef($reply['root']),
                'parent' => self::strongRef($reply['parent']),
            ];
        }

        if ($embed = self::embed($kind, $source, $title, $body['text'], $url)) {
            $record['embed'] = $embed;
        }

        if ($langs = self::langs($source['langs'] ?? [])) {
            $record['langs'] = $langs;
        }
        if ($tags = self::tags($source['tags'] ?? [], $fitted['facets'])) {
            $record['tags'] = $tags;
        }

        return $record;
    }

    /**
     * What a post shows besides its text.
     *
     * @param string $kind        The kind of post: `status`, `video`, `media` or `photo`
     * @param array  $source      The values build() was given (quote, image_blobs, video_url, thumb, fallback_title)
     * @param string $title       The title of the post, empty when it has none
     * @param string $description The text of the post, which a card uses as its description
     * @param string $url         The address of the post on this site, empty when there is none
     *
     * @return array|null The embed record, or null when the post shows nothing besides its text
     */
    private static function embed(string $kind, array $source, string $title, string $description, string $url): ?array
    {
        if ($kind === 'status') {
            return null;
        }

        if ($kind === 'video' && self::isStrongRef($source['quote'] ?? null)) {
            return [
                '$type'  => 'app.bsky.embed.record',
                'record' => self::strongRef($source['quote']),
            ];
        }

        if ($kind === 'photo' && ($images = self::images($source['image_blobs'] ?? null)) !== []) {
            return ['$type' => 'app.bsky.embed.images', 'images' => $images];
        }

        $uri = $url;
        if ($kind === 'video' && RichText::isHttpUri($source['video_url'] ?? null)) {
            $uri = $source['video_url'];
        }
        if ($uri === '') {
            return null;
        }

        $external = [
            'uri'         => $uri,
            'title'       => RichText::truncate($title !== '' ? $title : self::plain($source['fallback_title'] ?? ''), self::CARD_TITLE),
            'description' => RichText::truncate($description, self::CARD_DESCRIPTION),
        ];
        if (self::isImageBlob($source['thumb'] ?? null)) {
            $external['thumb'] = $source['thumb'];
        }

        return ['$type' => 'app.bsky.embed.external', 'external' => $external];
    }

    /**
     * The pictures of a photo, as the embed names them: those that are uploaded pictures, at most four.
     *
     * @param mixed $uploaded The `image_blobs` of the source: a list of uploaded pictures with their alt text and size; anything else gives none
     *
     * @return list<array{image: array, alt: string, aspectRatio?: array{width: int, height: int}}> The pictures, in order, each with its alt text and, when the size is known, its aspect ratio
     */
    private static function images(mixed $uploaded): array
    {
        $images = [];
        foreach (is_array($uploaded) ? $uploaded : [] as $one) {
            if (is_array($one) && self::isImageBlob($one['blob'] ?? null, self::MAX_IMAGE)) {
                $image = ['image' => $one['blob'], 'alt' => RichText::truncate(self::plain($one['alt'] ?? ''), FeedRecord::MAX_ALT_GRAPHEMES, FeedRecord::MAX_ALT_BYTES)];
                if (is_int($one['width'] ?? null) && is_int($one['height'] ?? null) && $one['width'] > 0 && $one['height'] > 0) {
                    $image['aspectRatio'] = ['width' => $one['width'], 'height' => $one['height']];
                }
                $images[] = $image;
            }
        }

        return array_slice($images, 0, self::MAX_IMAGES);
    }

    /**
     * A moment as the AT Protocol writes it: RFC 3339, in UTC, with milliseconds.
     *
     * @param  mixed $time Seconds since the UNIX epoch; the current time when it is not a positive number
     *
     * @return string The moment as an RFC 3339 text in UTC
     */
    public static function datetime($time): string
    {
        return gmdate('Y-m-d\TH:i:s.000\Z', is_numeric($time) && $time > 0 ? (int) $time : time());
    }

    /**
     * @param  mixed $ref The value to test
     * @return bool Whether this names a record and its version (com.atproto.repo.strongRef)
     */
    public static function isStrongRef($ref): bool
    {
        return is_array($ref)
            && is_string($ref['uri'] ?? null) && preg_match(self::AT_URI_PATTERN, $ref['uri'])
            && is_string($ref['cid'] ?? null) && preg_match(self::CID_PATTERN, $ref['cid']);
    }

    /**
     * The reference to a record and its version, reduced to the `uri` and `cid` keys.
     *
     * @param array<string, mixed> $ref A reference that has a `uri` and a `cid` (see isStrongRef())
     * @return array{uri: mixed, cid: mixed} The same `uri` and `cid`, with nothing else
     */
    private static function strongRef(array $ref): array
    {
        return ['uri' => $ref['uri'], 'cid' => $ref['cid']];
    }

    /**
     * @param  mixed $blob The value to test
     * @param  int   $max  The largest size it may have: a card's picture by default
     * @return bool Whether this is a picture a card can have, as uploadBlob returns one
     */
    public static function isImageBlob($blob, int $max = self::MAX_THUMB): bool
    {
        return is_array($blob)
            && ($blob['$type'] ?? null) === 'blob'
            && is_string($blob['ref']['$link'] ?? null) && preg_match(self::CID_PATTERN, $blob['ref']['$link'])
            && is_string($blob['mimeType'] ?? null) && strpos($blob['mimeType'], 'image/') === 0
            && is_int($blob['size'] ?? null) && $blob['size'] > 0 && $blob['size'] <= $max;
    }

    /**
     * @param  mixed $langs A language tag or a list of them; a tag that is not valid is left out
     * @return string[] At most three language tags
     */
    public static function langs($langs): array
    {
        $kept = [];
        foreach ((array) $langs as $lang) {
            $lang = is_string($lang) ? str_replace('_', '-', trim($lang)) : '';
            if (preg_match(self::LANGUAGE_PATTERN, $lang) && !in_array($lang, $kept, true)) {
                $kept[] = $lang;
            }
        }

        return array_slice($kept, 0, self::MAX_LANGS);
    }

    /**
     * The tags of the post that are not already hashtags in its text.
     *
     * @param  mixed $tags   A tag or a list of the post's tags
     * @param  array $facets The facets of the post's text; a tag that is a hashtag in one of them is left out
     * @param  int   $max    The most tags to keep
     * @return string[] The tags without a leading hash, in order, at most $max
     */
    public static function tags($tags, array $facets, int $max = self::MAX_TAGS): array
    {
        $seen = [];
        foreach ($facets as $facet) {
            foreach ($facet['features'] as $feature) {
                if (isset($feature['tag'])) {
                    $seen[mb_strtolower($feature['tag'], 'UTF-8')] = true;
                }
            }
        }

        $kept = [];
        foreach ((array) $tags as $tag) {
            $tag = is_string($tag) ? ltrim(trim(RichText::clean($tag)), '#＃') : '';
            $key = mb_strtolower($tag, 'UTF-8');
            if (RichText::isTag($tag) && !preg_match('/\s/u', $tag) && !isset($seen[$key])) {
                $seen[$key] = true;
                $kept[] = $tag;
            }
        }

        return array_slice($kept, 0, $max);
    }

    /**
     * A title as plain text on one line.
     *
     * @param  mixed $text The title, which may hold markup and character references
     *
     * @return string The title with the markup removed and white space collapsed to single spaces
     */
    public static function plain($text): string
    {
        $text = RichText::clean(html_entity_decode(strip_tags(RichText::clean($text)), ENT_QUOTES | ENT_HTML5, 'UTF-8'));

        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }
}
