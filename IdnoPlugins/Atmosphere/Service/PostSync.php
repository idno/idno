<?php

declare(strict_types=1);

namespace IdnoPlugins\Atmosphere\Service;

use Idno\Common\Entity;
use Idno\Storage\Files\FileStore;
use IdnoPlugins\Atmosphere\ATProtoClient;
use IdnoPlugins\Atmosphere\Record\PostRecord;
use IdnoPlugins\Atmosphere\Record\RichText;
use IdnoPlugins\Atmosphere\Record\Tid;

/**
 * Writes status updates, videos, audio and photos to a member's PDS as app.bsky.feed.post records (see `PostRecord` for what each becomes), and removes them
 * again. Only for a member who asked for Bluesky posts (`Main::postsToBluesky()`).
 *
 * What is remembered on the entity:
 *
 * - standardsitesync_post_uri: the at:// address of the record
 * - standardsitesync_post_cid: the CID of the version of the record that was written
 * - standardsitesync_post_hash: a fingerprint of what the record was built from, so that a post that has not changed is not written again
 * - standardsitesync_post_root: for a reply, the first post of its thread (uri and cid)
 * - standardsitesync_post_gone: set when the member has deleted the record on their PDS (in Bluesky, say); the post is then not written there again
 * - a "bluesky" syndication link (`posse`) to the post on bsky.app
 *
 * The key of the record comes from the entity (`Tid::forEntity`), so writing a post twice writes one record. Neither method saves the entity: the caller
 * does, when the answer says it changed. Both throw when the PDS refuses; the caller logs that.
 */
final class PostSync
{
    public const CREATED = 'created';
    public const UPDATED = 'updated';
    public const UNCHANGED = 'unchanged';
    public const SKIPPED = 'skipped';
    public const GONE = 'gone';

    /** Part of every fingerprint: raise it when PostRecord builds a different record from the same post */
    public const VERSION = 1;

    /** A reply to something that is not a Bluesky post reads as a post without its context, so it is not written */
    private const SEND_REPLIES_TO_OTHER_SITES = false;

    /** How many mentioned handles are looked up for one post */
    private const MAX_MENTIONS = 5;

    /** How many of the addresses a post replies to are looked up: each can cost two requests to Bluesky */
    private const MAX_REPLY_ADDRESSES = 3;

    /** The fields this class keeps on an entity */
    public const FIELDS = [
        'standardsitesync_post_uri',
        'standardsitesync_post_cid',
        'standardsitesync_post_hash',
        'standardsitesync_post_root',
        'standardsitesync_post_gone',
    ];

    /**
     * Takes the lookup of Bluesky posts and handles, the source that reads what a post becomes, and the store of the site's files.
     */
    public function __construct(private readonly BlueskyLookup $lookup, private readonly PostSource $source, private readonly FileStore $files)
    {
    }

    /**
     * Whether this entity is a kind of post this class writes to a member's account.
     */
    public function handles(mixed $entity): bool
    {
        return $this->source->kind($entity) !== null;
    }

    /**
     * Whether an entity says it is written as a record while its plugin is on (see PostSource::isRecordKind()).
     */
    public function isRecordKind(mixed $entity): bool
    {
        return $this->source->isRecordKind($entity);
    }

    /**
     * Whether the entity's content type failed to say what it becomes (see PostSource::isUnknown()): nothing is written for it, and nothing is taken away.
     */
    public function isUnknown(mixed $entity): bool
    {
        return $this->source->isUnknown($entity);
    }

    /**
     * What the entity says it becomes: "document", "status", "video", "media" or "photo"; null when it is not written to the member's account at all.
     */
    public function sourceKind(mixed $entity): ?string
    {
        return $this->source->sourceKind($entity);
    }

    /**
     * When what the entity is written as will change with no save (see PostSource::changesAt()); null when it will not.
     */
    public function changesAt(mixed $entity): ?int
    {
        return $this->source->changesAt($entity);
    }

    /**
     * Whether a post record has been written for this entity: it holds a valid `at://` address of one.
     *
     * @return bool Whether a post record has been written for this entity
     */
    public static function hasRecord(mixed $entity): bool
    {
        return $entity instanceof Entity
            && is_string($entity->standardsitesync_post_uri)
            && preg_match(PostRecord::AT_URI_PATTERN, $entity->standardsitesync_post_uri) === 1;
    }

