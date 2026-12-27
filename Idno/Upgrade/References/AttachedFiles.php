<?php

declare(strict_types=1);

namespace Idno\Upgrade\References;

/**
 * The stored files a record's document names, by the rule `Entity::getAttachedFileIDs()` follows when the record is saved: every `attachments[]._id`, and, for
 * a photo, the id of each thumbnail (`thumbs_<size>[].id` and `thumbnail[_<size>]_id`). Pure: it reads the document alone, so the upgrade can mark the files of
 * a record without loading the record's class.
 */
final class AttachedFiles
{
    /** The `entity_subtype` whose document also names its thumbnails. */
    public const PHOTO = 'IdnoPlugins\Photo\Photo';

    /**
     * The ids of the files a record's stored document attaches: its attachments and, for a photo, its thumbnails.
     *
     * @param array<int|string, mixed> $document The record's stored data, decoded from JSON
     *
     * @return list<string> the file ids, each once
     */
    public static function idsOf(array $document): array
    {
        $ids = [];
        $attachments = $document['attachments'] ?? null;
        if (is_array($attachments)) {
            foreach ($attachments as $attachment) {
                if (is_array($attachment) && !empty($attachment['_id']) && is_scalar($attachment['_id'])) {
                    $ids[] = (string) $attachment['_id'];
                }
            }
        }
        if (($document['entity_subtype'] ?? null) === self::PHOTO) {
            foreach ($document as $key => $value) {
                $key = (string) $key;
                if (str_starts_with($key, 'thumbs_') && is_array($value)) {
                    foreach ($value as $thumb) {
                        if (is_array($thumb) && !empty($thumb['id']) && is_scalar($thumb['id'])) {
                            $ids[] = (string) $thumb['id'];
                        }
                    }
                } elseif (preg_match('/^thumbnail(_[a-z]+)?_id$/', $key) === 1 && !empty($value) && is_scalar($value)) {
                    $ids[] = (string) $value;
                }
            }
        }

        return array_values(array_unique($ids));
    }
}
