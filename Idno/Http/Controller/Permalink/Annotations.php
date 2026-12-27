<?php

declare(strict_types=1);

namespace Idno\Http\Controller\Permalink;

use Idno\Common\Entity;
use Idno\Entities\User;

/**
 * What the annotation pages ask the site: the post an address names, who may read and edit its annotations, the annotations themselves (a post keeps them by
 * the address each was stored under, its key) and what removing one does. The legacy application implements it (`Idno\Legacy\LegacyAnnotations`), so the page
 * service is built and tested without it.
 */
interface Annotations
{
    /**
     * The post an id or a slug names: by its id, else by its slug. Null for none.
     *
     * @param string $idOrSlug A post's record id or its slug
     * @return Entity|null The post, or null when none has that id or slug
     */
    public function find(string $idOrSlug): ?Entity;

    /**
     * Whether the viewer may read the post (its access, and a draft that is the viewer's).
     *
     * @param Entity $entity The post
     * @return bool True when the viewer may read the post, false when not
     */
    public function canRead(Entity $entity): bool;

    /**
     * The post's owner, null when it has none.
     *
     * @param Entity $entity The post
     * @return User|null The member who owns the post, or null when it has none
     */
    public function owner(Entity $entity): ?User;

    /**
     * The address the post has now: the one an annotation's address is built from.
     *
     * @param Entity $entity The post
     * @return string The post's current address
     */
    public function url(Entity $entity): string;

    /**
     * The address the post is shown at (`Entity::getDisplayURL()`: the address with the cache-buster a site with `unique_urls` adds), where a member is sent
     * after a like or a reply.
     *
     * @param Entity $entity The post
     * @return string The address to send a member to after a like or a reply
     */
    public function displayUrl(Entity $entity): string;

    /**
     * The post's title.
     *
     * @param Entity $entity The post
     * @return string The post's title
     */
    public function title(Entity $entity): string;

    /**
     * The title of the list of the post's annotations, in the language of the request (`Annotations on: <the post's title>`).
     *
     * @param Entity $entity The post
     * @return string The title for the list of the post's annotations, translated
     */
    public function listTitle(Entity $entity): string;

    /**
     * A short description of the post, or a sample of its text.
     *
     * @param Entity $entity The post
     * @return string The post's short description, or a sample of its text
     */
    public function shortDescription(Entity $entity): string;

    /**
     * The key the post stores the annotation an address names under, whatever address the post had when the annotation was made: the annotation's own id (the
     * last part of its address) decides. Null when the post holds no such annotation.
     *
     * @param Entity $entity The post that holds the annotation
     * @param string $id The annotation's own id: the last part of its address
     * @return string|null The key the annotation is stored under, or null when the post holds no such annotation
     */
    public function keyOf(Entity $entity, string $id): ?string;

    /**
     * The annotation stored under a key: false when there is none.
     *
     * @param Entity $entity The post that holds the annotation
     * @param string $permalink The key the annotation is stored under
     * @return mixed The annotation as stored (an array of its fields), or false when there is none
     */
    public function annotation(Entity $entity, string $permalink): mixed;

    /**
     * The kind of the annotation stored under a key (`reply`, `like`, `share`, `mention`, `rsvp`); null when there is none.
     *
     * @param Entity $entity The post that holds the annotation
     * @param string $permalink The key the annotation is stored under
     * @return string|null The annotation's kind, or null when there is none
     */
    public function subtype(Entity $entity, string $permalink): ?string;

    /**
     * Every annotation of the post: its kinds, each a list of annotations by the key they are stored under.
     *
     * @param Entity $entity The post
     * @return array<string, array<string, array<string, mixed>>> Each kind of annotation with its annotations, each by the key it is stored under; empty when the post has none
     */
    public function all(Entity $entity): array;

    /**
     * Whether the viewer may edit the post.
     *
     * @param Entity $entity The post
     * @return bool True when the viewer may edit the post, false when not
     */
    public function canEdit(Entity $entity): bool;

    /**
     * Whether the viewer may remove the annotation: the post's editor, or the annotation's author (the member the site recorded as having made it HERE: not
     * whoever a remote page claimed to be).
     *
     * @param Entity $entity The post that holds the annotation
     * @param string $permalink The key the annotation is stored under
     * @return bool True when the viewer may remove the annotation, false when not
     */
    public function canEditAnnotation(Entity $entity, string $permalink): bool;

    /**
     * Removes the annotation and saves the post, as the viewer. Whether it was removed and saved.
     *
     * @param Entity $entity The post that holds the annotation
     * @param string $permalink The key the annotation is stored under
     * @return bool True when the annotation was removed and the post saved, false when not
     */
    public function remove(Entity $entity, string $permalink): bool;

    /**
     * Removes the annotation and saves the post with the author's right to its own annotation (the viewer may not edit the post): nothing else of the post is
     * changed. Whether it was removed and saved.
     *
     * @param Entity $entity The post that holds the annotation
     * @param string $permalink The key the annotation is stored under
     * @return bool True when the annotation was removed and the post saved, false when not
     */
    public function removeAsAuthor(Entity $entity, string $permalink): bool;

    /**
     * The request's template type (`default`, `json`, `rss`, ...).
     *
     * @return string The template type, such as `default`, `json` or `rss`
     */
    public function templateType(): string;

    /**
     * Takes variables off the page's template, which an annotation drawn into the page left there.
     *
     * @param list<string> $names the names of the variables to take off
     */
    public function forgetTemplateVariables(array $names): void;

    /**
     * The post a record id names, for a like or a reply. Null for none (an id that names no post, an address).
     *
     * @param string $id A record id
     * @return Entity|null The post, or null when the id names no post
     */
    public function byId(string $id): ?Entity;

    /**
     * A like or a reply by the member who is signed in. A like that the member already made (a like of their own, made on this site: not one a webmention sent
     * in their name) is taken away instead, and exactly that one. Either is ONE save of the post's annotations alone, and announces nothing.
     *
     * @param Entity $post The post that is liked or replied to
     * @param string $type The kind of annotation: `like` or `reply`
     * @param string $body The text of a reply (not used for a like)
     */
    public function annotate(Entity $post, string $type, string $body): void;

    /**
     * How many likes the post has.
     *
     * @param Entity $post The post
     * @return int The number of likes the post has
     */
    public function likeCount(Entity $post): int;
}
