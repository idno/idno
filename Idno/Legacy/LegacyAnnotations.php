<?php

declare(strict_types=1);

namespace Idno\Legacy;

use Idno\Common\ContentType;
use Idno\Common\Entity;
use Idno\Core\Idno;
use Idno\Entities\User;
use Idno\Http\Controller\Permalink\Annotations;

/**
 * Adapts the annotation pages (the page of one like, reply or other annotation on a post, and its delete) to the legacy entity API: it finds the post,
 * reads and removes its annotations, and adds a member's like or reply. The pages decide what to show and allow; this class only asks the entities, so
 * the same lookups are made in the same order and the same events fire as in the older application.
 */
final class LegacyAnnotations implements Annotations
{
    /**
     * Finds a post by its record id, or else by its slug. Null when neither names a record.
     */
    public function find(string $idOrSlug): ?Entity
    {
        $entity = Entity::getByID($idOrSlug);
        if (empty($entity)) {
            $entity = Entity::getBySlug($idOrSlug);
        }

        return $entity instanceof Entity ? $entity : null;
    }

    /**
     * Whether the current viewer may read the post.
     */
    public function canRead(Entity $entity): bool
    {
        return (bool) $entity->canRead();
    }

    /**
     * The member who owns the post, or null when it has no member owner.
     */
    public function owner(Entity $entity): ?User
    {
        $owner = $entity->getOwner();

        return $owner instanceof User ? $owner : null;
    }

    /**
     * The post's own address.
     */
    public function url(Entity $entity): string
    {
        return (string) $entity->getURL();
    }

    /**
     * The address the post is shown at.
     */
    public function displayUrl(Entity $entity): string
    {
        return (string) $entity->getDisplayURL();
    }

    /**
     * The post's title, as text.
     */
    public function title(Entity $entity): string
    {
        return (string) $entity->getTitle();
    }

    /**
     * The heading of the list of annotations on the post, in the site's language.
     */
    public function listTitle(Entity $entity): string
    {
        return Idno::site()->language()->_('Annotations on: %s', [(string) $entity->getTitle()]);
    }

    /**
     * A short text describing the post.
     */
    public function shortDescription(Entity $entity): string
    {
        return (string) $entity->getShortDescription();
    }

    /**
     * The key under which the annotation with this id is stored on the post, or null when it has none: the annotation's own id, else the address it was made at.
     */
    public function keyOf(Entity $entity, string $id): ?string
    {
        // the key the annotation is stored under: its own id (a key made since keys were ids), else the address it was made at, whatever address the post had then
        return $entity->annotationKeyFor($id);
    }

    /**
     * One annotation of the post, found by its permalink. When the annotation is an array of fields, its addresses are brought to the canonical form.
     */
    public function annotation(Entity $entity, string $permalink): mixed
    {
        $annotation = $entity->getAnnotation($permalink);

        if (!is_array($annotation)) {
            return $annotation;
        }
        $drawn = $entity->withCanonicalAnnotationAddresses([$permalink => $annotation]);

        return reset($drawn);
    }

    /**
     * The subtype of the annotation at this permalink (`like`, `reply`, and so on), or null when it has none.
     */
    public function subtype(Entity $entity, string $permalink): ?string
    {
        $subtype = $entity->getAnnotationSubtype($permalink);

        return is_string($subtype) ? $subtype : null;
    }

    /**
     * Every annotation of the post, grouped by subtype (`like`, `reply`, and so on), with the addresses in each brought to the canonical form.
     */
    public function all(Entity $entity): array
    {
        $all = [];
        foreach ($entity->getAllAnnotations() as $subtype => $list) {
            $all[$subtype] = is_array($list) ? $entity->withCanonicalAnnotationAddresses($list) : $list;
        }

        return $all;
    }

    /**
     * Whether the current viewer may edit the post.
     */
    public function canEdit(Entity $entity): bool
    {
        return (bool) $entity->canEdit();
    }

    /**
     * Whether the current viewer may edit the annotation at this permalink.
     */
    public function canEditAnnotation(Entity $entity, string $permalink): bool
    {
        return (bool) $entity->canEditAnnotation($permalink);
    }

    /**
     * Removes the annotation and saves the post's annotations. False when it was not there or the save failed. The caller has already checked the member may do this.
     */
    public function remove(Entity $entity, string $permalink): bool
    {
        return (bool) $entity->removeAnnotation($permalink) && (bool) $entity->saveAnnotations(false);
    }

    /**
     * Removes the annotation only when the current member is its author (it was made on this site by them), and only that one. False when they are not.
     */
    public function removeAsAuthor(Entity $entity, string $permalink): bool
    {
        $kind = null;
        $key  = $entity->authoredAnnotationKey($permalink, $kind);

        // exactly the annotation the author is the author of: that key, in that kind
        return $key !== null && $entity->removeAnnotationByKey($key, $kind) && (bool) $entity->saveAnnotations(true);
    }

    /**
     * The post with this record id, or null. A member, an access group or any record that is not a registered content type takes no likes or replies, so those give null.
     */
    public function byId(string $id): ?Entity
    {
        $entity = Entity::getByID($id);

        // a like or a reply is made on a post: a member, a group and the site's other records take none
        return $entity instanceof Entity && !$entity instanceof User && !$entity instanceof \Idno\Entities\AccessGroup && in_array(get_class($entity), ContentType::getRegisteredClasses(), true) ? $entity : null;
    }

    /**
     * Adds the current member's annotation of the given type to the post. A `like` toggles: a second like from the same member removes the first. Does nothing when no member is signed in.
     */
    public function annotate(Entity $post, string $type, string $body): void
    {
        $user = Idno::site()->session()->currentUser();
        if (!$user instanceof User) {
            return;
        }

        $hasLiked = false;
        if ($type === 'like') {
            $likes = $post->getAnnotations('like');
            foreach ($likes ? array_keys($likes) : [] as $key) {
                // The member's own like is one they are the author of by the rule that lets an author delete an annotation (made on this site, by them):
                // a like a webmention sent in their name is not theirs, and the toggle then adds their own. Exactly that annotation is removed, as an
                // annotation-only save made once (an unlike is no change of the post, whoever owns it).
                $authored = $post->authoredAnnotationKey((string) $key);
                if ($authored !== null) {
                    if ($post->removeAnnotationByKey($authored, 'like')) {
                        $post->saveAnnotations(true);
                    }
                    $hasLiked = true;
                    break;
                }
            }
        }

        if (!$hasLiked) {
            // (addAnnotation() saves the annotation, marked as annotation-only: a second save here would be an unmarked update of the post)
            $post->addAnnotation($type, $user->getTitle(), $user->getURL(), $user->getIcon(), $body, null, null, '', ['owner_id' => (string) $user->getID()], true, true);
        }
    }

    /**
     * How many likes the post has.
     */
    public function likeCount(Entity $post): int
    {
        return (int) $post->countAnnotations('like');
    }

    /**
     * The template type of the request: `default`, `json`, and so on.
     */
    public function templateType(): string
    {
        return (string) Idno::site()->template()->getTemplateType();
    }

    /**
     * Removes the named variables from the template, so that none of them is printed in a JSON or other machine answer.
     */
    public function forgetTemplateVariables(array $names): void
    {
        Idno::site()->template()->forgetVariables($names);
    }
}
