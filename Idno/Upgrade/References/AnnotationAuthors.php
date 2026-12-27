<?php

declare(strict_types=1);

namespace Idno\Upgrade\References;

use Idno\Identity\SiteAddresses;

/**
 * The authors of the comments, likes and replies a site made for its own members (a stored annotation marked `made_here`, or, in a site older than the mark,
 * one whose `permalink` is the key it is stored under): the member is named by record id (`owner_id`), and the profile address, the name's picture and the rest
 * that were stored with the comment are no longer kept, because they are made from the member when the comment is drawn (so they follow the site when it moves).
 *
 * The profile address (`owner_url`) is matched to a member by ReferenceMap::memberIdForProfileUrl(), under every address the site has had and in both schemes. A
 * comment is left exactly as it was, and listed, when its address is on one of the site's hosts and names no one member: the member renamed, closed or deleted
 * their account, two accounts have the handle, or the account was made after the comment (a newcomer who took a free handle is not the author of what its
 * earlier owner wrote). A comment whose author's address is on another host was written by a remote commenter and is left; so is every annotation a webmention
 * made (no remote page names a member as an author). The name stays as stored: it is what is drawn for a member who is gone.
 *
 * Pure: the answers come from the ReferenceMap, and nothing is read or written here.
 */
final class AnnotationAuthors
{
    public const FIELD = 'annotations.owner_url';

    /**
     * Replaces the author address of each comment written on this site with the record id of the member who wrote it, where the address names exactly one
     * such member; the ones that cannot be resolved are added to `$unresolved`. Returns whether the document changed.
     *
     * @param array<int|string, mixed>                              $document   The record being upgraded, passed by reference and changed in place
     * @param list<array{field: string, value: string}>             $unresolved added to
     */
    public static function convert(array &$document, ReferenceMap $map, SiteAddresses $addresses, array &$unresolved): bool
    {
        $annotations = $document['annotations'] ?? null;
        if (!is_array($annotations)) {
            return false;
        }
        $changed = false;
        foreach ($annotations as $subtype => $list) {
            if (!is_array($list)) {
                continue;
            }
            foreach ($list as $key => $annotation) {
                if (!is_array($annotation) || (is_string($annotation['owner_id'] ?? null) && $annotation['owner_id'] !== '')) {
                    continue;
                }
                $url = $annotation['owner_url'] ?? null;
                if (!is_string($url) || $url === '' || !self::madeHere($annotation, (string) $key) || !$addresses->isOnSiteHost($url)) {
                    continue;
                }
                $id = $map->memberIdForProfileUrl($url, $addresses);
                $time = (int) ($annotation['time'] ?? 0);
                $created = $id === null ? 0 : $map->memberCreated($id);
                if ($id === null || ($time > 0 && $created > 0 && $time < $created)) {
                    $unresolved[self::FIELD . "\0" . $url] = ['field' => self::FIELD, 'value' => $url];
                    continue;
                }
                unset($annotation['owner_url'], $annotation['owner_image']);
                $annotation['owner_id'] = $id;
                $annotations[$subtype][$key] = $annotation;
                $changed = true;
            }
        }
        if ($changed) {
            $document['annotations'] = $annotations;
        }

        return $changed;
    }

    /**
     * Whether the annotation was made on this site (a comment) and not received from another one.
     *
     * @param array<int|string, mixed> $annotation The stored annotation
     */
    private static function madeHere(array $annotation, string $key): bool
    {
        // (the same test the site's readers make: a comment made here before the mark existed is told by its permalink being its key)
        return array_key_exists('made_here', $annotation) ? !empty($annotation['made_here']) : ($annotation['permalink'] ?? null) === $key;
    }
}
