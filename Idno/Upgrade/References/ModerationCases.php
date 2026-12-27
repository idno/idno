<?php

declare(strict_types=1);

namespace Idno\Upgrade\References;

use Idno\Identity\SiteAddresses;

/**
 * What a 1.9 moderation case holds that is made FROM a reference and so cannot be converted as one: after `target_uuid` became the record id, the rest is
 * made again from the ids.
 *
 *  - `target_local` named a comment by its address on the post (the key 1.9 stored the comment under); this code finds a comment by its id, so the address
 *    becomes the id at its end. The comment itself is stored as it was. `kept_comment.local` is the key a removed comment was stored under, and stays as it
 *    was: a restore puts the comment back under it (a comment under its address counts as made here because its `permalink` is that key).
 *  - `target_key`, the sha1 of the type, the target and the comment, is made again from the converted target: a new report of the same thing is matched to the
 *    case by it.
 *  - `reviewed_mailed` named the reporters who were told the outcome by the sha1 of their public id; it now names them by the sha1 of their record id. A hash
 *    cannot be turned back into an id, so the members' public ids are hashed once and compared (MemberDirectory). A hash that is no member's (the reporter was
 *    deleted) is kept as it was: nobody will ever be told through it.
 *  - The author of a removed comment kept with the case (`kept_comment.annotation`) is named by id, as the comments of a post are (AnnotationAuthors).
 *
 * Pure: the answers come from the ReferenceMap, and nothing is read or written here. Converting a converted case changes nothing.
 */
final class ModerationCases
{
    /** The id at the end of a comment's address, as `Entity::annotationIdOf()` reads it. */
    private const COMMENT = '#/annotations/([A-Za-z0-9\-]+)/?$#';

    /**
     * Makes again, from the converted ids, what a moderation case holds that was made from a reference: `target_local`, `kept_comment`'s author,
     * `target_key` and `reviewed_mailed`.
     *
     * @param array<int|string, mixed> $before   the case as it was stored
     * @param array<int|string, mixed> $document the case after its references were converted; made again here
     * @param ReferenceMap $map Answers which record an address or public id names
     * @param SiteAddresses|null $addresses The addresses of the imported site; null leaves the kept comment's author as it is
     *
     * @return bool True when the case was changed
     */
    public static function rebuild(array $before, array &$document, ReferenceMap $map, ?SiteAddresses $addresses): bool
    {
        $changed = false;

        $local = $document['target_local'] ?? null;
        $localId = is_string($local) ? self::commentId($local) : null;
        if ($localId !== null && $localId !== $local) {
            $document['target_local'] = $localId;
            $changed = true;
        }

        $kept = $document['kept_comment'] ?? null;
        if (is_array($kept)) {
            $keptLocal = $kept['local'] ?? null;
            if (is_string($keptLocal) && $keptLocal !== '' && $addresses !== null && is_array($kept['annotation'] ?? null)) {
                // The comment is read under the key it had, which is what says it was made here. The key itself stays as it was: a restore puts the comment
                // back under it, so the site still counts the comment as its own
                $annotations = ['annotations' => [(string) ($kept['subtype'] ?? 'reply') => [$keptLocal => $kept['annotation']]]];
                $ignored = [];
                if (AnnotationAuthors::convert($annotations, $map, $addresses, $ignored)) {
                    $kept['annotation'] = array_values($annotations['annotations'])[0][$keptLocal];
                    $document['kept_comment'] = $kept;
                    $changed = true;
                }
            }
        }

        $target = $document['target_uuid'] ?? null;
        if (is_string($target) && $target !== '' && $target !== ($before['target_uuid'] ?? null) && is_string($document['target_type'] ?? null)) {
            $key = sha1($document['target_type'] . "\n" . $target . "\n" . (is_string($document['target_local'] ?? null) ? $document['target_local'] : ''));
            if (($document['target_key'] ?? null) !== $key) {
                $document['target_key'] = $key;
                $changed = true;
            }
        }

        $mailed = $document['reviewed_mailed'] ?? null;
        if (is_array($mailed) && $mailed !== []) {
            $rebuilt = [];
            foreach ($mailed as $key => $told) {
                $id = is_string($key) && preg_match('/^[0-9a-f]{40}$/', $key) === 1 ? $map->memberIdForPublicIdHash($key) : null;
                $new = $id === null ? $key : sha1($id);
                if (array_key_exists($new, $rebuilt) && $new !== $key) {
                    $new = $key;
                }
                $rebuilt[$new] = $told;
                $changed = $changed || $new !== $key;
            }
            $document['reviewed_mailed'] = $rebuilt;
        }

        return $changed;
    }

    /** The id of the comment an address names, or null when the value is not a comment's address (a bare id is not one). */
    private static function commentId(string $value): ?string
    {
        return preg_match(self::COMMENT, $value, $found) === 1 ? $found[1] : null;
    }
}
