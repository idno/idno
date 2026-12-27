<?php

declare(strict_types=1);

namespace Idno\Legacy;

use Idno\Common\ContentType;
use Idno\Common\Entity;
use Idno\Core\Idno;
use Idno\Entities\User;
use Idno\Http\Controller\Content\ContentEditing;
use Idno\Http\Page\PageContext;

/**
 * Adapts the generic content form and delete pages to the legacy application: which content type an address was registered for (the pattern the
 * legacy router matched, `PageHandler::contentTypeForPattern()`), what that content type declares for its form, and the calls on a post (read, save,
 * delete, attachments). It holds facts and calls only. The rules about who may edit what are in `ContentPages`.
 */
final class LegacyContentEditing implements ContentEditing
{
    /**
     * The content type class whose edit or delete route matched this request, or null when the route belongs to no content type.
     */
    public function contentTypeFor(PageContext $page): ?string
    {
        $choice = $page->request()->attributes->get('_idno_legacy_choice');
        if (!is_array($choice) || !isset($choice['pattern'])) {
            return null;
        }

        return Idno::site()->routes()->contentTypeForPattern((string) $choice['pattern']);
    }

    /**
     * A new, empty post of the content type. Throws a `\LogicException` when the content type makes no post.
     */
    public function newPost(string $contentType, PageContext $page): Entity
    {
        $post = $this->type($contentType)->newEntity();
        if (!$post instanceof Entity) {
            throw new \LogicException('The content type ' . $contentType . ' makes no post.');
        }

        return $post;
    }

    /**
     * The post with this record id, or null when there is none.
     */
    public function post(string $id): ?Entity
    {
        $post = Entity::getByID($id);

        return $post instanceof Entity ? $post : null;
    }

    /**
     * Whether the current viewer may read the post.
     */
    public function canRead(Entity $post): bool
    {
        return (bool) $post->canRead();
    }

    /**
     * Whether the post is an instance of one of the entity classes the content type owns.
     */
    public function isOfType(Entity $post, string $contentType): bool
    {
        foreach ($this->type($contentType)->getEntityClasses() as $class) {
            if ($post instanceof $class) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the current viewer may edit the post.
     */
    public function canEdit(Entity $post): bool
    {
        return (bool) $post->canEdit();
    }

    /**
     * The member who owns the post, or null when it has no owner.
     */
    public function owner(Entity $post): ?User
    {
        $owner = $post->getOwner();

        return $owner instanceof User ? $owner : null;
    }

    /**
     * The name of the template that draws the content type's edit form.
     */
    public function formTemplate(string $contentType): string
    {
        return 'entity/' . $this->type($contentType)->getEntityClassName() . '/edit';
    }

    /**
     * The heading of the content type's form for this post.
     */
    public function formTitle(string $contentType, Entity $post): string
    {
        return (string) $this->type($contentType)->formTitle($post);
    }

    /**
     * The values the content type's form template is drawn with, for this post and the request's input.
     */
    public function formVariables(string $contentType, Entity $post, PageContext $page): array
    {
        return (array) $this->type($contentType)->formVariables($post, $this->input($page));
    }

    /**
     * Whether the content type's form is drawn inside the shared edit wrapper.
     */
    public function drawsInEditWrapper(string $contentType): bool
    {
        return (bool) $this->type($contentType)->drawsFormInEditWrapper();
    }

    /**
     * Reads the request's form into the post and saves it: whether it was saved.
     */
    public function saveFromInput(Entity $post): bool
    {
        return (bool) $post->saveDataFromInput();
    }

    /**
     * Deletes the post and reports whether it was deleted.
     */
    public function delete(Entity $post): bool
    {
        return (bool) $post->delete();
    }

    /**
     * Removes the attachment with this file id from the post, only if it is one of this post's own attachments. False when it is not. The post itself is not saved.
     */
    public function deleteAttachment(Entity $post, string $fileId): bool
    {
        $attachments = $post->getAttachments();
        if (!is_array($attachments)) {
            return false;
        }
        foreach ($attachments as $attachment) {
            if (is_array($attachment) && isset($attachment['_id']) && (string) $attachment['_id'] === $fileId) {
                $post->deleteAttachment($fileId);

                return true;
            }
        }

        return false;
    }

    /**
     * Saves the post and reports whether it was saved.
     */
    public function save(Entity $post): bool
    {
        return (bool) $post->save();
    }

    /**
     * Whether the post's publish status is `draft`.
     */
    public function isDraft(Entity $post): bool
    {
        return $post->getPublishStatus() === 'draft';
    }

    /**
     * The address the post is shown at.
     */
    public function displayUrl(Entity $post): string
    {
        return (string) $post->getDisplayURL();
    }

    /**
     * The post's own addresses: its page, its edit page, its delete page, and its public id.
     */
    public function ownAddresses(Entity $post): array
    {
        return [(string) $post->getURL(), (string) $post->getEditURL(), (string) $post->getDeleteURL(), $post->publicId()];
    }

    /**
     * The post's title.
     */
    public function title(Entity $post): string
    {
        return (string) $post->getTitle();
    }

    /**
     * Closes the browser's session for the rest of the request, so a page that takes a long time to draw does not hold up the member's other requests.
     */
    public function releaseSession(): void
    {
        Idno::site()->session()->finishEarly();
    }

    /**
     * The content type of a class: the one the site registered, else a new one (a content type a plugin registered addresses for and not the type itself).
     */
    private function type(string $class): ContentType
    {
        foreach (ContentType::getRegistered() as $type) {
            if ($type instanceof ContentType && get_class($type) === ltrim($class, '\\')) {
                return $type;
            }
        }
        if (!is_a($class, ContentType::class, true)) {
            throw new \LogicException($class . ' is no content type.');
        }

        return new $class();
    }

    /**
     * A field of the request as the content type reads it: its text, or null when the request has no such field (what the legacy page's `getInput()` gave).
     *
     * @return \Closure(string): ?string
     */
    private function input(PageContext $page): \Closure
    {
        return static fn (string $name): ?string => $page->input($name) === null ? null : $page->text($name);
    }
}
