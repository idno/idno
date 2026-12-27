<?php

declare(strict_types=1);

namespace Idno\Upgrade\References;

/**
 * Finds the picture of a photo post whose attachment entry was emptied. A release of 2017 saved the photo posts of some sites that kept their files in MongoDB
 * again with `attachments: [ {} ]`: the picture and its thumbnails stayed in the store, and nothing in the post or in the file says which picture was the post's.
 *
 * What is left is the order the files were made in. The id of a file that came from GridFS is an ObjectId: eight hex digits of the second it was made, ten of the
 * process that made it, six of a counter. The upload stored the picture, then its thumbnails, then the post, in one request. So:
 *
 *  - a post that names a thumbnail (`thumbnail*_id`, `thumbs_*[].id`) is anchored on its earliest one: its picture is the nearest file before it that the same
 *    process made, at most SECONDS_BEFORE_THUMBNAIL earlier;
 *  - a post that names none is anchored on its own id: its picture is the file made at most SECONDS_BEFORE_POST before it, when there is exactly one.
 *
 * Which files may be the picture (in the store, an image, named by no record, belonging to no post) is the caller's to say: it passes only those to pick().
 * Pure: documents and ids in, an id out, so the rule is the same wherever it is run.
 */
final class EmptiedAttachments
{
    /** The post names a thumbnail: the anchor is the earliest one. */
    public const THUMBNAIL = 'thumbnail';

    /** The post names no thumbnail: the anchor is the post itself. */
    public const POST = 'post';

    /** How long before its first thumbnail a picture was stored, at most. */
    public const SECONDS_BEFORE_THUMBNAIL = 2;

    /** How long before its post a picture was stored, at most. */
    public const SECONDS_BEFORE_POST = 5;

    /**
     * Whether the document is a photo post with one attachment entry that names no file: neither an id nor an address.
     *
     * @param array<int|string, mixed> $document the stored post
     */
    public static function isEmptied(array $document): bool
    {
        if (($document['entity_subtype'] ?? null) !== AttachedFiles::PHOTO) {
            return false;
        }
        $attachments = $document['attachments'] ?? null;
        if (!is_array($attachments) || count($attachments) !== 1) {
            return false;
        }
        $entry = reset($attachments);

        return is_array($entry) && empty($entry['_id']) && empty($entry['url']);
    }

    /**
     * The file or record the search starts from, or null when the post has nothing with the time of its upload in it.
     *
     * @param array<int|string, mixed> $document the stored post
     *
     * @return array{id: string, kind: string}|null the ObjectId to search from, lower case, and which kind it is (`THUMBNAIL` or `POST`); null when there is none
     */
    public static function anchor(array $document): ?array
    {
        $thumbnails = array_values(array_filter(array_map(strtolower(...), AttachedFiles::idsOf($document)), self::isObjectId(...)));
        if ($thumbnails !== []) {
            sort($thumbnails, SORT_STRING);

            return ['id' => $thumbnails[0], 'kind' => self::THUMBNAIL];
        }
        $own = $document['_id'] ?? null;
        if (is_string($own) && self::isObjectId(strtolower($own))) {
            return ['id' => strtolower($own), 'kind' => self::POST];
        }

        return null;
    }

    /**
     * The ids a picture of this anchor can have: from the lowest id of the earliest second to the anchor's own (which is not one of them).
     *
     * @param array{id: string, kind: string} $anchor the anchor the search starts from, as `anchor()` gives it
     *
     * @return array{from: string, before: string} the lowest id a picture can have (inclusive) and the anchor's own id (exclusive)
     */
    public static function range(array $anchor): array
    {
        $seconds = $anchor['kind'] === self::THUMBNAIL ? self::SECONDS_BEFORE_THUMBNAIL : self::SECONDS_BEFORE_POST;
        $from = max(0, (int) hexdec(substr($anchor['id'], 0, 8)) - $seconds);

        return ['from' => sprintf('%08x', $from) . str_repeat('0', 16), 'before' => $anchor['id']];
    }

    /**
     * The picture among the files that may be one, or null when the rule names none (or, for a post with no thumbnail, more than one).
     *
     * @param array{id: string, kind: string} $anchor the anchor the search starts from, as `anchor()` gives it
     * @param list<string>                    $candidates ids of files that may be the picture, in any order
     */
    public static function pick(array $anchor, array $candidates): ?string
    {
        $range = self::range($anchor);
        $within = [];
        foreach ($candidates as $candidate) {
            $candidate = strtolower($candidate);
            if (!self::isObjectId($candidate) || strcmp($candidate, $range['from']) < 0 || strcmp($candidate, $range['before']) >= 0) {
                continue;
            }
            if ($anchor['kind'] === self::THUMBNAIL && substr($candidate, 8, 10) !== substr($anchor['id'], 8, 10)) {
                continue;
            }
            $within[] = $candidate;
        }
        if ($within === []) {
            return null;
        }
        if ($anchor['kind'] === self::POST) {
            return count($within) === 1 ? $within[0] : null;
        }
        rsort($within, SORT_STRING);

        return $within[0];
    }

    /**
     * Every ObjectId written in a record, wherever it is (a field, a key, inside an address): the files a record names are among them.
     *
     * @param array<int|string, mixed> $document the stored record to search
     *
     * @return list<string> the distinct ObjectIds found, lower case
     */
    public static function idsNamedIn(array $document): array
    {
        $json = json_encode($document, JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR);
        if (!is_string($json) || preg_match_all('/(?<![a-f0-9])[a-f0-9]{24}(?![a-f0-9])/i', $json, $matches) < 1) {
            return [];
        }

        return array_values(array_unique(array_map(strtolower(...), $matches[0])));
    }

    /**
     * The attachment entry of a picture, as a post made today stores one (the address is made from the id when it is read).
     *
     * @return array{_id: string, mime-type: string, length: int, filename: string} the entry to store in the post's `attachments`
     */
    public static function entry(string $fileId, string $mimeType, int $length, string $filename): array
    {
        return ['_id' => $fileId, 'mime-type' => $mimeType, 'length' => $length, 'filename' => $filename];
    }

    /**
     * Whether the text is an ObjectId: 24 lower case hex digits.
     */
    public static function isObjectId(string $id): bool
    {
        return preg_match('/^[a-f0-9]{24}\z/', $id) === 1;
    }
}