    /**
     * Write the record of an entity: create it, or replace it when the post has changed.
     *
     * @param Entity $entity A public, published status update, video, audio or photo post
     * @param \Closure|null $stillWanted Asked before anything is written after a slow step: false when the post is no longer to be on the PDS
     *
     * @return string CREATED, UPDATED or GONE (the entity was changed and is to be saved), UNCHANGED or SKIPPED
     */
    public function sync(ATProtoClient $client, Entity $entity, ?\Closure $stillWanted = null): string
    {
        $source = $this->source->fromEntity($entity);
        $did = $client->getDid();
        if ($source === null || $did === '') {
            return self::SKIPPED;
        }

        $rkey = $this->storedKey($client, $entity);
        if ($rkey === null && (!empty($entity->standardsitesync_post_gone) || $this->isOnBlueskyAlready($entity))) {
            return self::SKIPPED;
        }

        $fingerprint = hash('sha256', (string) json_encode([self::VERSION, $did, $source], JSON_INVALID_UTF8_SUBSTITUTE));
        if ($rkey !== null && $entity->standardsitesync_post_hash === $fingerprint) {
            return self::UNCHANGED;
        }

        if (!empty($source['reply_to'])) {
            $reply = $this->replyTo($source['reply_to']);
            if ($reply !== null) {
                $source['reply'] = $reply;
            } elseif (!self::SEND_REPLIES_TO_OTHER_SITES) {
                return self::SKIPPED;
            }
        }
        $source['dids'] = $this->mentions($source);
        if ($stillWanted !== null && !$stillWanted()) {
            return self::SKIPPED;
        }

        if (!empty($source['quote_of'])) {
            if (($quoted = $this->lookup->post($source['quote_of'])) !== null) {
                $source['quote'] = ['uri' => $quoted['uri'], 'cid' => $quoted['cid']];
            }
        } elseif (!empty($source['thumb_url'])) {
            $source['thumb'] = $this->thumb($client, $source['thumb_url']);
        } elseif (($source['kind'] ?? null) === 'photo') {
            // (what was uploaded is not part of the fingerprint above: it is the same pictures each time, and a sync that changes nothing uploads nothing)
            $source['image_blobs'] = $this->images($client, $entity, (array) ($source['images'] ?? []), $stillWanted);
        }

        if ($stillWanted !== null && !$stillWanted()) {
            return self::SKIPPED;
        }

        $record = PostRecord::build($source);
        if ($record['text'] === '' && empty($record['embed'])) {
            return self::SKIPPED;
        }

        $created = $rkey === null;
        $known = !$created && is_string($entity->standardsitesync_post_cid) ? $entity->standardsitesync_post_cid : null;
        $rkey ??= Tid::forEntity((int) $entity->created, (string) $entity->getID());

        $cid = RecordWriter::put($client, PostRecord::COLLECTION, $rkey, $record, $known);
        if ($cid === null) {
            // The member deleted the record on their PDS: it is not put back
            $this->forget($entity);
            $entity->standardsitesync_post_gone = true;

            return self::GONE;
        }

        $entity->standardsitesync_post_uri = 'at://' . $did . '/' . PostRecord::COLLECTION . '/' . $rkey;
        $entity->standardsitesync_post_cid = $cid;
        $entity->standardsitesync_post_hash = $fingerprint;
        $entity->standardsitesync_post_root = $source['reply']['root'] ?? null;
        $this->setSyndicationLink($entity, 'https://bsky.app/profile/' . $did . '/post/' . $rkey, $rkey, $did);

        return $created ? self::CREATED : self::UPDATED;
    }

    /**
     * Delete the record of an entity from the PDS and forget it.
     *
     * @return bool Whether the entity was changed (it had a record)
     */
    public function remove(ATProtoClient $client, Entity $entity, PendingRemovals $removals): bool
    {
        if (!self::hasRecord($entity)) {
            return false;
        }
        if (($rkey = $this->storedKey($client, $entity)) !== null) {
            $removals->delete($client, PostRecord::COLLECTION, $rkey);
        }
        $this->forget($entity);

        return true;
    }

    /**
     * The key of the record written for an entity, if it is in the repository of the account that is connected now.
     */
    private function storedKey(ATProtoClient $client, Entity $entity): ?string
    {
        if (!self::hasRecord($entity)) {
            return null;
        }
        $prefix = 'at://' . $client->getDid() . '/' . PostRecord::COLLECTION . '/';
        $uri = $entity->standardsitesync_post_uri;
        if (!str_starts_with($uri, $prefix)) {
            return null;
        }
        $rkey = substr($uri, strlen($prefix));

        return Tid::isValid($rkey) ? $rkey : null;
    }

