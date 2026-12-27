<?php

declare(strict_types=1);

namespace Idno\Http\Controller\Content;

use Idno\Common\Entity;
use Idno\Entities\User;
use Idno\Http\Page\PageContext;

/**
 * What the pages of a content type's form and delete ask the site: facts about the content type an address was registered for and about a post, and the
 * two calls that change a post (reading a form into it, deleting it). Every check, its order and every message are `ContentPages`'.
 */
interface ContentEditing
{
    /**
     * The content type (its class) the address of the request was registered for with `PageHandler::addContentEditRoute()` and `addContentDeleteRoute()`; null when it was registered for none.
     */
    public function contentTypeFor(PageContext $page): ?string;

    /**
     * A new post of the content type, which the form describes before it is saved.
     */
    public function newPost(string $contentType, PageContext $page): Entity;

    /**
     * The post an id names, among the posts the requester may find; null when there is none.
     */
    public function post(string $id): ?Entity;

    /**
     * Whether the viewer may read the post.
     */
    public function canRead(Entity $post): bool;

    /**
     * Whether the post is one of the content type's (its entity class, a class it lists beside it, or a subclass of either).
     */
    public function isOfType(Entity $post, string $contentType): bool;

    /**
     * Whether the viewer may edit the post.
     */
    public function canEdit(Entity $post): bool;

    /**
     * The member who owns the post, or null when it has none.
     */
    public function owner(Entity $post): ?User;

    /**
     * The name of the template of the content type's form (`entity/<class>/edit`).
     */
    public function formTemplate(string $contentType): string;

    /**
     * The title the content type's form is drawn under.
     */
    public function formTitle(string $contentType, Entity $post): string;

    /**
     * The variables the content type's form is drawn with: the post, and what the content type takes from the request.
     *
     * @return array<string, mixed> The variables, by name, that the form template is drawn with
     */
    public function formVariables(string $contentType, Entity $post, PageContext $page): array;

    /**
     * Whether the form is drawn inside the edit wrapper (`entity/editwrapper`).
     */
    public function drawsInEditWrapper(string $contentType): bool;

    /**
     * Reads the request's form into the post and saves it: whether it was saved.
     */
    public function saveFromInput(Entity $post): bool;

    /**
     * Deletes the post and whatever belongs to it. Whether it was deleted.
     */
    public function delete(Entity $post): bool;

    /**
     * Removes one of the post's own attachments (and its stored file), if the id is one of THIS post's: whether there was such an attachment. Saves nothing.
     */
    public function deleteAttachment(Entity $post, string $fileId): bool;

    /**
     * Saves the post as it is.
     */
    public function save(Entity $post): bool;

    /**
     * Whether the post is a draft, not yet published.
     */
    public function isDraft(Entity $post): bool;

    /**
     * The address the post is shown at, where a member is sent after saving or deleting.
     */
    public function displayUrl(Entity $post): string;

    /**
     * The post's own addresses: its address, its edit address, its delete address and its uuid (the address `/view/<id>` that names it).
     *
     * @return list<string> The post address, edit address, delete address and uuid address, in that order
     */
    public function ownAddresses(Entity $post): array;

    /**
     * The post's title, as a person reads it.
     */
    public function title(Entity $post): string;

    /**
     * Lets go of the browser's session for the rest of the request (a page that draws for a long time does not hold up the member's other requests).
     */
    public function releaseSession(): void;
}
