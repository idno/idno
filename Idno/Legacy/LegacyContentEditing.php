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
 * What the content form and delete pages ask the site, over the legacy application: the content type an address was registered for (the pattern the legacy
 * router matched, `PageHandler::contentTypeForPattern()`), what the content type declares for its form, and the legacy calls on a post. Facts and calls only:
 * the rules are `ContentPages`'.
 */
final class LegacyContentEditing implements ContentEditing
{
    public function contentTypeFor(PageContext $page): ?string
    {
        $choice = $page->request()->attributes->get('_idno_legacy_choice');
        if (!is_array($choice) || !isset($choice['pattern'])) {
            return null;
        }

        return Idno::site()->routes()->contentTypeForPattern((string) $choice['pattern']);
    }

    public function newPost(string $contentType, PageContext $page): Entity
    {
        $post = $this->type($contentType)->newEntity();
        if (!$post instanceof Entity) {
            throw new \LogicException('The content type ' . $contentType . ' makes no post.');
        }

        return $post;
    }

    public function post(string $id): ?Entity
    {
        $post = Entity::getByID($id);

        return $post instanceof Entity ? $post : null;
    }

    public function canRead(Entity $post): bool
    {
        return (bool) $post->canRead();
    }

    public function isOfType(Entity $post, string $contentType): bool
    {
        foreach ($this->type($contentType)->getEntityClasses() as $class) {
            if ($post instanceof $class) {
                return true;
            }
        }

        return false;
    }

    public function canEdit(Entity $post): bool
    {
        return (bool) $post->canEdit();
    }

    public function owner(Entity $post): ?User
    {
        $owner = $post->getOwner();

        return $owner instanceof User ? $owner : null;
    }

    public function formTemplate(string $contentType): string
    {
        return 'entity/' . $this->type($contentType)->getEntityClassName() . '/edit';
    }

    public function formTitle(string $contentType, Entity $post): string
    {
        return (string) $this->type($contentType)->formTitle($post);
    }

    public function formVariables(string $contentType, Entity $post, PageContext $page): array
    {
        return (array) $this->type($contentType)->formVariables($post, $this->input($page));
    }

    public function drawsInEditWrapper(string $contentType): bool
    {
        return (bool) $this->type($contentType)->drawsFormInEditWrapper();
    }

    public function saveFromInput(Entity $post): bool
    {
        return (bool) $post->saveDataFromInput();
    }

    public function delete(Entity $post): bool
    {
        return (bool) $post->delete();
    }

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

    public function save(Entity $post): bool
    {
        return (bool) $post->save();
    }

    public function isDraft(Entity $post): bool
    {
        return $post->getPublishStatus() === 'draft';
    }

    public function displayUrl(Entity $post): string
    {
        return (string) $post->getDisplayURL();
    }

    public function ownAddresses(Entity $post): array
    {
        return [(string) $post->getURL(), (string) $post->getEditURL(), (string) $post->getDeleteURL(), (string) $post->getUUID()];
    }

    public function title(Entity $post): string
    {
        return (string) $post->getTitle();
    }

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