    /**
     * Whether something else has put this post on Bluesky (a syndication link says so): an imported post, or one another plugin syndicated. It is not
     * posted a second time.
     */
    private function isOnBlueskyAlready(Entity $entity): bool
    {
        foreach ((array) $entity->getPosseLinks() as $service => $links) {
            if (in_array(strtolower((string) $service), ['bluesky', 'bsky', 'atproto'], true)) {
                return true;
            }
            foreach ((array) $links as $link) {
                $url = is_array($link) ? ($link['url'] ?? '') : $link;
                if (is_string($url) && preg_match('~\Ahttps?://(?:[a-z0-9-]+\.)?bsky\.app/~i', $url) === 1) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * The post a status update replies to, from the addresses it names: a post on Bluesky, or a post on this site that is on Bluesky (found by the
     * address, which the site turns into a record).
     *
     * @param list<string> $addresses The addresses the post names as the ones it replies to; only the first few are looked up
     *
     * @return array{root: array{uri: string, cid: string}, parent: array{uri: string, cid: string}}|null The thread's first post and the post replied to, each as a
     *         reference with its address and content hash; null when none of the addresses is a post on Bluesky
     */
    private function replyTo(array $addresses): ?array
    {
        foreach (array_slice($addresses, 0, self::MAX_REPLY_ADDRESSES) as $address) {
            try {
                $local = Entity::getByURL($address);
            } catch (\Throwable) {
                $local = null;
            }
            if ($local instanceof Entity && self::hasRecord($local)) {
                $parent = ['uri' => $local->standardsitesync_post_uri, 'cid' => $local->standardsitesync_post_cid];
                if (PostRecord::isStrongRef($parent)) {
                    $root = $local->standardsitesync_post_root;

                    return ['root' => PostRecord::isStrongRef($root) ? ['uri' => $root['uri'], 'cid' => $root['cid']] : $parent, 'parent' => $parent];
                }
            }

            if (($uri = $this->lookup->postUri($address)) !== null && ($post = $this->lookup->post($uri)) !== null) {
                return ['root' => $post['root'], 'parent' => ['uri' => $post['uri'], 'cid' => $post['cid']]];
            }
        }

        return null;
    }

    /**
     * The DID of each handle the post mentions.
     *
     * @return array<string, string> handle (lower case) => DID
     */
    private function mentions(array $source): array
    {
        $text = array_key_exists('html', $source) ? RichText::fromHtml($source['html'])['text'] : RichText::fromText($source['text'] ?? '')['text'];

        $dids = [];
        foreach (array_slice(RichText::handles($text), 0, self::MAX_MENTIONS) as $handle) {
            if (($did = $this->lookup->resolveHandle($handle)) !== null) {
                $dids[$handle] = $did;
            }
        }

        return $dids;
    }

    /**
     * A picture for a card, uploaded to the PDS. A card without a picture is still a card, so nothing that goes wrong here stops the post.
     */
    private function thumb(ATProtoClient $client, string $url): ?array
    {
        try {
            $image = $this->lookup->image($url);
            if ($image === null) {
                return null;
            }
            $blob = $client->uploadBlob($image['bytes'], $image['type']);

            return PostRecord::isImageBlob($blob) ? $blob : null;
        } catch (\Exception) {
            return null;
        }
    }

    /**
     * The pictures of a photo, uploaded to the PDS, in order, each with its alt text. The bytes come from the site's own file store, never from the
     * address on the web: the picture itself when it is small enough for a post, otherwise the largest stored thumbnail that is. A picture that has no
     * stored file that fits and is a JPEG, PNG or WebP, or that the PDS does not take, is left out; what goes wrong here never stops the post.
     *
     * @param list<array{file?: string, renditions?: list<string>, alt: string}> $images The post's pictures: each with its stored file id, ids of smaller stored versions and its alt text
     *
     * @return list<array{blob: array, alt: string, width?: int, height?: int}> The pictures the PDS took, in order, each with its blob, alt text and, when known, its size
     */
    private function images(ATProtoClient $client, Entity $entity, array $images, ?\Closure $stillWanted): array
    {
        // Only a file the post itself holds is read: what a content type names beyond its own files is not sent anywhere
        $own = array_flip($entity->getAttachedFileIDs());
        $uploaded = [];
        foreach (array_slice($images, 0, PostRecord::MAX_IMAGES) as $image) {
            if ($stillWanted !== null && !$stillWanted()) {
                break;
            }
            foreach (array_merge([$image['file'] ?? ''], $image['renditions'] ?? []) as $id) {
                if (!is_string($id) || !isset($own[$id]) || ($bytes = $this->storedImage($id)) === null) {
                    continue;
                }
                try {
                    $blob = $client->uploadBlob($bytes['bytes'], $bytes['type'], PostRecord::MAX_IMAGE);
                } catch (\Exception) {
                    $blob = null;
                }
                if (PostRecord::isImageBlob($blob, PostRecord::MAX_IMAGE)) {
                    $uploaded[] = ['blob' => $blob, 'alt' => (string) ($image['alt'] ?? '')] + self::shape($bytes['bytes'], $bytes['type']);
                }
                // (a picture the PDS did not take is left out: a smaller one of it would be a different picture to the member)
                break;
            }
        }

        return $uploaded;
    }

    /**
     * The width and height of a picture as it is shown, in pixels, so that a reader can lay the post out before the picture has loaded. Nothing for
     * a picture whose size cannot be read, or a JPEG that says it is to be turned on its side: which way round it is then shown depends on the
     * reader, and no shape is better than the wrong one.
     *
     * @return array{width?: int, height?: int} The size in pixels; empty when it cannot be read or is not reliable
     */
    private static function shape(string $bytes, string $type): array
    {
        $size = @getimagesizefromstring($bytes);
        if (!is_array($size) || $size[0] < 1 || $size[1] < 1) {
            return [];
        }
        if ($type === 'image/jpeg') {
            if (!is_callable('exif_read_data')) {
                return [];
            }
            $stream = fopen('php://memory', 'r+');
            fwrite($stream, $bytes);
            rewind($stream);
            try {
                $exif = @exif_read_data($stream);
            } catch (\Throwable) {
                return [];
            } finally {
                fclose($stream);
            }
            if (is_array($exif) && (int) ($exif['Orientation'] ?? 1) >= 5) {
                return [];
            }
        }

        return ['width' => $size[0], 'height' => $size[1]];
    }

    /**
     * A stored file that is a picture a post may carry: a JPEG, PNG or WebP of at most `PostRecord::MAX_IMAGE` bytes, read as stored.
     *
     * @return array{bytes: string, type: string}|null The picture's bytes and its media type; null when the file is missing, too big or not one of those types
     */
    public function storedImage(string $id): ?array
    {
        try {
            $stored = $this->files->find($id);
            if ($stored === null || $stored->size < 1 || $stored->size > PostRecord::MAX_IMAGE) {
                return null;
            }
            $stream = $this->files->readStream($id);
            try {
                $bytes = stream_get_contents($stream, PostRecord::MAX_IMAGE + 1);
            } finally {
                fclose($stream);
            }
        } catch (\Throwable) {
            return null;
        }
        $type = is_string($bytes) && strlen($bytes) <= PostRecord::MAX_IMAGE ? BlueskyLookup::imageType($bytes) : null;

        return $type !== null ? ['bytes' => $bytes, 'type' => $type] : null;
    }

    /**
     * Put the Bluesky link this plugin wrote for `$from` onto `$to`, and take away the ones it wrote earlier that `$from` no longer has. Links that
     * another plugin or the member added are not touched.
     */
    public static function copyLinks(Entity $from, Entity $to): void
    {
        $own = static fn (mixed $link): bool => is_array($link) && is_string($link['account_id'] ?? null) && str_starts_with($link['account_id'], 'did:')
            && ($link['url'] ?? null) === 'https://bsky.app/profile/' . $link['account_id'] . '/post/' . ($link['item_id'] ?? '');

        $posse = is_array($to->posse) ? $to->posse : [];
        $links = array_values(array_filter((array) ($posse['bluesky'] ?? []), static fn (mixed $link): bool => !$own($link)));
        foreach ((array) (is_array($from->posse) ? ($from->posse['bluesky'] ?? []) : []) as $link) {
            if ($own($link)) {
                $links[] = $link;
            }
        }
        if ($links) {
            $posse['bluesky'] = $links;
        } else {
            unset($posse['bluesky']);
        }
        $to->posse = $posse;
    }

    /**
     * Clears the fields this class keeps on the entity, and takes away the bsky.app link to the post that was there.
     */
    private function forget(Entity $entity): void
    {
        $url = null;
        if (self::hasRecord($entity) && preg_match('~\Aat://([^/]+)/[^/]+/([^/]+)\z~', $entity->standardsitesync_post_uri, $found) === 1) {
            $url = 'https://bsky.app/profile/' . $found[1] . '/post/' . $found[2];
        }
        foreach (self::FIELDS as $field) {
            $entity->$field = null;
        }
        if ($url !== null) {
            $this->setSyndicationLink($entity, $url, '', '', true);
        }
    }

    /**
     * Add (or take away) the link to the post on bsky.app, once.
     */
    private function setSyndicationLink(Entity $entity, string $url, string $rkey, string $did, bool $remove = false): void
    {
        $posse = $entity->posse;
        if (!is_array($posse)) {
            $posse = [];
        }
        $links = [];
        foreach ((array) ($posse['bluesky'] ?? []) as $link) {
            if (!is_array($link) || ($link['url'] ?? null) !== $url) {
                $links[] = $link;
            }
        }
        if (!$remove) {
            $links[] = ['url' => $url, 'identifier' => 'Bluesky', 'item_id' => $rkey, 'account_id' => $did];
        }
        if ($links) {
            $posse['bluesky'] = $links;
        } else {
            unset($posse['bluesky']);
        }
        $entity->posse = $posse;
    }
}
