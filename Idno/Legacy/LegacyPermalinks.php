<?php

declare(strict_types=1);

namespace Idno\Legacy;

use Idno\Common\Entity;
use Idno\Core\Idno;
use Idno\Entities\User;
use Idno\Http\Controller\Permalink\Permalinks;
use Idno\Http\Page\PageContext;
use Idno\Http\Webmention\ReceivedWebmention;
use Symfony\Component\HttpFoundation\Response;

/**
 * Adapts the post permalink page to the legacy application: it finds a post by its id, slug or short address, answers who may read, edit or delete
 * it, reads its title, description and owner, draws its Markdown form, and saves, deletes or receives webmentions for it. The page decides what to
 * do with the answers.
 */
final class LegacyPermalinks implements Permalinks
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
     * Finds a post by the code in its short address. Null when there is none.
     */
    public function byShortUrl(string $code): ?Entity
    {
        $entity = Entity::getByShortURL($code);

        return $entity instanceof Entity ? $entity : null;
    }

    /** Whether the signed-in member (or a visitor) may read the entity. */
    public function canRead(Entity $entity): bool
    {
        return (bool) $entity->canRead();
    }

    /** Whether the signed-in member may edit the entity. */
    public function canEdit(Entity $entity): bool
    {
        return (bool) $entity->canEdit();
    }

    /** Whether a member is signed in. */
    public function isLoggedIn(): bool
    {
        return (bool) Idno::site()->session()->isLoggedIn();
    }

    /** Whether the visitor may write to the site at all. */
    public function canWrite(): bool
    {
        return (bool) Idno::site()->canWrite();
    }

    /**
     * Whether the signed-in member is an administrator.
     */
    public function isAdministrator(): bool
    {
        $session = Idno::site()->session();

        return $session->isLoggedIn() && $session->currentUser()->isAdmin();
    }

    /** Whether the entity is a member's account. */
    public function isUser(Entity $entity): bool
    {
        return $entity instanceof User;
    }

    /** The address a person sees for the entity. */
    public function displayUrl(Entity $entity): string
    {
        return (string) $entity->getDisplayURL();
    }

    /** The member who owns the entity, or null when it has no owner that is a member. */
    public function owner(Entity $entity): ?User
    {
        $owner = $entity->getOwner();

        return $owner instanceof User ? $owner : null;
    }

    /** The entity's title. */
    public function title(Entity $entity): string
    {
        return (string) $entity->getTitle();
    }

    /**
     * A short description of the post for a page's summary: its own, else a sample of its text.
     */
    public function description(Entity $entity): string
    {
        $description = $entity->getShortDescription();
        if (empty($description)) {
            $description = Idno::site()->template()->sampleText($entity->getDescription());
        }

        return (string) $description;
    }

    /**
     * When the post last changed, as a timestamp.
     */
    public function updated(Entity $entity): int
    {
        return $entity->lastChangedAt();
    }

    /** Makes the request's template type Markdown when the request asks for the Markdown form. */
    public function selectMarkdownIfWanted(PageContext $page): void
    {
        Idno::site()->currentPage()->selectMarkdownIfWanted();
    }

    /** Whether the request asks for the Markdown form of the post. */
    public function wantsMarkdown(PageContext $page): bool
    {
        return (bool) Idno::site()->currentPage()->wantsMarkdown();
    }

    /**
     * The post drawn as Markdown, in a response of the page's status with its length in bytes.
     */
    public function markdown(PageContext $page, Entity $entity): Response
    {
        $document = Idno::site()->currentPage()->drawMarkdown($entity);

        $document = is_string($document) ? $document : '';
        $response = new Response($document, $page->status());
        // As every drawn page: the length of what was drawn, in bytes (a HEAD answer keeps it)
        $response->headers->set('Content-Length', (string) strlen($document));

        return $response;
    }

    /**
     * Saves the post from the form fields of the request. False when the save fails.
     */
    public function saveFromInput(Entity $entity): bool
    {
        return (bool) $entity->saveDataFromInput();
    }

    /**
     * Whether the post is a member's account that the signed-in member may not delete (their own, or the last administrator's). The reason is put in the session messages.
     */
    public function refusesToDeleteAccount(Entity $entity): bool
    {
        if (!$entity instanceof User) {
            return false;
        }
        $why = $entity->whyNotRemovableBy(Idno::site()->session()->currentUserId());
        if ($why === '') {
            return false;
        }
        $entity->explainWhyNotRemovable($why);

        return true;
    }

    /**
     * Deletes the post and adds a message saying so to the session. False when it could not be deleted.
     */
    public function delete(Entity $entity): bool
    {
        if (!$entity->delete()) {
            return false;
        }
        Idno::site()->session()->addMessage(Idno::site()->language()->esc_('%s was deleted.', [$entity->getTitle()]));

        return true;
    }

    /**
     * Records a received webmention on the post. False when it is not recorded.
     */
    public function addWebmentions(Entity $entity, ReceivedWebmention $mention): bool
    {
        return (bool) $entity->addWebmentions($mention->source, $mention->target, $mention->sourceResponse, $mention->sourceMf2);
    }

    /** The address the entity has as an object: what a webmention from the post itself is recognised by. */
    public function objectUrl(Entity $entity): string
    {
        return (string) $entity->getObjectURL();
    }

    /**
     * The page the visitor came from, if it is one of this site's own addresses, otherwise the site's own address (`RedirectTarget::sanitize()`).
     */
    public function referrer(PageContext $page): string
    {
        return \Idno\Http\RedirectTarget::sanitize($page->request()->headers->get('Referer') ?? '', \Idno\Core\Idno::site()->config()->getDisplayURL(), \Idno\Core\Idno::site()->config()->getURL());
    }
}
