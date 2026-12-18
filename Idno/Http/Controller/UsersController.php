<?php

declare(strict_types=1);

namespace Idno\Http\Controller;

use Idno\Http\Controller\Admin\UserPages;
use Idno\Http\Page\PageContext;
use Idno\Http\Page\SitePage;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * The administrator's Users page and the user search its script asks. The class asks for an administrator, so every action does (a browser session: a signed API request is never one), and
 * the page is a settings page, so its Markdown form is a title and one line and a JSONP request is answered as HTML. The page that reads and the form that
 * acts are two actions on one address, the one that reads declared first. Core still registers the legacy pattern, held by `Idno\Legacy\ControllerRoute`,
 * so that the legacy router's rules decide what a plugin's registration does to it. The search is at `/search/users/`, not under `/admin`, so the gate test names it, and it
 * is a settings page for what that means (a JSONP request is the HTML settings shell, never a script); a request that names no type is answered as JSON.
 */
#[AsController]
#[IsGranted('ROLE_ADMIN')]
final class UsersController
{
    public function __construct(private readonly UserPages $pages)
    {
    }

    /**
     * The Users page: the site's members, waiting invitations, reserved usernames and blocked addresses.
     */
    #[Route('/{lead}admin/users{slash}', name: 'idno_admin_users', requirements: ['lead' => '/?', 'slash' => '/?'], defaults: ['lead' => '', 'slash' => ''], methods: ['GET', 'HEAD', 'OPTIONS'])]
    #[SitePage(name: 'Idno\Pages\Admin\Users', settingsPage: true)]
    public function list(PageContext $page): Response
    {
        return $this->pages->list($page);
    }

    /**
     * Finds members by name or email address for the Users page's script and answers JSON: how many matched and their rows.
     */
    #[Route('/{lead}search/users{slash}', name: 'idno_search_users', requirements: ['lead' => '/?', 'slash' => '/?'], defaults: ['lead' => '', 'slash' => ''], methods: ['GET', 'HEAD', 'OPTIONS'])]
    #[SitePage(name: 'Idno\Pages\Search\User', settingsPage: true, defaultType: 'json')]
    public function search(PageContext $page): Response
    {
        return $this->pages->search($page);
    }

    /**
     * Does what the Users page's form asks (the `action` field names it) and goes back to the page with a message. A POST with the form token.
     */
    #[Route('/{lead}admin/users{slash}', name: 'idno_admin_users_save', requirements: ['lead' => '/?', 'slash' => '/?'], defaults: ['lead' => '', 'slash' => ''], methods: ['POST', 'OPTIONS'])]
    #[SitePage(name: 'Idno\Pages\Admin\Users', settingsPage: true, methods: ['POST'])]
    public function act(PageContext $page): Response
    {
        return $this->pages->act($page);
    }
}
