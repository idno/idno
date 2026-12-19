<?php

declare(strict_types=1);

namespace Idno\Http\Controller;

use Idno\Http\Controller\Profile\ProfilePages;
use Idno\Http\Page\PageContext;
use Idno\Http\Page\RoutedByLegacyTable;
use Idno\Http\Page\SitePage;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;

/**
 * A member's profile page, at `/profile/<handle>` (and its friendly content paths) and at `/actor/<handle>` where the ActivityPub plugin does not take that
 * address. It has no `#[Route]`: core registers the patterns in the legacy route table, where a plugin's registration decides what it does to them, and the
 * table says which requests are the profile's and hands them to this action (`#[RoutedByLegacyTable]`). The class `Idno\Pages\User\View` is no page,
 * only the name the patterns are registered under, and names this action.
 */
#[AsController]
final class ProfileController
{
    public function __construct(private readonly ProfilePages $pages)
    {
    }

    /**
     * Shows a member's profile: their published posts, newest first, a page at a time. The friendly paths (`/profile/<handle>/notes`) list one kind of post.
     * A POST to the address is the edit form's, with the form token (which the page's lifecycle asks for): the account's own member saves it.
     */
    #[SitePage(name: 'Idno\Pages\User\View', methods: ['GET', 'POST'])]
    #[RoutedByLegacyTable(route: 'idno_profile')]
    public function view(PageContext $page): Response
    {
        return $page->request()->getMethod() === 'POST' ? $this->pages->save($page) : $this->pages->view($page);
    }

    /**
     * The edit form of a profile, at `/profile/<handle>/edit`. No gate of its own: a requester who may not edit the account (a visitor, another member,
     * an administrator) is answered by the page with its 403, as the legacy page answered.
     */
    #[Route('/{lead}profile/{handle}/edit{slash}', name: 'idno_profile_edit', requirements: ['lead' => '/?', 'slash' => '/?', 'handle' => '[^/]+'], defaults: ['lead' => '', 'slash' => ''], methods: ['GET', 'HEAD', 'OPTIONS'], utf8: false)]
    #[SitePage(name: 'Idno\Pages\User\Edit')]
    public function edit(PageContext $page, string $handle): Response
    {
        return $this->pages->editForm($page, $handle);
    }
}
