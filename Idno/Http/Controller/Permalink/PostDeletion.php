<?php

declare(strict_types=1);

namespace Idno\Http\Controller\Permalink;

use Idno\Common\Entity;
use Idno\Http\Page\PageContext;
use Idno\Http\Page\PageRenderer;
use Symfony\Component\HttpFoundation\Response;

/**
 * Who may delete a post, the one rule of every page that deletes one (the permalink's DELETE, a content type's delete address): a visitor, and a member the site does not let write, are refused (the answer is the refusal whether or not the id names a post); a post
 * that is not there, or that the requester may not read, is answered as a missing one is (sent home, so the address does not tell which posts exist); an
 * account is deleted only by an administrator's session, and never one the site must keep (one's own, the last administrator's: the member is sent back with
 * why); any other post only by a member who may edit it.
 */
final class PostDeletion
{
    /**
     * Builds the rule from the renderer that answers its refusals and the permalink service that tells who is asking.
     *
     * @param PageRenderer $renderer draws the refusal or the redirect
     * @param Permalinks $permalinks answers whether the requester is signed in, may write and may read or edit a post
     */
    public function __construct(private readonly PageRenderer $renderer, private readonly Permalinks $permalinks)
    {
    }

    /**
     * The answer that refuses the delete, or null when the requester may delete the post.
     */
    public function refusal(PageContext $page, ?Entity $post): ?Response
    {
        if (!$this->permalinks->isLoggedIn()) {
            return $this->renderer->denied($page);
        }
        if (!$this->permalinks->canWrite()) {
            return $this->renderer->denied($page);
        }
        if ($post === null || !$this->permalinks->canRead($post)) {
            return $this->renderer->redirect($page);
        }
        if ($this->permalinks->isUser($post)) {
            if (!$this->permalinks->isAdministrator()) {
                return $this->renderer->denied($page);
            }
            if ($this->permalinks->refusesToDeleteAccount($post)) {
                return $this->renderer->redirect($page, $this->permalinks->referrer($page));
            }

            return null;
        }
        if (!$this->permalinks->canEdit($post)) {
            return $this->renderer->denied($page);
        }

        return null;
    }
}
